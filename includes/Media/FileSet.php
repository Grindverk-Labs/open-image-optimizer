<?php
/**
 * The files that make up one attachment.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves an attachment into its files on disk: the attached file (the
 * `-scaled` copy when there is one), every generated size, and the
 * pre-scaling `original_image`.
 *
 * Files are keyed by their path relative to the uploads base directory, so
 * a file shared by several size names is listed once. Paths are built
 * server-side only and must resolve inside the uploads directory.
 *
 * Order: the full file first, then sizes from small to large, then
 * `original_image`.
 *
 * Each record also lists the file's versions in other formats that are
 * recorded and on disk (`versions`: format => record, see State).
 */
final class FileSet {

	/**
	 * Lists an attachment's files.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $fingerprints  Hash each file (needed to start jobs and accept results, not to show status).
	 * @return array<string, array<string, mixed>> File key => file record (see describe()).
	 */
	public static function for_attachment( int $attachment_id, bool $fingerprints = true ): array {
		$state     = State::get( $attachment_id );
		$originals = State::originals( $attachment_id );
		$files     = array();
		foreach ( self::paths( $attachment_id ) as $key => list( $names, $path ) ) {
			$files[ $key ]               = self::describe( $key, $names[0], $path, $state['files'][ $key ] ?? null, $originals[ $key ] ?? null, $fingerprints, $state['versions'][ $key ] ?? array() );
			$files[ $key ]['size_names'] = $names;
			$files[ $key ]['versions']   = Versions::existing( $state['versions'][ $key ] ?? array(), $path );
		}
		return $files;
	}

	/**
	 * One file of an attachment, without reading or hashing the others.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           File key.
	 * @param bool   $fingerprint   Hash the file.
	 * @return array<string, mixed>|null File record, or null when the attachment has no such file.
	 */
	public static function file( int $attachment_id, string $key, bool $fingerprint = true ): ?array {
		$paths = self::paths( $attachment_id );
		if ( ! isset( $paths[ $key ] ) ) {
			return null;
		}
		list( $names, $path ) = $paths[ $key ];
		$state                = State::get( $attachment_id );
		$file                 = self::describe( $key, $names[0], $path, $state['files'][ $key ] ?? null, State::originals( $attachment_id )[ $key ] ?? null, $fingerprint, $state['versions'][ $key ] ?? array() );
		$file['size_names']   = $names;
		$file['versions']     = Versions::existing( $state['versions'][ $key ] ?? array(), $path );
		return $file;
	}

	/**
	 * Runs `$work` with an attachment's files read from metadata that isn't
	 * saved yet (`wp_generate_attachment_metadata` runs before the save).
	 *
	 * @template T
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $metadata      The metadata about to be saved.
	 * @param callable(): T        $work          Work to do.
	 * @return T
	 */
	public static function with_metadata( int $attachment_id, array $metadata, callable $work ) {
		$current = static fn( $data, $id ) => (int) $id === $attachment_id ? $metadata : $data;
		add_filter( 'wp_get_attachment_metadata', $current, 1000, 2 );
		try {
			return $work();
		} finally {
			remove_filter( 'wp_get_attachment_metadata', $current, 1000 );
		}
	}

	/**
	 * The files WordPress keeps from before the image was edited
	 * (`_wp_attachment_backup_sizes`), so that "Restore original image" can
	 * undo the edit. They aren't the attachment's files and are never
	 * optimized, but one optimized before the edit has its original put back
	 * with the others.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, array<string, mixed>> File key => file record (see describe()), without fingerprints.
	 */
	public static function backups( int $attachment_id ): array {
		$attached = get_attached_file( $attachment_id, true );
		$backups  = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		if ( ! $attached || ! is_array( $backups ) ) {
			return array();
		}
		$current   = self::paths( $attachment_id );
		$state     = State::get( $attachment_id );
		$originals = State::originals( $attachment_id );
		$files     = array();
		foreach ( $backups as $name => $backup ) {
			if ( ! is_array( $backup ) || empty( $backup['file'] ) ) {
				continue;
			}
			$path = dirname( $attached ) . '/' . wp_basename( (string) $backup['file'] );
			$key  = self::key_for( $path );
			if ( null === $key || isset( $current[ $key ] ) ) {
				continue;
			}
			if ( isset( $files[ $key ] ) ) {
				$files[ $key ]['size_names'][] = (string) $name;
				continue;
			}
			$files[ $key ]             = self::describe( $key, (string) $name, $path, $state['files'][ $key ] ?? null, $originals[ $key ] ?? null, false, $state['versions'][ $key ] ?? array() );
			$files[ $key ]['versions'] = Versions::existing( $state['versions'][ $key ] ?? array(), $path );
		}
		return $files;
	}

	/**
	 * The attachment's files, then those WordPress kept from before an edit:
	 * every file whose original "Restore original images" puts back.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, array<string, mixed>> File key => file record (see describe()), without fingerprints.
	 */
	public static function with_backups( int $attachment_id ): array {
		return self::for_attachment( $attachment_id, false ) + self::backups( $attachment_id );
	}

	/**
	 * The size names of each of an attachment's files, without touching the
	 * files.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, string[]> File key => size names.
	 */
	public static function size_names( int $attachment_id ): array {
		return array_map( static fn( array $entry ): array => $entry[0], self::paths( $attachment_id ) );
	}

	/**
	 * Every file path of an attachment, in processing order, without
	 * touching the files.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, array{0: string[], 1: string}> File key => [ size names, absolute path ].
	 */
	private static function paths( int $attachment_id ): array {
		$attached = get_attached_file( $attachment_id, true );
		if ( ! $attached ) {
			return array();
		}
		$meta = wp_get_attachment_metadata( $attachment_id );
		$meta = is_array( $meta ) ? $meta : array();
		$dir  = dirname( $attached );

		$candidates = array( array( 'full', $attached ) );

		$sizes = $meta['sizes'] ?? array();
		uasort(
			$sizes,
			static fn( $a, $b ): int => ( (int) $a['width'] * (int) $a['height'] ) <=> ( (int) $b['width'] * (int) $b['height'] )
		);
		foreach ( $sizes as $name => $size ) {
			if ( ! empty( $size['file'] ) ) {
				$candidates[] = array( (string) $name, $dir . '/' . wp_basename( $size['file'] ) );
			}
		}
		if ( ! empty( $meta['original_image'] ) ) {
			$candidates[] = array( 'original_image', $dir . '/' . wp_basename( $meta['original_image'] ) );
		}

		$paths = array();
		foreach ( $candidates as list( $name, $path ) ) {
			$key = self::key_for( $path );
			if ( null === $key ) {
				continue;
			}
			if ( isset( $paths[ $key ] ) ) {
				$paths[ $key ][0][] = $name;
			} else {
				$paths[ $key ] = array( array( $name ), $path );
			}
		}
		return $paths;
	}

	/**
	 * Absolute path for a file key, or null when it would leave the uploads
	 * directory.
	 *
	 * @param string $key File key.
	 */
	public static function path_for( string $key ): ?string {
		$path = self::uploads_base() . '/' . ltrim( $key, '/' );
		return self::key_for( $path ) === $key ? $path : null;
	}

	/**
	 * Path relative to the uploads base directory, or null when the path is
	 * outside it (after resolving symlinks and `..`).
	 *
	 * @param string $path Absolute path.
	 */
	public static function key_for( string $path ): ?string {
		return FilePolicy::uploads_relative_key( $path );
	}

	/**
	 * Builds a file record.
	 *
	 * @param string                    $key       File key.
	 * @param string                    $name      First size name.
	 * @param string                    $path      Absolute path.
	 * @param array<string, mixed>|null $optimized Record from State, if optimized.
	 * @param array<string, mixed>|null $original  Manifest entry of its original, if any.
	 * @param bool                      $hash      Compute the fingerprint.
	 * @param array<string, mixed>      $versions    Recorded versions in other formats, by format.
	 * @return array<string, mixed>
	 */
	private static function describe( string $key, string $name, string $path, ?array $optimized, ?array $original, bool $hash, array $versions = array() ): array {
		$file = array(
			'key'         => $key,
			'size_names'  => array( $name ),
			'path'        => $path,
			'mime'        => '',
			'bytes'       => 0,
			'width'       => 0,
			'height'      => 0,
			'fingerprint' => '',
			'changed'     => false,
			'optimized'   => $optimized,
			'original'    => $original,
			'eligible'    => false,
			'reason'      => null,
		);

		if ( ! is_file( $path ) ) {
			$file['reason'] = 'missing';
			return $file;
		}

		$file['mime']        = (string) wp_get_image_mime( $path );
		$size                = '' === $file['mime'] ? false : wp_getimagesize( $path );
		$file['bytes']       = (int) filesize( $path );
		$file['width']       = (int) ( $size[0] ?? 0 );
		$file['height']      = (int) ( $size[1] ?? 0 );
		$file['fingerprint'] = $hash ? (string) sha1_file( $path ) : '';
		$file['changed']     = $hash && self::is_changed( $file, $versions );
		$file['reason']      = self::ineligible_reason( $file );
		$file['eligible']    = null === $file['reason'];
		return $file;
	}

	/**
	 * Whether the live bytes disagree with the record. This doesn't tell us
	 * who changed them, or whether a recorded replacement was ever published.
	 *
	 * @param array<string, mixed> $file   File record, with its fingerprint.
	 * @param array<string, mixed> $versions Recorded versions in other formats, by format.
	 */
	private static function is_changed( array $file, array $versions ): bool {
		if ( $file['optimized'] ) {
			return ( $file['optimized']['optimized_sha1'] ?? null ) !== $file['fingerprint'];
		}
		// Restored, or not replaced: the original holds the current file.
		if ( $file['original'] ) {
			return $file['original']['sha1'] !== $file['fingerprint'];
		}
		// Kept as it was, with versions made from it.
		foreach ( $versions as $version ) {
			if ( is_array( $version ) && isset( $version['source_sha1'] ) && $version['source_sha1'] !== $file['fingerprint'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Why a present file can't be optimized now, or null.
	 *
	 * @param array<string, mixed> $file File record.
	 */
	private static function ineligible_reason( array $file ): ?string {
		if ( ! Support::is_supported_mime( $file['mime'] ) ) {
			return 'unsupported-format';
		}
		if ( Support::is_animated( $file['path'], $file['mime'] ) ) {
			return 'animated';
		}
		// Re-optimization starts from the original, so the limits apply to it.
		$bytes = $file['original'] ? (int) $file['original']['bytes'] : $file['bytes'];
		$limit = Support::limit_reason( $bytes, $file['width'], $file['height'] );
		if ( $limit ) {
			return $limit;
		}
		if ( $file['optimized'] && ! $file['original'] ) {
			return 'no-original'; // Already optimized, and no original kept.
		}
		return null;
	}

	/**
	 * Resolved uploads base directory.
	 */
	private static function uploads_base(): string {
		$base = wp_get_upload_dir()['basedir'];
		$real = realpath( $base );
		return wp_normalize_path( false === $real ? $base : $real );
	}
}
