<?php
/**
 * Originals and records of rewritten, renamed or deleted files.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Originals;

use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\FilePolicy;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\FileStore;
use OpenOptimizer\Media\State;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates changes to records, originals and versions when WordPress
 * or another plugin changes the attachment's files.
 */
final class Reconciler {

	/**
	 * Retire the results of a file that was rewritten or removed, not renamed.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           File key.
	 * @return bool|WP_Error Whether there was anything to invalidate, or a manifest error.
	 */
	public static function invalidate_file( int $attachment_id, string $key ) {
		$versions = Versions::delete( $attachment_id, $key );
		Versions::report_problems( $versions );
		$original = OriginalStore::discard_obsolete( $attachment_id, $key );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		$record = State::forget_file_records( $attachment_id, $key );
		return $record || $original || $versions;
	}

	/**
	 * Prepare the current files under the attachment lock. A mismatch can
	 * mean publication stopped after saving a new record. It invalidates
	 * delivery, but does not prove the saved original is obsolete.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, array<string, mixed>>|WP_Error Files ready for job selection.
	 */
	public static function files_for_optimization( int $attachment_id ) {
		$error = self::reconcile( $attachment_id );
		if ( $error ) {
			return $error;
		}
		$files   = FileSet::for_attachment( $attachment_id );
		$changed = array_filter( $files, static fn( $file ): bool => $file['changed'] );
		if ( ! $changed ) {
			return $files;
		}

		$conflicts = array();
		$versions  = array();
		foreach ( $changed as $file ) {
			$key       = $file['key'];
			$versions += Versions::delete( $attachment_id, $key );
			$original  = $file['original'];
			if ( $original && ( $file['fingerprint'] !== $original['sha1'] || ! FilePolicy::matches_original( $key, $original['sha1'] ) ) ) {
				$conflicts[] = $key;
			}
		}
		Versions::report_problems( $versions );
		// Clearing the optimization record can hide the mismatch on retry.
		$failed = array_keys( $versions, 'record-failed', true );
		if ( $failed ) {
			return new WP_Error(
				'open_optimizer_webp_record_error',
				sprintf(
					/* translators: %s: WebP file names relative to uploads. */
					__( 'Optimization stopped because WordPress could not remove the WebP records for these files: %s', 'open-image-optimizer' ),
					implode( ', ', $failed )
				),
				array(
					'status' => 500,
					'files'  => $failed,
				)
			);
		}
		if ( $conflicts ) {
			return new WP_Error(
				'open_optimizer_original_conflict',
				sprintf(
					/* translators: %s: image file names relative to uploads. */
					__( 'The image files do not match the optimization records. The saved originals were left untouched. Check these files and their saved copies before trying again: %s', 'open-image-optimizer' ),
					implode( ', ', $conflicts )
				),
				array(
					'status' => 409,
					'files'  => $conflicts,
				)
			);
		}

		// Already back to the original, or no original to lose.
		foreach ( $changed as $file ) {
			State::forget_file_records( $attachment_id, $file['key'] );
		}
		$files = FileSet::for_attachment( $attachment_id );
		if ( array_filter( $files, static fn( $file ): bool => $file['changed'] ) ) {
			return new WP_Error( 'open_optimizer_db_error', __( 'Could not reconcile the image with its optimization records. Try again.', 'open-image-optimizer' ), array( 'status' => 500 ) );
		}
		return $files;
	}

	/**
	 * Resolve renames under the attachment lock before selecting files to restore.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, array<string, mixed>>|WP_Error Current files and edit backups with originals.
	 */
	public static function files_for_restore( int $attachment_id ) {
		$error = self::reconcile( $attachment_id );
		return $error ?? array_filter( FileSet::with_backups( $attachment_id ), static fn( array $file ): bool => (bool) $file['original'] );
	}

	/**
	 * Settles records, originals and versions kept under names that are no longer the
	 * attachment's files, after another plugin renamed or deleted them.
	 *
	 * A name whose file is gone moves to the current file that holds the
	 * bytes last known under it, when nothing is recorded for that file yet
	 * or only the original moved before a record save failed:
	 * the file was renamed, so its record, original and versions follow it. It isn't
	 * optimized a second time, and Restore still brings back the true
	 * original. Otherwise the name is forgotten (record, original and versions).
	 *
	 * Except the original of a main file, when the attachment has a new main
	 * file that matches nothing: either the file was changed and then renamed,
	 * or it was replaced under another name. Only the first needs its original,
	 * but they look the same, so it is set aside (set_aside()).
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
		$gone = array();
		foreach ( $old as $key ) {
			if ( ! FilePolicy::is_safe_original_key( $key ) ) {
				continue; // Not a name this plugin wrote; its original's path could leave the folder.
			}
			if ( OriginalStore::is_kept_key( $key ) ) {
				continue; // Set aside before.
			}
			$path = FileSet::path_for( $key );
			if ( null === $path || file_exists( $path ) ) {
				continue;
			}
			$gone[ $key ] = self::last_hash( $key, $state, $manifest );
		}
		if ( ! $gone ) {
			return null;
		}

		// Resolve both sides before changing any records. Two sizes can have
		// identical bytes but different originals.
		// A failed rollback can leave the original at its new name and
		// the optimization at its old one. Verify both before any cleanup.
		$unpaired   = array_intersect_key( $gone, array_diff_key( $state['files'], $manifest ) );
		$copies     = $unpaired ? array_diff_key( $manifest, $state['files'] ) : array();
		$unclaimed  = array_diff( $current, $known );
		$copy_only  = array_intersect( $current, array_keys( $copies ) );
		$candidates = array();
		foreach ( array_merge( $unclaimed, $copy_only ) as $candidate ) {
			$path = FileSet::path_for( $candidate );
			if ( null === $path || ! is_file( $path ) ) {
				if ( isset( $copies[ $candidate ] ) ) {
					return self::conflict( $candidate );
				}
				continue;
			}
			$hash = sha1_file( $path );
			if ( false === $hash ) {
				return self::conflict( $candidate );
			}
			if ( isset( $copies[ $candidate ] ) ) {
				$entry = $copies[ $candidate ];
				if ( $hash === $entry['sha1'] ) {
					continue; // A restored file, not a pending move.
				}
				if ( ! empty( $entry['stale'] ) || ! in_array( $hash, $unpaired, true )
					|| ! FilePolicy::matches_original( $candidate, $entry['sha1'] ) ) {
					return self::conflict( $candidate );
				}
			}
			$candidates[ $hash ][] = $candidate;
		}
		$counts = array_count_values( array_filter( $gone ) );
		$moves  = array();
		foreach ( $gone as $key => $hash ) {
			if ( ! $hash || empty( $candidates[ $hash ] ) ) {
				continue;
			}
			if ( 1 !== $counts[ $hash ] || 1 !== count( $candidates[ $hash ] ) ) {
				return self::conflict( (string) $key );
			}
			$moves[ $key ] = $candidates[ $hash ][0];
		}
		$names    = array_merge( $known, $current, array_map( 'strval', array_keys( $state['declined'] ) ) );
		$new_main = array_filter(
			array_diff( $current, array_map( 'strval', array_keys( $state['files'] ) ), $moves ),
			static fn( string $name ): bool => ! FilePolicy::is_generated( $name, $names )
		);
		foreach ( array_keys( $gone ) as $key ) {
			$key   = (string) $key;
			$to    = $moves[ $key ] ?? null;
			$entry = $manifest[ $key ] ?? null;
			if ( null !== $to ) {
				$error = self::move( $attachment_id, $key, $to );
				if ( $error ) {
					return $error;
				}
			} elseif ( $new_main && $entry && empty( $entry['stale'] )
				&& ! FilePolicy::is_generated( $key, $names ) && FilePolicy::matches_original( $key, $entry['sha1'] ) ) {
				$error = self::set_aside( $attachment_id, $key );
				if ( $error ) {
					return $error;
				}
			} else {
				$error = self::invalidate_file( $attachment_id, $key );
				if ( is_wp_error( $error ) ) {
					return $error;
				}
			}
		}
		OriginalStore::remove_empty_parents( array_map( 'strval', array_keys( $gone ) ) );
		return null;
	}

	/**
	 * The bytes last known under the old name (what this
	 * plugin wrote, the original after a restore, or the file a version in
	 * another format was made from).
	 *
	 * @param string                              $key       Old file key.
	 * @param array<string, mixed>                $state     Optimization state.
	 * @param array<string, array<string, mixed>> $manifest  Originals, with stale ones.
	 * @return string|null SHA-1, or null.
	 */
	private static function last_hash( string $key, array $state, array $manifest ): ?string {
		$entry = $manifest[ $key ] ?? null;
		$sha1  = $state['files'][ $key ]['optimized_sha1'] ?? ( $entry && empty( $entry['stale'] ) ? $entry['sha1'] : null );
		if ( ! $sha1 ) {
			// A file kept as it was is known by the versions made from it.
			$sources = array_filter( array_column( (array) ( $state['versions'][ $key ] ?? array() ), 'source_sha1' ) );
			$sha1    = $sources ? (string) reset( $sources ) : null;
		}
		return $sha1;
	}

	/**
	 * Stops work rather than guessing which copy to move.
	 *
	 * @param string $key File whose rename needs attention.
	 */
	private static function conflict( string $key ): WP_Error {
		return new WP_Error(
			'open_optimizer_rename_conflict',
			sprintf(
				/* translators: %s: image file name relative to uploads. */
				__( 'Could not safely match the renamed image %s to its original. Check the file names and saved copies, then try again.', 'open-image-optimizer' ),
				$key
			),
			array( 'status' => 409 )
		);
	}

	/**
	 * Keeps the original of a file that is gone under a name of its own, and
	 * forgets the file. It isn't restored, since nothing says which file it
	 * belongs to. It counts as used space and goes with "Delete originals" or
	 * the attachment. The log names it, once.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           File key.
	 */
	private static function set_aside( int $attachment_id, string $key ): ?WP_Error {
		$kept  = OriginalStore::kept_key( $key );
		$error = self::move_original( $attachment_id, $key, $kept );
		if ( $error ) {
			return $error;
		}
		Versions::report_problems( Versions::delete( $attachment_id, $key ) );
		State::forget_file_records( $attachment_id, $key );
		Logger::log_skip( $attachment_id, get_current_user_id(), 'original-kept', array( $kept ) );
		return null;
	}

	/**
	 * Moves an original and its manifest entry to another name, or neither.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Old file key, with an original.
	 * @param string $to            New file key.
	 */
	private static function move_original( int $attachment_id, string $from, string $to ): ?WP_Error {
		$manifest = State::originals( $attachment_id, true );
		$entry    = $manifest[ $from ];
		if ( ! empty( $entry['stale'] ) || ! FileStore::move_original_file( $from, $to, $entry['sha1'] ) ) {
			return self::conflict( $from );
		}
		unset( $manifest[ $from ] );
		$manifest[ $to ] = array( 'file' => $to ) + $entry;
		return State::save_originals( $attachment_id, $manifest ) ? null : self::undo_move( $from, $to, $entry['sha1'] );
	}

	/**
	 * Moves a file's record, original and versions in other formats to
	 * the name it was renamed to.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Old file key.
	 * @param string $to            New file key.
	 */
	private static function move( int $attachment_id, string $from, string $to ): ?WP_Error {
		$manifest = State::originals( $attachment_id, true );
		$entry    = $manifest[ $from ] ?? null;
		$error    = $entry ? self::move_original( $attachment_id, $from, $to ) : null;
		if ( $error ) {
			return $error;
		}
		// Its record, and the record of versions it didn't keep (same file, same
		// fingerprint), follow the new name.
		if ( ! State::move_file_records( $attachment_id, $from, $to ) ) {
			if ( $entry && State::save_originals( $attachment_id, $manifest ) ) {
				return self::undo_move( $from, $to, $entry['sha1'] );
			}
			return self::conflict( $from );
		}
		FileStore::move_version_files( $attachment_id, $from, $to );
		return null;
	}

	/**
	 * Restores the old association after a failed save. If the rollback
	 * itself fails, point to where the copy was moved, not its former name.
	 *
	 * @param string $from Old file key.
	 * @param string $to   New file key.
	 * @param string $sha1 Original checksum.
	 */
	private static function undo_move( string $from, string $to, string $sha1 ): WP_Error {
		return self::conflict( FileStore::move_original_file( $to, $from, $sha1 ) ? $from : $to );
	}
}
