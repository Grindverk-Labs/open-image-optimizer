<?php
/**
 * Originals and records of files another plugin renamed or deleted.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Originals;

use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\FilePolicy;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\FileStore;
use OpenOptimizer\Media\State;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Settles records, originals and versions kept under names that are no longer an
 * attachment's files, after another plugin renamed or deleted them.
 * Runs before a job starts and before a restore, under the attachment's lock.
 */
final class Reconciler {

	/**
	 * Settles records, originals and versions kept under names that are no longer the
	 * attachment's files, after another plugin renamed or deleted them.
	 *
	 * A name whose file is gone moves to the current file that holds the
	 * bytes last known under it, when nothing is recorded for that file yet:
	 * the file was renamed, so its record, original and versions follow it. It isn't
	 * optimized a second time, and Restore still brings back the true
	 * original. Otherwise the name is forgotten (record, original and versions).
	 *
	 * A name whose file still exists is left alone: the file is no longer
	 * this attachment's, but the plugin's original may be its only one. It is
	 * put back only while WordPress keeps the file from before an edit
	 * (FileSet::backups()), and is deleted with the attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function reconcile( int $attachment_id ): ?WP_Error {
		$state    = State::get( $attachment_id );
		$manifest = State::originals( $attachment_id, true );
		$current  = array_map( 'strval', array_keys( FileSet::size_names( $attachment_id ) ) );
		$known    = array_map( 'strval', array_keys( $state['files'] + $manifest + $state['versions'] ) );
		$old      = array_diff( $known, $current );
		if ( ! $old ) {
			return null;
		}
		// Where a renamed file can have gone: current files nothing is recorded for. Hashed on demand.
		$unclaimed = array_fill_keys( array_diff( $current, $known ), null );
		$gone      = array();
		foreach ( $old as $key ) {
			if ( ! FilePolicy::is_safe_original_key( $key ) ) {
				continue; // Not a name this plugin wrote; its original's path could leave the folder.
			}
			$path = FileSet::path_for( $key );
			if ( null !== $path && file_exists( $path ) ) {
				continue;
			}
			$to = self::renamed_to( $key, $state, $manifest, $unclaimed );
			if ( null !== $to ) {
				unset( $unclaimed[ $to ] );
				$error = self::move( $attachment_id, $key, $to );
				if ( $error ) {
					return $error;
				}
			} else {
				$forgot = OriginalStore::forget_file( $attachment_id, $key );
				if ( is_wp_error( $forgot ) ) {
					return $forgot;
				}
			}
			$gone[] = $key;
		}
		OriginalStore::remove_empty_parents( $gone );
		return null;
	}

	/**
	 * The current file a gone name was renamed to: one nothing is recorded
	 * for that holds the bytes last known under the old name (what this
	 * plugin wrote, the original after a restore, or the file a version in
	 * another format was made from).
	 *
	 * @param string                              $key       Old file key.
	 * @param array<string, mixed>                $state     Optimization state.
	 * @param array<string, array<string, mixed>> $manifest  Originals, with stale ones.
	 * @param array<string, string|null>          $unclaimed Candidate key => SHA-1, null until hashed.
	 * @return string|null Its key, or null.
	 */
	private static function renamed_to( string $key, array $state, array $manifest, array &$unclaimed ): ?string {
		$entry = $manifest[ $key ] ?? null;
		$sha1  = $state['files'][ $key ]['optimized_sha1'] ?? ( $entry && empty( $entry['stale'] ) ? $entry['sha1'] : null );
		if ( ! $sha1 ) {
			// A file kept as it was is known by the versions made from it.
			$sources = array_filter( array_column( (array) ( $state['versions'][ $key ] ?? array() ), 'source_sha1' ) );
			$sha1    = $sources ? (string) reset( $sources ) : null;
		}
		if ( ! $sha1 ) {
			return null;
		}
		foreach ( $unclaimed as $candidate => $hash ) {
			$candidate = (string) $candidate;
			if ( null === $hash ) {
				$path                    = FileSet::path_for( $candidate );
				$hash                    = null !== $path && is_file( $path ) ? (string) sha1_file( $path ) : '';
				$unclaimed[ $candidate ] = $hash;
			}
			if ( $hash === $sha1 ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Moves a file's record, original and versions in other formats to
	 * the name it was renamed to.
	 *
	 * The record always moves, so the renamed file is never optimized a
	 * second time. An original that can't move (something already holds its new
	 * place) is dropped: the file is then optimized with no original, as
	 * with originals turned off, and isn't optimized again.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Old file key.
	 * @param string $to            New file key.
	 */
	private static function move( int $attachment_id, string $from, string $to ): ?WP_Error {
		$manifest = State::originals( $attachment_id, true );
		$entry    = $manifest[ $from ] ?? null;
		if ( $entry && empty( $entry['stale'] ) && FileStore::move_original_file( $from, $to ) ) {
			unset( $manifest[ $from ] );
			$manifest[ $to ] = array( 'file' => $to ) + $entry;
			State::save_originals( $attachment_id, $manifest );
		}
		// Its record, and the record of versions it didn't keep (same file, same
		// fingerprint), follow the new name.
		State::move_file_records( $attachment_id, $from, $to );
		Versions::move( $attachment_id, $from, $to );
		// An original left under the old name (stale, or unable to move) goes.
		$forgot = OriginalStore::forget_file( $attachment_id, $from );
		return is_wp_error( $forgot ) ? $forgot : null;
	}
}
