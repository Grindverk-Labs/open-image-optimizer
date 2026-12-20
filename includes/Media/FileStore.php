<?php
/**
 * Writing, moving and deleting the plugin's files, with their records.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Originals\OriginalStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Byte-exact local file operations inside uploads and originals.

/**
 * Each change checks that its paths are inside the right folder (FilePolicy),
 * writes atomically (Disk), and coordinates what depends on the file: the
 * plugin's records (State), WordPress's file sizes and the cache purge hook.
 */
final class FileStore {

	/**
	 * Replaces an attachment's file with an optimized upload, updates its
	 * WordPress attachment `filesize`, and records the optimization in State.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $file          FileSet record of the file being replaced.
	 * @param string               $upload        Path of the validated optimized file.
	 * @param array<string, mixed> $record        Optimization record for State::record_file().
	 * @return bool True when replaced and recorded.
	 */
	public static function replace_optimized( int $attachment_id, array $file, string $upload, array $record ): bool {
		$dest = (string) $file['path'];
		if ( ! FilePolicy::inside_uploads( $dest ) || empty( $record['optimized_sha1'] ) ) {
			return false;
		}
		$tmp = Disk::stage( $upload, $dest, $record['optimized_sha1'] );
		if ( null === $tmp ) {
			return false;
		}
		// Restore depends on the recorded checksum. Do not publish without it.
		$key    = (string) $file['key'];
		$before = State::get( $attachment_id );
		$entry  = State::record_file( $attachment_id, $key, $record );
		if ( null === $entry ) {
			wp_delete_file( $tmp );
			return false;
		}
		// Metadata hooks may have changed the file since the job checked it.
		$current = FilePolicy::matches_upload( $dest, $file['fingerprint'] ) && FilePolicy::matches_upload( $tmp, $record['optimized_sha1'] );
		if ( ! $current || ! Disk::publish( $tmp, $dest ) ) {
			if ( ! $current ) {
				wp_delete_file( $tmp );
			}
			if ( ! State::undo_file_record( $attachment_id, $key, $before, $entry ) ) {
				error_log( 'Open Image Optimizer: could not undo the optimization record for attachment ' . $attachment_id ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Secondary failure after publication failed.
			}
			return false;
		}
		Disk::update_filesizes( $attachment_id, array( $key ) );
		return true;
	}

	/**
	 * Writes a validated format version beside its source file and records it in
	 * State.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $key           Source file key.
	 * @param string               $format        Version format (e.g. `webp`).
	 * @param string               $upload        Path of the uploaded version.
	 * @param string               $dest          Destination version path.
	 * @param array<string, mixed> $record        Version record for State::record_version().
	 * @return string Written, or the reason publication failed.
	 */
	public static function write_version( int $attachment_id, string $key, string $format, string $upload, string $dest, array $record ): string {
		$path = FileSet::path_for( $key );
		if ( null === $path || ! isset( Versions::FORMATS[ $format ] ) || Versions::path( $path, $format ) !== $dest ) {
			return 'write-failed';
		}
		$previous = State::get( $attachment_id )['versions'][ $key ][ $format ]['sha1'] ?? '';
		if ( ! State::forget_versions( $attachment_id, $key, $format ) ) {
			return 'record-failed';
		}
		if ( ! Disk::replace( $upload, $dest, $record['sha1'], $previous ) ) {
			// This run rejected the old version. It must no longer be served.
			$status = self::remove_version( $dest, $previous );
			return in_array( $status, array( 'deleted', 'absent' ), true ) ? 'write-failed' : $status;
		}
		return self::register_version( $attachment_id, $key, $format, $dest, $record );
	}

	/**
	 * A new WebP without a record would block future generation.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $key           Source key.
	 * @param string               $format        Version format.
	 * @param string               $dest          Published path.
	 * @param array<string, mixed> $record        Record for the bytes just published.
	 */
	private static function register_version( int $attachment_id, string $key, string $format, string $dest, array $record ): string {
		if ( State::record_version( $attachment_id, $key, $format, $record ) ) {
			return 'written';
		}
		$status = self::remove_version( $dest, $record['sha1'] );
		return in_array( $status, array( 'deleted', 'absent' ), true ) ? 'record-failed' : $status;
	}

	/**
	 * Delete only bytes that still match the checksum we held.
	 *
	 * @param string $path WebP path no longer offered for delivery.
	 * @param string $sha1 Checksum from the withdrawn record or the just-published file.
	 */
	private static function remove_version( string $path, string $sha1 ): string {
		$status = FilePolicy::version_status( $path, $sha1 );
		if ( 'owned' !== $status ) {
			return $status;
		}
		wp_delete_file( $path );
		clearstatcache( true, $path );
		return file_exists( $path ) || is_link( $path ) ? 'delete-failed' : 'deleted';
	}

	/**
	 * Stop delivery before deleting verified bytes. Keep the snapshot of
	 * the old records only for this attempt, never for automatic retries.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string      $key           File key.
	 * @param string|null $format        Version format, or null for all formats.
	 * @param bool        $purge         Fire cache purge for deleted versions.
	 * @return array<string, string> Version key => deleted, absent, conflict, delete-failed or record-failed.
	 */
	public static function delete_version_files( int $attachment_id, string $key, ?string $format = null, bool $purge = true ): array {
		$records = State::get( $attachment_id )['versions'][ $key ] ?? array();
		if ( ! $records ) {
			return array();
		}
		$path     = FileSet::path_for( $key );
		$outcomes = array();
		$saved    = State::forget_versions( $attachment_id, $key, $format );
		foreach ( $records as $name => $record ) {
			if ( ! isset( Versions::FORMATS[ $name ] ) || ( null !== $format && $name !== $format ) ) {
				continue;
			}
			if ( ! $saved ) {
				$outcomes[ $key . '.' . $name ] = 'record-failed';
				continue;
			}
			$outcomes[ $key . '.' . $name ] = null === $path ? 'conflict' : self::remove_version( Versions::path( $path, $name ), $record['sha1'] ?? '' );
		}
		if ( $purge ) {
			Disk::purge_cache( $attachment_id, array_keys( $outcomes ) );
		}
		return $outcomes;
	}

	/**
	 * Moves a file's format versions and their State records to a renamed file
	 * key. Any version that cannot move is deleted.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Old file key.
	 * @param string $to            New file key.
	 */
	public static function move_version_files( int $attachment_id, string $from, string $to ): void {
		$records = State::get( $attachment_id )['versions'][ $from ] ?? array();
		if ( ! $records ) {
			return;
		}
		$old = FileSet::path_for( $from );
		$new = FileSet::path_for( $to );
		foreach ( $records as $format => $record ) {
			$format = (string) $format;
			if ( ! isset( Versions::FORMATS[ $format ] ) || null === $old || null === $new ) {
				continue;
			}
			$source = Versions::path( $old, $format );
			$target = Versions::path( $new, $format );
			if ( 'owned' === FilePolicy::version_status( $source, $record['sha1'] ?? '' )
				&& ! isset( State::get( $attachment_id )['versions'][ $to ][ $format ] )
				&& Disk::replace( $source, $target, $record['sha1'], '' ) ) {
				$status = self::register_version( $attachment_id, $to, $format, $target, $record );
				if ( 'written' !== $status ) {
					Versions::report_problems( array( $to . '.' . $format => $status ) );
				}
			}
		}
		// Retire the old name, including when the destination was occupied.
		Versions::report_problems( self::delete_version_files( $attachment_id, $from ) );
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
	 * @param string $expected_sha1 Expected SHA-1 of the original.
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
	 * @param string $sha1 Expected original checksum.
	 */
	public static function move_original_file( string $from, string $to, string $sha1 ): bool {
		if ( ! FilePolicy::is_safe_original_key( $from ) || ! FilePolicy::is_safe_original_key( $to ) ) {
			return false;
		}
		$source = OriginalStore::path( $from );
		$target = OriginalStore::path( $to );
		if ( is_link( $source ) || ! is_file( $source ) || sha1_file( $source ) !== $sha1
			|| is_link( $target ) || file_exists( $target ) || ! wp_mkdir_p( dirname( $target ) ) ) {
			return false;
		}
		return @rename( $source, $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is handled by caller.
	}

	/**
	 * Deletes one original inside the originals folder. Unsafe keys are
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
