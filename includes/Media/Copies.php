<?php
/**
 * Copies of an attachment's files in another format.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * A copy is an extra file beside the file it was made from, named after it
 * (`photo-1024x768.jpg.webp`). The file itself keeps its name, format and
 * URL. The plugin's attachment state is the only list of copies.
 */
final class Copies {

	/** Copy formats and their MIME types. */
	public const FORMATS = array( 'webp' => 'image/webp' );

	/** Formats a copy can be made from. */
	private const SOURCE_MIMES = array( 'image/jpeg', 'image/png' );

	/**
	 * Whether Performance Lab's Modern Image Formats plugin is active: it
	 * makes WebP or AVIF files itself (and can serve them), so this plugin
	 * makes and serves no copies meanwhile. Its main file defines this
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
	 * The formats a job's file gets copies in: the job's targets, for JPEG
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
	 * Why an image gets no copies at all, or null.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function skip_reason( int $attachment_id ): ?string {
		return Offload::offloads( $attachment_id ) ? 'offloaded' : null;
	}

	/**
	 * Path of a file's copy.
	 *
	 * @param string $path   Path of the file.
	 * @param string $format Copy format.
	 */
	public static function path( string $path, string $format ): string {
		return $path . '.' . $format;
	}

	/**
	 * A file's recorded copies that exist on disk.
	 *
	 * @param array<string, array<string, mixed>> $records Recorded copies of the file, by format.
	 * @param string                              $path    Path of the file.
	 * @return array<string, array<string, mixed>> Format => { bytes, quality, lossy }.
	 */
	public static function existing( array $records, string $path ): array {
		$copies = array();
		foreach ( $records as $format => $record ) {
			if ( isset( self::FORMATS[ $format ] ) && is_file( self::path( $path, $format ) ) ) {
				$copies[ $format ] = $record;
			}
		}
		return $copies;
	}

	/**
	 * Whether a recorded copy can be sent to browsers: it exists, and the
	 * file it was made from still has the same size. Another plugin may have
	 * put a new picture there, which the copy doesn't show.
	 *
	 * @param array<string, mixed> $record Copy record.
	 * @param string               $path   Path of the file.
	 * @param string               $format Copy format.
	 */
	public static function is_current( array $record, string $path, string $format ): bool {
		if ( ! is_file( self::path( $path, $format ) ) ) {
			return false;
		}
		return ! isset( $record['source_bytes'] ) || ! is_file( $path ) || filesize( $path ) === $record['source_bytes'];
	}

	/**
	 * Settles the copies of a file once its result is recorded: each target
	 * format ends with this run's accepted copy or none. Copies are only
	 * considered when the file stands as served: replaced now, kept because
	 * the optimized file wasn't smaller, or left alone by a bulk run that
	 * only makes its missing copies. A kept file must still be
	 * the one the job leased (a replaced one was checked by Replacer). A
	 * rejected copy never changes the file's outcome. A file that changed
	 * (replaced now, or found changed since the lease) loses its copies in
	 * the formats this run didn't make: they show the old pixels. A copy that
	 * wasn't smaller is remembered with the file as served and the settings,
	 * so bulk runs don't make it again (State `declined`).
	 *
	 * @param array<string, mixed>  $item     Job item.
	 * @param string[]              $targets  Requested formats (targets_for()).
	 * @param array<string, mixed>  $result   The file's result: status, reason, copies (cleaned reports).
	 * @param array<string, string> $uploads  Uploaded copies: format => path.
	 * @param string                $settings The job's settings hash (JobService::settings_hash()).
	 * @return array<string, array<string, mixed>> Format => copy result.
	 */
	public static function settle( array $item, array $targets, array $result, array $uploads, string $settings = '' ): array {
		$attachment_id = (int) $item['attachment_id'];
		$key           = (string) $item['file_key'];
		$replaced      = 'done' === $result['status'];
		$served        = $replaced || ( 'skipped' === $result['status'] && in_array( $result['reason'], array( 'not-smaller', 'copies-only' ), true ) );
		$targets       = $served ? $targets : array();
		if ( $replaced || ( 'skipped' === $result['status'] && 'stale' === $result['reason'] ) ) {
			foreach ( array_diff( array_keys( self::FORMATS ), $targets ) as $format ) {
				self::delete( $attachment_id, $key, $format );
			}
		}
		if ( ! $targets ) {
			return array();
		}
		$reports = (array) ( $result['copies'] ?? array() );
		$settled = array();
		$skip    = self::skip_reason( $attachment_id );
		foreach ( $targets as $format ) {
			if ( null !== $skip ) {
				$settled[ $format ] = self::outcome( 'skipped', $skip );
				continue;
			}
			$report = (array) ( $reports[ $format ] ?? array() );
			$copy   = array_intersect_key( $report, array_flip( array( 'reason', 'detail', 'metadata', 'notes', 'encoding' ) ) );
			if ( ! $report ) {
				$outcome = self::outcome( 'failed', 'missing-copy' );
			} elseif ( 'optimized' !== $report['outcome'] ) {
				$outcome = self::outcome( $report['outcome'], (string) $report['reason'] );
			} elseif ( ! isset( $uploads[ $format ] ) ) {
				$outcome = self::outcome( 'failed', 'missing-file' );
			} else {
				$fingerprint = $replaced ? null : (string) $item['fingerprint'];
				$outcome     = self::accept( $attachment_id, $key, $format, $uploads[ $format ], $report['encoding'] ?? null, $fingerprint );
			}
			if ( 'done' !== $outcome['status'] ) {
				// The job purges the copy URLs when it finishes.
				self::delete( $attachment_id, $key, $format, false );
			}
			if ( 'done' === $outcome['status'] ) {
				State::forget_declined( $attachment_id, $key, $format );
			} elseif ( 'not-smaller' === ( $outcome['reason'] ?? '' ) && '' !== $settings ) {
				State::record_declined(
					$attachment_id,
					$key,
					$format,
					array(
						'reason'        => 'not-smaller',
						// The file as served: just written, or as leased.
						'source_sha1'   => $replaced ? (string) ( State::get( $attachment_id )['files'][ $key ]['optimized_sha1'] ?? '' ) : (string) $item['fingerprint'],
						'settings_hash' => $settings,
					)
				);
			}
			$settled[ $format ] = $outcome + $copy;
		}
		return $settled;
	}

	/**
	 * Checks a copy from the browser against the file it was made from and
	 * writes it beside the file. Nothing is written unless every check passes.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param string                    $key           File key.
	 * @param string                    $format        Copy format.
	 * @param string                    $upload        Path of the uploaded copy.
	 * @param array<string, mixed>|null $encoding      How the browser encoded it ({ mime, lossy, quality }).
	 * @param string|null               $fingerprint   The file's checksum when the job leased it, for a file
	 *                                                 left as it was; null when this run just wrote it.
	 * @return array{status: string, reason?: string, bytes?: int}
	 */
	public static function accept( int $attachment_id, string $key, string $format, string $upload, ?array $encoding = null, ?string $fingerprint = null ): array {
		$file = isset( self::FORMATS[ $format ] ) ? FileSet::file( $attachment_id, $key ) : null;
		if ( ! $file || ! is_file( $file['path'] ) ) {
			return self::outcome( 'failed', 'missing' );
		}
		// Made from the pixels the job read: a file changed since gets none.
		if ( null !== $fingerprint && $file['fingerprint'] !== $fingerprint ) {
			return self::outcome( 'skipped', 'stale' );
		}
		if ( ! in_array( $file['mime'], self::SOURCE_MIMES, true ) ) {
			return self::outcome( 'failed', 'unsupported-format' );
		}
		$dest = self::path( $file['path'], $format );
		if ( null === FileSet::key_for( $dest ) ) {
			return self::outcome( 'failed', 'outside-uploads' );
		}

		$bytes = (int) filesize( $upload );
		$mime  = (string) wp_get_image_mime( $upload );
		$size  = '' === $mime ? false : wp_getimagesize( $upload );
		if ( self::FORMATS[ $format ] !== $mime ) {
			return self::outcome( 'failed', 'mime-mismatch' );
		}
		if ( ! $size || (int) $size[0] !== $file['width'] || (int) $size[1] !== $file['height'] ) {
			return self::outcome( 'failed', 'dimensions-changed' );
		}
		if ( Support::is_animated( $upload, $mime ) ) {
			return self::outcome( 'failed', 'animated' );
		}
		// Smaller than the file served without it (the one now on disk).
		if ( $bytes <= 0 || $bytes >= (int) $file['bytes'] ) {
			return self::outcome( 'skipped', 'not-smaller' );
		}

		$sha1 = (string) sha1_file( $upload );
		if ( ! Disk::replace( $upload, $dest, $sha1 ) ) {
			return self::outcome( 'failed', 'write-failed' );
		}
		// The file it was made from: a kept file has no other record, and a
		// file rewritten or renamed behind our back is found by it. Pages
		// compare the size: hashing is too slow there.
		$record = array(
			'bytes'        => $bytes,
			'sha1'         => $sha1,
			'source_sha1'  => $file['fingerprint'],
			'source_bytes' => (int) $file['bytes'],
		);
		if ( $encoding && self::FORMATS[ $format ] === $encoding['mime'] ) {
			$record += array(
				'lossy'   => (bool) $encoding['lossy'],
				'quality' => $encoding['quality'],
			);
		}
		State::record_copy( $attachment_id, $key, $format, $record );
		return array(
			'status'     => 'done',
			'bytes'      => $bytes,
			// The file it stands in for, as served now.
			'file_bytes' => (int) $file['bytes'],
		);
	}

	/**
	 * Deletes a file's copy in one format, or in every format, and its
	 * record. The record goes even if the file can't be deleted: a copy of
	 * a file that changed must never be served.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string      $key           File key.
	 * @param string|null $format        Copy format, or null for all.
	 * @param bool        $purge         Fire the cache purge for the deleted copies (false when the caller purges).
	 * @return string[] Keys of the copies deleted from disk.
	 */
	public static function delete( int $attachment_id, string $key, ?string $format = null, bool $purge = true ): array {
		$path    = FileSet::path_for( $key );
		$deleted = array();
		foreach ( null === $format ? array_keys( self::FORMATS ) : array( $format ) as $name ) {
			$copy = null === $path ? null : self::path( $path, $name );
			if ( $copy && is_file( $copy ) && null !== FileSet::key_for( $copy ) ) {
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
	 * Deletes every recorded copy of an attachment's files, except those of
	 * the files listed.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $except        File keys whose copies stay.
	 * @param bool     $purge         Fire the cache purge (false when the caller purges).
	 * @return string[] Keys of the copies deleted from disk.
	 */
	public static function delete_all( int $attachment_id, array $except = array(), bool $purge = true ): array {
		$deleted = array();
		foreach ( array_keys( State::get( $attachment_id )['copies'] ) as $key ) {
			if ( ! in_array( (string) $key, $except, true ) ) {
				$deleted = array_merge( $deleted, self::delete( $attachment_id, (string) $key, null, false ) );
			}
		}
		if ( $purge ) {
			Disk::purge_cache( $attachment_id, $deleted );
		}
		return $deleted;
	}

	/**
	 * Space the recorded copies use, from their records.
	 *
	 * @return array{bytes: int, files: int, images: int}
	 */
	public static function usage(): array {
		$usage = array(
			'bytes'  => 0,
			'files'  => 0,
			'images' => 0,
		);
		self::each_with_copies(
			static function ( int $id, array $copies ) use ( &$usage ): void {
				++$usage['images'];
				foreach ( $copies as $formats ) {
					foreach ( (array) $formats as $record ) {
						++$usage['files'];
						$usage['bytes'] += (int) ( $record['bytes'] ?? 0 );
					}
				}
			}
		);
		return $usage;
	}

	/**
	 * Deletes every image's copies and their records.
	 *
	 * @param bool $purge Fire the cache purge for each image.
	 * @return int Images whose copies were deleted.
	 */
	public static function delete_everywhere( bool $purge = true ): int {
		$images = 0;
		self::each_with_copies(
			static function ( int $id ) use ( &$images, $purge ): void {
				self::delete_all( $id, array(), $purge );
				++$images;
			}
		);
		return $images;
	}

	/**
	 * Calls back for each attachment with recorded copies, in ID order, a
	 * page at a time.
	 *
	 * @param callable $callback Called with the attachment ID (int) and its copy records by file key (array).
	 */
	private static function each_with_copies( callable $callback ): void {
		global $wpdb;
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Admin action over this plugin's meta, paged by ID.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d AND meta_value LIKE %s AND meta_value NOT LIKE %s ORDER BY post_id LIMIT 200",
					State::META,
					$after,
					'%' . $wpdb->esc_like( 's:6:"copies";a:' ) . '%',
					'%' . $wpdb->esc_like( 's:6:"copies";a:0:{}' ) . '%'
				)
			);
			$full = 200 === count( $rows );
			foreach ( $rows as $row ) {
				$after  = (int) $row->post_id;
				$state  = maybe_unserialize( $row->meta_value );
				$copies = is_array( $state ) && is_array( $state['copies'] ?? null ) ? $state['copies'] : array();
				if ( $copies ) {
					$callback( $after, $copies );
				}
			}
		} while ( $full );
	}

	/**
	 * Moves a file's copies and their records to the name the file was
	 * renamed to. A copy that can't move (something holds its new place)
	 * is deleted.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Old file key.
	 * @param string $to            New file key.
	 */
	public static function move( int $attachment_id, string $from, string $to ): void {
		$records = State::get( $attachment_id )['copies'][ $from ] ?? array();
		$old     = FileSet::path_for( $from );
		$new     = FileSet::path_for( $to );
		foreach ( $records as $format => $record ) {
			$format = (string) $format;
			if ( ! isset( self::FORMATS[ $format ] ) || null === $old || null === $new ) {
				continue;
			}
			$source = self::path( $old, $format );
			$target = self::path( $new, $format );
			if ( is_file( $source ) && ! file_exists( $target ) && @rename( $source, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Failure is handled below; a rename inside uploads.
				State::forget_copies( $attachment_id, $from, $format );
				State::record_copy( $attachment_id, $to, $format, $record );
			}
		}
		// Whatever couldn't move goes.
		self::delete( $attachment_id, $from );
	}

	/**
	 * A copy outcome without a write.
	 *
	 * @param string $status Status.
	 * @param string $reason Reason code.
	 * @return array{status: string, reason: string}
	 */
	private static function outcome( string $status, string $reason ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
		);
	}
}
