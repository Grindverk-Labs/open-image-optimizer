<?php
/**
 * Drops originals that no longer match their file.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Originals;

use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Queue\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * When WordPress writes a size file (a bulk run generating sizes, WP-CLI
 * `media regenerate`, another plugin) over one the plugin optimized, the
 * original belongs to a file that no longer exists, and the record
 * describes the wrong file. Both are dropped for that file.
 *
 * WordPress names the attachment before making its sizes, in
 * `intermediate_image_sizes_advanced` (new uploads, full regeneration) or
 * `wp_get_missing_image_subsizes` (`wp_update_image_subsizes()`, which
 * skips the first filter), and each new file in
 * `image_make_intermediate_size`. The attachment is forgotten again once
 * its metadata is generated. The plugin's own size generation names it
 * explicitly with during().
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
		add_filter( 'wp_get_missing_image_subsizes', array( self::class, 'remember' ), PHP_INT_MAX, 3 );
		add_filter( 'image_make_intermediate_size', array( self::class, 'on_size_written' ) );
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'clear' ), PHP_INT_MAX );
	}

	/**
	 * Runs size generation for an attachment with it named, whatever the
	 * filters report meanwhile.
	 *
	 * @template T
	 * @param int           $attachment_id Attachment ID.
	 * @param callable(): T $work          Generation.
	 * @return T
	 */
	public static function during( int $attachment_id, callable $work ) {
		self::$attachment_id = $attachment_id;
		try {
			return $work();
		} finally {
			self::$attachment_id = 0;
		}
	}

	/**
	 * Forgets the attachment once its metadata is generated.
	 *
	 * @param mixed $meta Image metadata.
	 * @return mixed
	 */
	public static function clear( $meta ) {
		self::$attachment_id = 0;
		return $meta;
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
	 * Forgets the optimization of a file WordPress just wrote, under the
	 * attachment's lock so a result saved meanwhile isn't lost. If the lock
	 * times out it is forgotten anyway: keeping the original of an older file
	 * is worse than losing another file's manifest entry, whose original is
	 * adopted again on its next optimization.
	 *
	 * @param mixed $filename Path of the new size file.
	 * @return mixed
	 */
	public static function on_size_written( $filename ) {
		$attachment_id = self::$attachment_id;
		if ( $attachment_id && is_string( $filename ) ) {
			$key = FileSet::key_for( $filename );
			if ( null !== $key ) {
				$invalidate = static fn() => Reconciler::invalidate_file( $attachment_id, $key );
				$result     = Lock::with( $attachment_id, $invalidate );
				if ( is_wp_error( $result ) && 'open_optimizer_locked' === $result->get_error_code() ) {
					$result = $invalidate();
				}
				if ( is_wp_error( $result ) ) {
					wp_trigger_error( __METHOD__, $result->get_error_message() );
				}
			}
		}
		return $filename;
	}
}
