<?php
/**
 * File writes shared by the replacer and the originals store.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Byte-exact local file operations inside uploads; WP_Filesystem can't rename atomically.

/**
 * Atomic file replacement and attachment metadata upkeep.
 */
final class Disk {

	/**
	 * Copies `$source` over `$dest` atomically: a temp file in the target
	 * directory, checked against `$sha1`, given the target's permissions,
	 * then published. For a version, recheck ownership after copying
	 * and never rename over a path that was free when the copy began.
	 *
	 * @param string      $source       Source path.
	 * @param string      $dest         Destination path.
	 * @param string|null $sha1         Expected SHA-1 of the copy.
	 * @param string|null $version_sha1 Existing version checksum, empty for an unclaimed version, null for other files.
	 */
	public static function replace( string $source, string $dest, ?string $sha1 = null, ?string $version_sha1 = null ): bool {
		$status = null === $version_sha1 ? null : FilePolicy::version_status( $dest, $version_sha1 );
		if ( 'conflict' === $status ) {
			return false;
		}
		$tmp = self::stage( $source, $dest, $sha1 );
		if ( null === $tmp ) {
			return false;
		}
		if ( null !== $version_sha1 && FilePolicy::version_status( $dest, $version_sha1 ) !== $status ) {
			wp_delete_file( $tmp );
			return false;
		}
		if ( 'absent' === $status ) {
			// link publishes the complete file only if the name is still free.
			$created = function_exists( 'link' ) && @link( $tmp, $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported to caller.
			wp_delete_file( $tmp );
			clearstatcache( true, $dest );
			return $created;
		}
		return self::publish( $tmp, $dest );
	}

	/**
	 * Prepare a complete copy beside its destination without replacing it.
	 *
	 * @param string      $source File to copy.
	 * @param string      $dest   Final destination.
	 * @param string|null $sha1   Expected checksum.
	 * @return string|null Temporary path to publish or delete, null on failure.
	 */
	public static function stage( string $source, string $dest, ?string $sha1 ): ?string {
		if ( is_link( $source ) || ! is_file( $source ) ) {
			return null;
		}
		$tmp = $dest . '.oo-' . wp_generate_password( 8, false ) . '.tmp';
		$in  = @fopen( $source, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the return value.
		if ( false === $in ) {
			return null;
		}
		// Exclusive open ('x') fails if the temp path already exists or is a symlink.
		$out = @fopen( $tmp, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the return value.
		if ( false === $out ) {
			fclose( $in );
			return null;
		}
		$copied = stream_copy_to_stream( $in, $out );
		$closed = fclose( $out );
		fclose( $in );
		if ( false === $copied || ! $closed || ( null !== $sha1 && sha1_file( $tmp ) !== $sha1 ) || is_link( $dest ) ) {
			wp_delete_file( $tmp );
			return null;
		}
		if ( file_exists( $dest ) ) {
			chmod( $tmp, fileperms( $dest ) & 0777 );
		} else {
			chmod( $tmp, defined( 'FS_CHMOD_FILE' ) ? (int) FS_CHMOD_FILE : 0644 );
		}
		return $tmp;
	}

	/**
	 * Publish a staged replacement or discard it on failure.
	 *
	 * @param string $tmp  Staged path.
	 * @param string $dest Destination.
	 */
	public static function publish( string $tmp, string $dest ): bool {
		if ( ! @rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the return value.
			wp_delete_file( $tmp );
			return false;
		}
		clearstatcache( true, $dest );
		return true;
	}

	/**
	 * Updates the `filesize` values in attachment metadata for changed files:
	 * the top-level one for the attached file and `sizes[*].filesize` for
	 * every size stored in a changed file, and in the sizes kept from before
	 * an edit (`_wp_attachment_backup_sizes`). Reads the stored metadata, not the
	 * filtered view, and keeps listed keys (MetaGuard). Other plugins'
	 * "replace the original" filters are left out (RescaleGuard).
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $keys          Changed file keys.
	 */
	public static function update_filesizes( int $attachment_id, array $keys ): void {
		MetaGuard::during(
			$attachment_id,
			static function () use ( $attachment_id, $keys ): void {
				$meta     = wp_get_attachment_metadata( $attachment_id, true );
				$attached = get_attached_file( $attachment_id, true );
				if ( ! is_array( $meta ) || ! $attached ) {
					return;
				}
				clearstatcache();
				if ( in_array( FileSet::key_for( $attached ), $keys, true ) ) {
					$meta['filesize'] = (int) filesize( $attached );
				}
				foreach ( $meta['sizes'] ?? array() as $name => $size ) {
					$path = dirname( $attached ) . '/' . wp_basename( $size['file'] );
					if ( in_array( FileSet::key_for( $path ), $keys, true ) ) {
						$meta['sizes'][ $name ]['filesize'] = (int) filesize( $path );
					}
				}
				RescaleGuard::during( static fn() => wp_update_attachment_metadata( $attachment_id, $meta ) );

				// The files kept from before an edit: "Restore original image"
				// copies these values back into the metadata.
				$backups = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
				if ( is_array( $backups ) ) {
					$updated = $backups;
					foreach ( $backups as $name => $backup ) {
						$path = dirname( $attached ) . '/' . wp_basename( (string) ( $backup['file'] ?? '' ) );
						if ( isset( $backup['filesize'] ) && is_file( $path ) && in_array( FileSet::key_for( $path ), $keys, true ) ) {
							$updated[ $name ]['filesize'] = (int) filesize( $path );
						}
					}
					if ( $updated !== $backups ) {
						update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', $updated );
					}
				}
			}
		);
	}

	/**
	 * Public URLs of uploads files.
	 *
	 * @param string[] $keys File keys.
	 * @return string[]
	 */
	public static function urls( array $keys ): array {
		$base = wp_get_upload_dir()['baseurl'];
		return array_values( array_map( static fn( string $key ): string => $base . '/' . $key, $keys ) );
	}

	/**
	 * Tells caches that an attachment's files changed at the same URLs, or
	 * that its versions in other formats were written or deleted.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $keys          Changed file keys.
	 */
	public static function purge_cache( int $attachment_id, array $keys ): void {
		if ( ! $keys ) {
			return;
		}
		/**
		 * Fires once per attachment after its files were replaced in place
		 * (optimized or restored), or its versions in other formats (`.webp`
		 * beside the file) were written or deleted. Page caches and CDNs
		 * should purge these URLs. Page caches should also purge the pages
		 * that show the attachment when versions are deleted: their images name
		 * the versions, and without JavaScript a browser doesn't fall back from
		 * a missing one.
		 *
		 * @param int      $attachment_id Attachment ID.
		 * @param string[] $urls          Changed file URLs.
		 */
		do_action( 'open_optimizer_purge_cache', $attachment_id, self::urls( $keys ) );
	}
}
