<?php
/**
 * Unified gateway for creating, moving, restoring, and deleting image files
 * alongside their post-meta state.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Originals\OriginalStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Byte-exact local file operations inside uploads and originals.

/**
 * Coordinates on-disk image mutations (atomic writes, renames, deletes) with
 * FilePolicy containment checks, State post-meta updates, attachment metadata
 * filesize upkeep, and cache purge notifications.
 */
final class FileStore {

	/**
	 * Replaces an attachment's file with an optimized upload, updates its
	 * WordPress attachment `filesize`, and records the optimization in State.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $file          FileSet record of the file being replaced.
	 * @param string               $upload        Path of the validated optimized file.
	 * @param string               $sha1          SHA-1 of the uploaded file.
	 * @param array<string, mixed> $record        Optimization record for State::record_file().
	 * @return bool True when replaced and recorded.
	 */
	public static function replace_optimized( int $attachment_id, array $file, string $upload, string $sha1, array $record ): bool {
		$dest = (string) $file['path'];
		if ( ! FilePolicy::inside_uploads( $dest ) || ! Disk::replace( $upload, $dest, $sha1 ) ) {
			return false;
		}
		Disk::update_filesizes( $attachment_id, array( (string) $file['key'] ) );
		State::record_file( $attachment_id, (string) $file['key'], $record );
		return true;
	}

	/**
	 * Writes a validated format copy beside its source file and records it in
	 * State.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $key           Source file key.
	 * @param string               $format        Copy format (e.g. `webp`).
	 * @param string               $upload        Path of the uploaded copy.
	 * @param string               $dest          Destination copy path.
	 * @param string               $sha1          SHA-1 of the uploaded copy.
	 * @param array<string, mixed> $record        Copy record for State::record_copy().
	 * @return bool True when written and recorded.
	 */
	public static function write_copy( int $attachment_id, string $key, string $format, string $upload, string $dest, string $sha1, array $record ): bool {
		if ( ! FilePolicy::inside_uploads( $dest ) || ! Disk::replace( $upload, $dest, $sha1 ) ) {
			return false;
		}
		State::record_copy( $attachment_id, $key, $format, $record );
		return true;
	}

	/**
	 * Deletes a file's copy in one format, or in every format, and removes its
	 * State record. The record is always removed even if the file on disk
	 * could not be deleted, so stale copies are never served.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string      $key           File key.
	 * @param string|null $format        Copy format, or null for all formats.
	 * @param bool        $purge         Fire cache purge for deleted copies.
	 * @return string[] Keys of the copies deleted from disk.
	 */
	public static function delete_copy_files( int $attachment_id, string $key, ?string $format = null, bool $purge = true ): array {
		$path    = FileSet::path_for( $key );
		$deleted = array();
		foreach ( null === $format ? array_keys( Copies::FORMATS ) : array( $format ) as $name ) {
			$copy = null === $path ? null : Copies::path( $path, $name );
			if ( $copy && is_file( $copy ) && FilePolicy::inside_uploads( $copy ) ) {
				wp_delete_file( $copy );
				if ( ! file_exists( $copy ) ) {
					$deleted[] = $key . '.' . $name;
				}
			}
		}
		State::forget_copies( $attachment_id, $key, $format );
		if ( $purge ) {
			Disk::purge_cache( $attachment_id, $deleted );
		}
		return $deleted;
	}

	/**
	 * Moves a file's format copies and their State records to a renamed file
	 * key. Any copy that cannot move is deleted.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Old file key.
	 * @param string $to            New file key.
	 */
	public static function move_copy_files( int $attachment_id, string $from, string $to ): void {
		$records = State::get( $attachment_id )['copies'][ $from ] ?? array();
		$old     = FileSet::path_for( $from );
		$new     = FileSet::path_for( $to );
		foreach ( $records as $format => $record ) {
			$format = (string) $format;
			if ( ! isset( Copies::FORMATS[ $format ] ) || null === $old || null === $new ) {
				continue;
			}
			$source = Copies::path( $old, $format );
			$target = Copies::path( $new, $format );
			if (
				is_file( $source )
				&& ! file_exists( $target )
				&& FilePolicy::inside_uploads( $source )
				&& FilePolicy::inside_uploads( $target )
				&& @rename( $source, $target ) // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is handled by delete_copy_files() below.
			) {
				State::forget_copies( $attachment_id, $from, $format );
				State::record_copy( $attachment_id, $to, $format, $record );
			}
		}
		// Whatever couldn't move goes.
		self::delete_copy_files( $attachment_id, $from );
	}

	/**
	 * Copies an attachment file into the originals store atomically.
	 *
	 * @param string $source Source path inside uploads.
	 * @param string $target Destination path inside the originals folder.
	 * @param string $sha1   Expected SHA-1 of the source file.
	 */
	public static function write_original( string $source, string $target, string $sha1 ): bool {
		if ( ! FilePolicy::inside_originals( $target, false ) ) {
			return false;
		}
		return Disk::replace( $source, $target, $sha1 );
	}

	/**
	 * Copies a verified original file back over its attachment file.
	 *
	 * @param string $original      Original path inside the originals folder.
	 * @param string $dest          Destination attachment path inside uploads.
	 * @param string $expected_sha1 Expected SHA-1 of the original copy.
	 */
	public static function restore_original( string $original, string $dest, string $expected_sha1 ): bool {
		if ( ! FilePolicy::inside_originals( $original, false ) || ! FilePolicy::inside_uploads( $dest ) ) {
			return false;
		}
		return Disk::replace( $original, $dest, $expected_sha1 );
	}

	/**
	 * Moves an original file on disk when its attachment file was renamed.
	 *
	 * @param string $from Old file key.
	 * @param string $to   New file key.
	 */
	public static function move_original_file( string $from, string $to ): bool {
		if ( ! FilePolicy::is_safe_original_key( $from ) || ! FilePolicy::is_safe_original_key( $to ) ) {
			return false;
		}
		$source = OriginalStore::path( $from );
		$target = OriginalStore::path( $to );
		if ( file_exists( $target ) || ! wp_mkdir_p( dirname( $target ) ) ) {
			return false;
		}
		return @rename( $source, $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is handled by caller.
	}

	/**
	 * Deletes one original copy inside the originals folder. Unsafe keys are
	 * refused so their manifest entry stays tracked.
	 *
	 * @param string $key File key.
	 * @return bool Whether the file is gone (deleted now, or already missing).
	 */
	public static function delete_original_file( string $key ): bool {
		if ( ! FilePolicy::is_safe_original_key( $key ) ) {
			return false;
		}
		$path = OriginalStore::path( $key );
		wp_delete_file( $path );
		clearstatcache( true, $path );
		return ! is_file( $path );
	}
}
