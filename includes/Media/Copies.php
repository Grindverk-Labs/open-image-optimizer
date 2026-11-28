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
	 * The formats turned on in the settings.
	 *
	 * @return string[]
	 */
	public static function enabled(): array {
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
	 * The formats a job's file gets copies in: the job's targets, except for
	 * `original_image`, which WordPress never serves.
	 *
	 * @param array<string, mixed> $options       Job options.
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $key           File key.
	 * @return string[]
	 */
	public static function targets_for( array $options, int $attachment_id, string $key ): array {
		$targets = array_values( array_intersect( (array) ( $options['targets'] ?? array() ), array_keys( self::FORMATS ) ) );
		if ( ! $targets ) {
			return array();
		}
		$names = FileSet::size_names( $attachment_id )[ $key ] ?? array();
		return array( 'original_image' ) === $names ? array() : $targets;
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
	 * Settles the copies of a file once its result is recorded: each target
	 * format ends with this run's accepted copy or none. Copies are only
	 * considered when the file stands as served: replaced now, or kept
	 * because the optimized file wasn't smaller. A rejected copy never
	 * changes the file's outcome.
	 *
	 * @param array<string, mixed>  $item    Job item.
	 * @param string[]              $targets Requested formats (targets_for()).
	 * @param array<string, mixed>  $result  The file's result: status, reason, copies (cleaned reports).
	 * @param array<string, string> $uploads Uploaded copies: format => path.
	 * @return array<string, array<string, mixed>> Format => copy result.
	 */
	public static function settle( array $item, array $targets, array $result, array $uploads ): array {
		$served = 'done' === $result['status'] || ( 'skipped' === $result['status'] && 'not-smaller' === $result['reason'] );
		if ( ! $targets || ! $served ) {
			return array();
		}
		$attachment_id = (int) $item['attachment_id'];
		$key           = (string) $item['file_key'];
		$reports       = (array) ( $result['copies'] ?? array() );
		$settled       = array();
		foreach ( $targets as $format ) {
			$report = (array) ( $reports[ $format ] ?? array() );
			$copy   = array_intersect_key( $report, array_flip( array( 'reason', 'detail', 'metadata', 'notes', 'encoding' ) ) );
			if ( ! $report ) {
				$outcome = self::outcome( 'failed', 'missing-copy' );
			} elseif ( 'optimized' !== $report['outcome'] ) {
				$outcome = self::outcome( $report['outcome'], (string) $report['reason'] );
			} elseif ( ! isset( $uploads[ $format ] ) ) {
				$outcome = self::outcome( 'failed', 'missing-file' );
			} else {
				$outcome = self::accept( $attachment_id, $key, $format, $uploads[ $format ], $report['encoding'] ?? null );
			}
			if ( 'done' !== $outcome['status'] ) {
				self::delete( $attachment_id, $key, $format );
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
	 * @return array{status: string, reason?: string, bytes?: int}
	 */
	public static function accept( int $attachment_id, string $key, string $format, string $upload, ?array $encoding = null ): array {
		$file = isset( self::FORMATS[ $format ] ) ? FileSet::file( $attachment_id, $key, false ) : null;
		if ( ! $file || ! is_file( $file['path'] ) ) {
			return self::outcome( 'failed', 'missing' );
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
		$record = array(
			'bytes' => $bytes,
			'sha1'  => $sha1,
		);
		if ( $encoding && self::FORMATS[ $format ] === $encoding['mime'] ) {
			$record += array(
				'lossy'   => (bool) $encoding['lossy'],
				'quality' => $encoding['quality'],
			);
		}
		State::record_copy( $attachment_id, $key, $format, $record );
		return array(
			'status' => 'done',
			'bytes'  => $bytes,
		);
	}

	/**
	 * Deletes a file's copy in one format, or in every format, and its record.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string      $key           File key.
	 * @param string|null $format        Copy format, or null for all.
	 * @return string[] Keys of the copies deleted from disk.
	 */
	public static function delete( int $attachment_id, string $key, ?string $format = null ): array {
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
		return $deleted;
	}

	/**
	 * Keys of the copies accepted in a set of results, for purging caches.
	 *
	 * @param array<string, array<string, mixed>> $copies Format => copy result (settle()).
	 * @param string                              $key    File key.
	 * @return string[]
	 */
	public static function accepted_keys( array $copies, string $key ): array {
		$keys = array();
		foreach ( $copies as $format => $copy ) {
			if ( 'done' === ( $copy['status'] ?? '' ) ) {
				$keys[] = $key . '.' . $format;
			}
		}
		return $keys;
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
