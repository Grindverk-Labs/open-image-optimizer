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
	 * Replaces `$dest` atomically, or exclusively creates a new file.
	 * An incomplete new file is left unreferenced rather than risking deletion
	 * of a file another process may have put at the same path.
	 *
	 * @param string      $source    Source path.
	 * @param string      $dest      Destination path.
	 * @param string|null $sha1      Expected SHA-1 of the copy.
	 * @param bool        $exclusive Only create a new destination; never replace one.
	 */
	public static function replace( string $source, string $dest, ?string $sha1 = null, bool $exclusive = false ): bool {
		return self::write( $source, $dest, $sha1, $exclusive ? 'create' : 'replace' );
	}

	/**
	 * Publishes a complete file without replacing an existing destination.
	 *
	 * @param string $source Source path.
	 * @param string $dest   Destination path.
	 * @param string $sha1   Expected SHA-1 of the copy.
	 */
	public static function publish( string $source, string $dest, string $sha1 ): bool {
		return self::write( $source, $dest, $sha1, 'publish' );
	}

	/**
	 * Copies and publishes according to the requested mode.
	 *
	 * @param string      $source Source path.
	 * @param string      $dest   Destination path.
	 * @param string|null $sha1   Expected SHA-1 of the copy.
	 * @param string      $mode   replace, create, or publish.
	 */
	private static function write( string $source, string $dest, ?string $sha1, string $mode ): bool {
		if ( is_link( $dest ) || is_link( $source ) || ! is_file( $source ) ) {
			return false;
		}
		if ( 'publish' === $mode && ! function_exists( 'link' ) ) {
			return false;
		}
		$tmp = 'create' === $mode ? $dest : $dest . '.oo-' . wp_generate_password( 8, false ) . '.tmp';
		$in  = @fopen( $source, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the return value.
		if ( false === $in ) {
			return false;
		}
		// Exclusive open ('x') fails if the temp path already exists or is a symlink.
		$out = @fopen( $tmp, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the return value.
		if ( false === $out ) {
			fclose( $in );
			return false;
		}
		$copied = stream_copy_to_stream( $in, $out );
		$closed = fclose( $out );
		fclose( $in );
		if ( false === $copied || ! $closed ) {
			if ( 'create' !== $mode ) {
				self::remove_temporary( $tmp, 'publish' === $mode );
			}
			return false;
		}
		if ( null !== $sha1 && sha1_file( $tmp ) !== $sha1 ) {
			if ( 'create' !== $mode ) {
				self::remove_temporary( $tmp, 'publish' === $mode );
			}
			return false;
		}
		if ( 'replace' === $mode && file_exists( $dest ) ) {
			chmod( $tmp, fileperms( $dest ) & 0777 );
		} else {
			chmod( $tmp, defined( 'FS_CHMOD_FILE' ) ? (int) FS_CHMOD_FILE : 0644 );
		}
		if ( 'publish' === $mode ) {
			$published = @link( $tmp, $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the return value.
			self::remove_temporary( $tmp, true );
			if ( ! $published ) {
				return false;
			}
		} elseif ( 'replace' === $mode && ! @rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the return value.
			self::remove_temporary( $tmp, false );
			return false;
		}
		clearstatcache( true, $dest );
		return true;
	}

	/**
	 * Removes a temporary file created by this operation.
	 *
	 * @param string $path   Temporary path created by this operation.
	 * @param bool   $report Report a temporary file left by publication.
	 */
	private static function remove_temporary( string $path, bool $report ): void {
		wp_delete_file( $path );
		clearstatcache( true, $path );
		if ( $report && ( file_exists( $path ) || is_link( $path ) ) ) {
			error_log( 'Open Image Optimizer could not remove a temporary version file: ' . $path ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A failed cleanup must not go unnoticed.
		}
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
