<?php
/**
 * Drops backups that no longer match their file.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Backup;

use OpenOptimizer\Media\FileSet;

defined( 'ABSPATH' ) || exit;

/**
 * When WordPress writes a size file (a bulk run generating sizes, WP-CLI
 * `media regenerate`, another plugin) over one the plugin optimized, the
 * backup is the original of a file that no longer exists, and the record
 * describes the wrong file. Both are dropped for that file.
 *
 * WordPress names the attachment in `intermediate_image_sizes_advanced`
 * just before making its sizes, and each new file in
 * `image_make_intermediate_size`.
 */
final class StaleGuard {

	/**
	 * The attachment whose sizes WordPress is making, if any.
	 *
	 * @var int
	 */
	private static int $attachment_id = 0;

	/**
	 * Hooks the size-generation filters.
	 */
	public static function register(): void {
		add_filter( 'intermediate_image_sizes_advanced', array( self::class, 'remember' ), PHP_INT_MAX, 3 );
		add_filter( 'image_make_intermediate_size', array( self::class, 'on_size_written' ) );
	}

	/**
	 * Remembers which attachment the sizes are for.
	 *
	 * @param mixed $sizes         Sizes to make.
	 * @param mixed $meta          Image metadata.
	 * @param mixed $attachment_id Attachment ID.
	 * @return mixed
	 */
	public static function remember( $sizes, $meta = array(), $attachment_id = 0 ) {
		self::$attachment_id = (int) $attachment_id;
		return $sizes;
	}

	/**
	 * Forgets the optimization of a file WordPress just wrote.
	 *
	 * @param mixed $filename Path of the new size file.
	 * @return mixed
	 */
	public static function on_size_written( $filename ) {
		if ( self::$attachment_id && is_string( $filename ) ) {
			$key = FileSet::key_for( $filename );
			if ( null !== $key ) {
				BackupStore::forget_file( self::$attachment_id, $key );
			}
		}
		return $filename;
	}
}
