<?php
/**
 * Writing, moving and deleting the plugin's files, with their records.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\StaleGuard;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Byte-exact local file operations inside uploads and originals.

/**
 * Each change checks that its paths are inside the right folder (FilePolicy),
 * writes through Disk, and then updates what depends on the file: the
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
	 * @param string               $sha1          SHA-1 of the uploaded file.
	 * @param array<string, mixed> $record        Optimization record for State::record_file().
	 * @param string[]|null        $invalidated  Receives the formats invalidated by this write.
	 * @return bool True when replaced and recorded.
	 */
	public static function replace_optimized( int $attachment_id, array $file, string $upload, string $sha1, array $record, ?array &$invalidated = null ): bool {
		$dest = (string) $file['path'];
		if ( ! FilePolicy::inside_uploads( $dest ) ) {
			return false;
		}
		$key      = (string) $file['key'];
		$versions = State::get( $attachment_id )['versions'][ $key ] ?? array();
		$changed  = self::invalidate_versions( $attachment_id, $key );
		if ( false === $changed ) {
			return false;
		}
		$invalidated = $changed;
		if ( ! Disk::replace( $upload, $dest, $sha1 ) ) {
			self::restore_invalidated_versions( $attachment_id, $file, $versions, $changed );
			return false;
		}
		Disk::update_filesizes( $attachment_id, array( (string) $file['key'] ) );
		State::record_file( $attachment_id, (string) $file['key'], $record );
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
	 * @param string               $sha1          SHA-1 of the uploaded version.
	 * @param array<string, mixed> $record        Version record for State::record_version().
	 * @param bool                 $retry         This operation just invalidated the previous version.
	 * @return string done, conflict, cleanup-required, or write-failed.
	 */
	public static function write_version( int $attachment_id, string $key, string $format, string $upload, string $dest, string $sha1, array $record, bool $retry = false ): string {
		$source = FileSet::path_for( $key );
		if ( ! isset( Versions::FORMATS[ $format ] ) || null === $source || Versions::path( $source, $format ) !== $dest ) {
			return 'conflict';
		}
		$existing = State::get( $attachment_id )['versions'][ $key ][ $format ] ?? null;
		$status   = FilePolicy::version_file( $dest, $existing );
		if ( 'conflict' === $status ) {
			if ( $existing && false === self::invalidate_versions( $attachment_id, $key, array( $format ) ) ) {
				return 'write-failed';
			}
			return 'conflict';
		}
		if ( $existing ) {
			if ( true !== ( $existing['deliverable'] ?? null ) && ! $retry ) {
				return 'cleanup-required';
			}
			$removed = self::delete_version_files( $attachment_id, $key, $format, true, $retry ? array( $format ) : array() );
			if ( $removed['conflicts'] ) {
				return 'conflict';
			}
			if ( $removed['failed'] ) {
				return 'write-failed';
			}
		}
		if ( ! Disk::publish( $upload, $dest, $sha1 ) ) {
			return 'write-failed';
		}
		if ( ! State::record_version( $attachment_id, $key, $format, $record ) ) {
			return 'write-failed';
		}
		return 'done';
	}

	/**
	 * Marks versions non-deliverable and purges their URLs before a source changes.
	 *
	 * @param int           $attachment_id Attachment ID.
	 * @param string        $key           File key.
	 * @param string[]|null $formats       Formats, or null for all.
	 * @return string[]|false Newly invalidated formats, or false on a metadata failure.
	 */
	public static function invalidate_versions( int $attachment_id, string $key, ?array $formats = null ) {
		$changed = State::invalidate_versions( $attachment_id, $key, $formats );
		if ( false !== $changed ) {
			Disk::purge_cache( $attachment_id, array_map( static fn( string $name ): string => $key . '.' . $name, $changed ) );
		}
		return $changed;
	}

	/**
	 * Restores only the versions invalidated by a failed source write.
	 *
	 * @param int                                 $attachment_id Attachment ID.
	 * @param array<string, mixed>                $file          Source file as checked by the job.
	 * @param array<string, array<string, mixed>> $versions      Records before invalidation.
	 * @param string[]                            $changed       Formats invalidated by the write.
	 */
	private static function restore_invalidated_versions( int $attachment_id, array $file, array $versions, array $changed ): void {
		$key  = (string) $file['key'];
		$path = (string) $file['path'];
		$hash = (string) ( $file['fingerprint'] ?? '' );
		if ( ! $changed || '' === $hash || isset( StaleGuard::marked( $attachment_id )[ $key ] ) || is_link( $path ) || ! is_file( $path ) || sha1_file( $path ) !== $hash ) {
			return;
		}
		foreach ( $changed as $format ) {
			$record  = $versions[ $format ] ?? null;
			$current = State::get( $attachment_id )['versions'][ $key ][ $format ] ?? null;
			if ( ! is_array( $record ) || ! isset( Versions::FORMATS[ $format ] ) || ( $record['source_sha1'] ?? null ) !== $hash ) {
				continue;
			}
			$expected                = $record;
			$expected['deliverable'] = false;
			if ( $current !== $expected || 'owned' !== FilePolicy::version_file( Versions::path( $path, $format ), $record ) || isset( StaleGuard::marked( $attachment_id )[ $key ] ) ) {
				continue;
			}
			if ( ! State::record_version( $attachment_id, $key, $format, $record ) ) {
				error_log( 'Open Image Optimizer could not restore version delivery after a failed source write for attachment ' . $attachment_id . ': ' . $key . '.' . $format ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The job reports the failed write; record this additional failure.
				continue;
			}
			Disk::purge_cache( $attachment_id, array( $key . '.' . $format ) );
		}
	}

	/**
	 * Deletes only versions whose recorded checksum matches the file on disk.
	 * Failed or conflicting records stay non-deliverable for a later user action.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string      $key           File key.
	 * @param string|null $format        Version format, or null for all formats.
	 * @param bool        $purge         Fire cache purge for deleted versions.
	 * @param string[]    $retry         Stale formats this action may retry.
	 * @return array{deleted: string[], failed: string[], conflicts: string[]} Version keys by outcome.
	 */
	public static function delete_version_files( int $attachment_id, string $key, ?string $format = null, bool $purge = true, array $retry = array() ): array {
		$path    = FileSet::path_for( $key );
		$names   = null === $format ? array_keys( Versions::FORMATS ) : array( $format );
		$records = State::get( $attachment_id )['versions'][ $key ] ?? array();
		$result  = array(
			'deleted'   => array(),
			'failed'    => array(),
			'conflicts' => array(),
		);
		$changed = self::invalidate_versions( $attachment_id, $key, $names );
		if ( false === $changed ) {
			foreach ( $names as $name ) {
				if ( isset( $records[ $name ] ) ) {
					$result['failed'][] = $key . '.' . $name;
				}
			}
			return $result;
		}
		foreach ( $names as $name ) {
			$version = null === $path ? null : Versions::path( $path, $name );
			$record  = $records[ $name ] ?? null;
			$label   = $key . '.' . $name;
			if ( $record && ! in_array( $name, $changed, true ) && ! in_array( $name, $retry, true ) ) {
				$result['failed'][] = $label;
				continue;
			}
			$status = null === $version || ! isset( Versions::FORMATS[ $name ] ) ? 'conflict' : FilePolicy::version_file( $version, $record );
			if ( 'conflict' === $status ) {
				$result['conflicts'][] = $label;
				continue;
			}
			if ( 'owned' === $status ) {
				wp_delete_file( $version );
				clearstatcache( true, $version );
				if ( file_exists( $version ) || is_link( $version ) ) {
					$result['failed'][] = $label;
					continue;
				}
				$result['deleted'][] = $label;
			}
			if ( $record && ! State::forget_versions( $attachment_id, $key, $name ) ) {
				$result['failed'][] = $label;
			}
		}
		if ( $purge ) {
			Disk::purge_cache( $attachment_id, $result['deleted'] );
		}
		return $result;
	}

	/**
	 * Moves a file's recorded versions without replacing an occupied destination.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Old file key.
	 * @param string $to            New file key.
	 * @return string[] Version keys that could not be moved or removed.
	 */
	public static function move_version_files( int $attachment_id, string $from, string $to ): array {
		$records = State::get( $attachment_id )['versions'][ $from ] ?? array();
		$old     = FileSet::path_for( $from );
		$new     = FileSet::path_for( $to );
		$failed  = array();
		foreach ( $records as $format => $record ) {
			$format = (string) $format;
			$label  = $from . '.' . $format;
			if ( ! isset( Versions::FORMATS[ $format ] ) || null === $old || null === $new || true !== ( $record['deliverable'] ?? null ) ) {
				$failed[] = $label;
				continue;
			}
			$source = Versions::path( $old, $format );
			$target = Versions::path( $new, $format );
			$marked = self::invalidate_versions( $attachment_id, $from, array( $format ) );
			if (
				false === $marked
				|| 'owned' !== FilePolicy::version_file( $source, $record )
				|| 'missing' !== FilePolicy::version_file( $target, null )
				|| isset( State::get( $attachment_id )['versions'][ $to ][ $format ] )
				|| ! Disk::publish( $source, $target, (string) $record['sha1'] )
			) {
				$failed[] = $label;
				continue;
			}
			if ( ! State::record_version( $attachment_id, $to, $format, $record ) ) {
				$failed[] = $label;
				continue;
			}
			$removed = self::delete_version_files( $attachment_id, $from, $format, true, array( $format ) );
			$failed  = array_merge( $failed, $removed['failed'], $removed['conflicts'] );
			Disk::purge_cache( $attachment_id, array( $to . '.' . $format ) );
		}
		return $failed;
	}

	/**
	 * Exclusively creates a copy of an attachment file in the originals store.
	 *
	 * @param string $source Source path inside uploads.
	 * @param string $target Destination path inside the originals folder.
	 * @param string $sha1   Expected SHA-1 of the source file.
	 */
	public static function write_original( string $source, string $target, string $sha1 ): bool {
		if ( ! FilePolicy::inside_originals( $target, false ) ) {
			return false;
		}
		return Disk::replace( $source, $target, $sha1, true );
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
	 * @param string $sha1 Expected SHA-1 of the original.
	 */
	public static function move_original_file( string $from, string $to, string $sha1 ): bool {
		if ( ! FilePolicy::is_safe_original_key( $from ) || ! FilePolicy::is_safe_original_key( $to ) ) {
			return false;
		}
		$source = OriginalStore::path( $from );
		$target = OriginalStore::path( $to );
		if ( file_exists( $target ) || ! wp_mkdir_p( dirname( $target ) ) ) {
			return false;
		}
		if ( ! Disk::replace( $source, $target, $sha1, true ) ) {
			return false;
		}
		return self::delete_original_file( $from );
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
