<?php
/**
 * Versions of an attachment's files in another format.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\Lock;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Settings\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A version is an extra file beside the file it was made from, named after it
 * (`photo-1024x768.jpg.webp`). The file itself keeps its name, format and
 * URL. The plugin's attachment state is the only list of versions.
 */
final class Versions {

	/** Version formats and their MIME types. */
	public const FORMATS = array( 'webp' => 'image/webp' );

	/** Formats a version can be made from. */
	private const SOURCE_MIMES = array( 'image/jpeg', 'image/png' );

	/**
	 * Whether Performance Lab's Modern Image Formats plugin is active: it
	 * makes WebP or AVIF files itself (and can serve them), so this plugin
	 * makes and serves no versions meanwhile. Its main file defines this
	 * constant (checked against version 2.7.1). Read at run time: it loads
	 * after this plugin.
	 */
	public static function blocked(): bool {
		/**
		 * Filters whether the plugin makes and serves no versions in other
		 * formats because another plugin makes modern formats.
		 *
		 * @param bool $blocked True while Modern Image Formats is active.
		 */
		return (bool) apply_filters( 'open_optimizer_versions_blocked', defined( 'WEBP_UPLOADS_VERSION' ) );
	}

	/**
	 * The formats turned on in the settings; none while Modern Image Formats
	 * is active.
	 *
	 * @return string[]
	 */
	public static function enabled(): array {
		if ( self::blocked() ) {
			return array();
		}
		$formats = (array) ( Settings::get()['formats'] ?? array() );
		$on      = array();
		foreach ( array_keys( self::FORMATS ) as $format ) {
			if ( ! empty( $formats[ $format ] ) ) {
				$on[] = $format;
			}
		}
		return $on;
	}

	/**
	 * The formats a job's file gets versions in: the job's targets, for JPEG
	 * and PNG files only (by the file's own name: WordPress can write sizes
	 * in another format than the upload), except `original_image`, which
	 * WordPress never serves.
	 *
	 * @param array<string, mixed> $options       Job options.
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $key           File key.
	 * @return string[]
	 */
	public static function targets_for( array $options, int $attachment_id, string $key ): array {
		$targets = array_values( array_intersect( (array) ( $options['targets'] ?? array() ), array_keys( self::FORMATS ) ) );
		if ( ! $targets || ! in_array( wp_check_filetype( wp_basename( $key ) )['type'], self::SOURCE_MIMES, true ) ) {
			return array();
		}
		$names = FileSet::size_names( $attachment_id )[ $key ] ?? array();
		return array( 'original_image' ) === $names ? array() : $targets;
	}

	/**
	 * Why an image gets no versions at all, or null.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function skip_reason( int $attachment_id ): ?string {
		return Offload::offloads( $attachment_id ) ? 'offloaded' : null;
	}

	/**
	 * Path of a file's version.
	 *
	 * @param string $path   Path of the file.
	 * @param string $format Version format.
	 */
	public static function path( string $path, string $format ): string {
		return $path . '.' . $format;
	}

	/**
	 * A file's recorded versions that exist on disk.
	 *
	 * @param array<string, array<string, mixed>> $records Recorded versions of the file, by format.
	 * @param string                              $path    Path of the file.
	 * @return array<string, array<string, mixed>> Format => { bytes, quality, lossy }.
	 */
	public static function existing( array $records, string $path ): array {
		$versions = array();
		foreach ( $records as $format => $record ) {
			if ( true === ( $record['deliverable'] ?? null ) && isset( self::FORMATS[ $format ] ) && is_file( self::path( $path, $format ) ) ) {
				$versions[ $format ] = $record;
			}
		}
		return $versions;
	}

	/**
	 * Whether a recorded version can be sent to browsers: it exists, and the
	 * file it was made from still has the same size. Another plugin may have
	 * put a new picture there, which the version doesn't show.
	 *
	 * @param array<string, mixed> $record Version record.
	 * @param string               $path   Path of the file.
	 * @param string               $format Version format.
	 */
	public static function is_current( array $record, string $path, string $format ): bool {
		if ( true !== ( $record['deliverable'] ?? null ) || ! is_file( self::path( $path, $format ) ) ) {
			return false;
		}
		return ! isset( $record['source_bytes'] ) || ! is_file( $path ) || filesize( $path ) === $record['source_bytes'];
	}

	/**
	 * Settles the versions of a file once its result is recorded: each target
	 * format ends with this run's accepted version or none. Versions are only
	 * considered when the file stands as served: replaced now, kept because
	 * the optimized file wasn't smaller, or left alone by a bulk run that
	 * only makes its missing versions. A kept file must still be
	 * the one the job leased (a replaced one was checked by Replacer). A
	 * rejected version never changes the file's outcome. A file that changed
	 * (replaced now, or found changed since the lease) loses its versions in
	 * the formats this run didn't make: they show the old pixels. A version that
	 * wasn't smaller is remembered with the file as served and the settings,
	 * so bulk runs don't make it again (State `declined`).
	 *
	 * @param array<string, mixed>  $item     Job item.
	 * @param string[]              $targets  Requested formats (targets_for()).
	 * @param array<string, mixed>  $result   The file's result: status, reason, versions (cleaned reports).
	 * @param array<string, string> $uploads  Uploaded versions: format => path.
	 * @param array<string, mixed>  $options  The job's options.
	 * @param string[]              $invalidated Formats invalidated by this source replacement.
	 * @return array<string, array<string, mixed>> Format => version result.
	 */
	public static function settle( array $item, array $targets, array $result, array $uploads, array $options, array $invalidated = array() ): array {
		$attachment_id = (int) $item['attachment_id'];
		$key           = (string) $item['file_key'];
		$replaced      = 'done' === $result['status'];
		$served        = $replaced || ( 'skipped' === $result['status'] && in_array( $result['reason'], array( 'not-smaller', 'versions-only' ), true ) );
		$targets       = $served ? $targets : array();
		$settled       = array();
		if ( $replaced || ( 'skipped' === $result['status'] && 'stale' === $result['reason'] ) ) {
			foreach ( array_diff( array_keys( self::FORMATS ), $targets ) as $format ) {
				$removed = self::delete( $attachment_id, $key, $format, true, $invalidated );
				if ( $removed['conflicts'] || $removed['failed'] ) {
					$settled[ $format ] = FilePolicy::outcome( 'failed', $removed['conflicts'] ? 'version-conflict' : 'version-delete-failed' );
				}
			}
		}
		if ( ! $targets ) {
			return $settled;
		}
		$reports = (array) ( $result['versions'] ?? array() );
		$skip    = self::skip_reason( $attachment_id );
		$mime    = (string) ( FileSet::file( $attachment_id, $key, false )['mime'] ?? '' );
		foreach ( $targets as $format ) {
			if ( null !== $skip ) {
				$settled[ $format ] = FilePolicy::outcome( 'skipped', $skip );
				continue;
			}
			$hash    = JobService::settings_hash( $options, $mime, $format );
			$report  = (array) ( $reports[ $format ] ?? array() );
			$version = array_intersect_key( $report, array_flip( array( 'reason', 'detail', 'metadata', 'notes', 'encoding' ) ) );
			if ( ! $report ) {
				$outcome = FilePolicy::outcome( 'failed', 'missing-version' );
			} elseif ( 'optimized' !== $report['outcome'] ) {
				$outcome = FilePolicy::outcome( $report['outcome'], (string) $report['reason'] );
			} elseif ( ! isset( $uploads[ $format ] ) ) {
				$outcome = FilePolicy::outcome( 'failed', 'missing-file' );
			} else {
				$fingerprint = $replaced ? null : (string) $item['fingerprint'];
				$outcome     = self::accept( $attachment_id, $key, $format, $uploads[ $format ], $hash, $report['encoding'] ?? null, $fingerprint, in_array( $format, $invalidated, true ) );
			}
			if ( 'done' !== $outcome['status'] && ! in_array( $outcome['reason'] ?? '', array( 'version-conflict', 'version-cleanup', 'write-failed' ), true ) ) {
				// The job purges the version URLs when it finishes.
				$removed = self::delete( $attachment_id, $key, $format, false, $invalidated );
				if ( $removed['conflicts'] || $removed['failed'] ) {
					$outcome = FilePolicy::outcome( 'failed', $removed['conflicts'] ? 'version-conflict' : 'version-delete-failed' );
				}
			}
			if ( 'done' === $outcome['status'] ) {
				State::forget_declined( $attachment_id, $key, $format );
			} elseif ( 'not-smaller' === ( $outcome['reason'] ?? '' ) ) {
				State::record_declined(
					$attachment_id,
					$key,
					$format,
					array(
						'reason'        => 'not-smaller',
						// The file as served: just written, or as leased.
						'source_sha1'   => $replaced ? (string) ( State::get( $attachment_id )['files'][ $key ]['optimized_sha1'] ?? '' ) : (string) $item['fingerprint'],
						'settings_hash' => $hash,
					)
				);
			}
			$settled[ $format ] = $outcome + $version;
		}
		return $settled;
	}

	/**
	 * Checks a version from the browser against the file it was made from and
	 * writes it beside the file. Nothing is written unless every check passes.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param string                    $key           File key.
	 * @param string                    $format        Version format.
	 * @param string                    $upload        Path of the uploaded version.
	 * @param string                    $settings_hash JobService::settings_hash() for this version.
	 * @param array<string, mixed>|null $encoding      How the browser encoded it ({ mime, lossy, quality }).
	 * @param string|null               $fingerprint   The file's checksum when the job leased it, for a file
	 *                                                 left as it was; null when this run just wrote it.
	 * @param bool                      $retry         This run invalidated the previous version.
	 * @return array{status: string, reason?: string, bytes?: int}
	 */
	public static function accept( int $attachment_id, string $key, string $format, string $upload, string $settings_hash, ?array $encoding = null, ?string $fingerprint = null, bool $retry = false ): array {
		$file = isset( self::FORMATS[ $format ] ) ? FileSet::file( $attachment_id, $key ) : null;
		if ( ! $file || ! is_file( $file['path'] ) ) {
			return FilePolicy::outcome( 'failed', 'missing' );
		}
		// Made from the pixels the job read: a file changed since gets none.
		if ( null !== $fingerprint && $file['fingerprint'] !== $fingerprint ) {
			return FilePolicy::outcome( 'skipped', 'stale' );
		}
		if ( ! in_array( $file['mime'], self::SOURCE_MIMES, true ) ) {
			return FilePolicy::outcome( 'failed', 'unsupported-format' );
		}
		$dest = self::path( $file['path'], $format );
		if ( ! FilePolicy::inside_uploads( $dest ) ) {
			return FilePolicy::outcome( 'failed', 'outside-uploads' );
		}

		// Smaller than the file served without it (the one now on disk).
		$check = FilePolicy::validate_upload( $file, $upload, self::FORMATS[ $format ], (int) $file['bytes'] );
		if ( 'ok' !== $check['status'] ) {
			return $check;
		}
		$bytes = (int) $check['bytes'];

		$sha1 = (string) sha1_file( $upload );
		// The file it was made from: a kept file has no other record, and a
		// file rewritten or renamed behind our back is found by it. Pages
		// compare the size: hashing is too slow there.
		$record = array(
			'bytes'         => $bytes,
			'sha1'          => $sha1,
			'source_sha1'   => $file['fingerprint'],
			'source_bytes'  => (int) $file['bytes'],
			'settings_hash' => $settings_hash,
		);
		if ( $encoding && self::FORMATS[ $format ] === $encoding['mime'] ) {
			$record += array(
				'lossy'   => (bool) $encoding['lossy'],
				'quality' => $encoding['quality'],
			);
		}
		$written = FileStore::write_version( $attachment_id, $key, $format, $upload, $dest, $sha1, $record, $retry );
		if ( 'done' !== $written ) {
			$reasons = array(
				'conflict'         => 'version-conflict',
				'cleanup-required' => 'version-cleanup',
			);
			return FilePolicy::outcome( 'failed', $reasons[ $written ] ?? 'write-failed' );
		}
		return array(
			'status'     => 'done',
			'bytes'      => $bytes,
			// The file it stands in for, as served now.
			'file_bytes' => (int) $file['bytes'],
		);
	}

	/**
	 * Deletes a file's versions only when their recorded identities match.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string      $key           File key.
	 * @param string|null $format        Version format, or null for all.
	 * @param bool        $purge         Fire the cache purge for the deleted versions (false when the caller purges).
	 * @param string[]    $retry         Stale formats this action may retry.
	 * @return array{deleted: string[], failed: string[], conflicts: string[]} Version keys by outcome.
	 */
	public static function delete( int $attachment_id, string $key, ?string $format = null, bool $purge = true, array $retry = array() ): array {
		return FileStore::delete_version_files( $attachment_id, $key, $format, $purge, $retry );
	}

	/**
	 * Deletes every recorded version of an attachment's files, except those of
	 * the files listed.
	 *
	 * @param int                    $attachment_id Attachment ID.
	 * @param string[]               $except        File keys whose versions stay.
	 * @param bool                   $purge         Fire the cache purge (false when the caller purges).
	 * @param array<string,string[]> $retry Stale formats this action may retry, by key.
	 * @return array{deleted: string[], failed: string[], conflicts: string[]} Version keys by outcome.
	 */
	public static function delete_all( int $attachment_id, array $except = array(), bool $purge = true, array $retry = array() ): array {
		$result = array(
			'deleted'   => array(),
			'failed'    => array(),
			'conflicts' => array(),
		);
		foreach ( array_keys( State::get( $attachment_id )['versions'] ) as $key ) {
			if ( ! in_array( (string) $key, $except, true ) ) {
				$part = self::delete( $attachment_id, (string) $key, null, false, $retry[ $key ] ?? array() );
				foreach ( array_keys( $result ) as $name ) {
					$result[ $name ] = array_merge( $result[ $name ], $part[ $name ] );
				}
			}
		}
		if ( $purge ) {
			Disk::purge_cache( $attachment_id, $result['deleted'] );
		}
		return $result;
	}

	/**
	 * Space occupied at recorded version paths, including cleanup records.
	 *
	 * @return array{bytes: int, files: int, images: int, pending: int}|WP_Error
	 */
	public static function usage() {
		$usage = array(
			'bytes'   => 0,
			'files'   => 0,
			'images'  => 0,
			'pending' => 0,
		);
		$error = self::each_with_versions(
			static function ( int $id, array $versions ) use ( &$usage ) {
				$has_file = false;
				$marked   = StaleGuard::marked( $id );
				foreach ( $versions as $key => $formats ) {
					$source = FileSet::path_for( (string) $key );
					foreach ( (array) $formats as $format => $record ) {
						$deliverable = ! isset( $marked[ $key ] ) && true === ( $record['deliverable'] ?? null );
						$path        = null === $source ? null : self::path( $source, (string) $format );
						if ( null !== $path ) {
							clearstatcache( true, $path );
						}
						if ( null === $path || ! FilePolicy::inside_uploads( $path ) || is_link( $path ) || ! is_file( $path ) ) {
							++$usage['pending'];
							continue;
						}
						if ( ! $deliverable ) {
							++$usage['pending'];
						}
						$bytes = filesize( $path );
						if ( false === $bytes ) {
							return new WP_Error( 'open_optimizer_version_usage', __( 'The WebP storage could not be measured.', 'open-optimizer' ), array( 'status' => 500 ) );
						}
						$has_file = true;
						++$usage['files'];
						$usage['bytes'] += $bytes;
					}
				}
				$usage['images'] += $has_file ? 1 : 0;
				return null;
			}
		);
		return $error ?? $usage;
	}

	/**
	 * Deletes every image's versions and their records.
	 *
	 * @param bool $purge Fire the cache purge for each image.
	 * @return array{deleted: int, failed: int, conflicts: int, failed_ids: int[]}|WP_Error Image counts and failed IDs.
	 */
	public static function delete_everywhere( bool $purge = true ) {
		$counts = array(
			'deleted'    => 0,
			'failed'     => 0,
			'conflicts'  => 0,
			'failed_ids' => array(),
		);
		$error  = self::each_with_versions(
			static function ( int $id, array $versions ) use ( &$counts, $purge ): void {
				$retry  = array_fill_keys( array_keys( $versions ), array_keys( self::FORMATS ) );
				$result = Lock::with( $id, static fn() => self::delete_all( $id, array(), $purge, $retry ) );
				if ( is_wp_error( $result ) ) {
					++$counts['failed'];
					$counts['failed_ids'][] = $id;
					return;
				}
				if ( $result['failed'] || $result['conflicts'] ) {
					++$counts['failed'];
					$counts['failed_ids'][] = $id;
				} elseif ( $result['deleted'] ) {
					++$counts['deleted'];
				}
				if ( $result['conflicts'] ) {
					++$counts['conflicts'];
				}
			}
		);
		return $error ?? $counts;
	}

	/**
	 * Calls back for each attachment with recorded versions, in ID order, a
	 * page at a time.
	 *
	 * @param callable $callback Called with the attachment ID (int) and its version records by file key (array).
	 * @return WP_Error|null A read or callback failure.
	 */
	private static function each_with_versions( callable $callback ): ?WP_Error {
		global $wpdb;
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Admin action over this plugin's meta, paged by ID.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d AND meta_value LIKE %s AND meta_value NOT LIKE %s ORDER BY post_id LIMIT 200",
					State::META,
					$after,
					'%' . $wpdb->esc_like( 's:8:"versions";a:' ) . '%',
					'%' . $wpdb->esc_like( 's:8:"versions";a:0:{}' ) . '%'
				)
			);
			if ( $wpdb->last_error ) {
				return new WP_Error( 'open_optimizer_versions_read', __( 'The WebP records could not be read.', 'open-optimizer' ), array( 'status' => 500 ) );
			}
			$full = 200 === count( $rows );
			foreach ( $rows as $row ) {
				$after    = (int) $row->post_id;
				$state    = maybe_unserialize( $row->meta_value );
				$versions = is_array( $state ) && is_array( $state['versions'] ?? null ) ? $state['versions'] : array();
				if ( $versions ) {
					$result = $callback( $after, $versions );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
			}
		} while ( $full );
		return null;
	}

	/**
	 * Moves a file's versions and their records to the name the file was
	 * renamed to. An unmoved version is retained for cleanup.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Old file key.
	 * @param string $to            New file key.
	 * @return string[] Version keys that could not be moved or removed.
	 */
	public static function move( int $attachment_id, string $from, string $to ): array {
		return FileStore::move_version_files( $attachment_id, $from, $to );
	}
}
