<?php
/**
 * Working with Media Sync.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Integrations;

use OpenOptimizer\Originals\OriginalStore;

defined( 'ABSPATH' ) || exit;

/**
 * Media Sync sees the originals as files no image uses and imports them as
 * new images. Its filter leaves files and folders out by path.
 */
final class MediaSync implements Integration {

	/**
	 * Hooks Media Sync's filter.
	 */
	public static function register(): void {
		add_filter( 'media_sync_filter_is_scan_object_ignored', array( self::class, 'ignore_originals' ), 10, 2 );
	}

	/**
	 * Leaves the originals out. A boolean replaces Media Sync's own decision,
	 * so other paths keep theirs.
	 *
	 * @param mixed $ignored Whether Media Sync skips it.
	 * @param mixed $path    Absolute path.
	 * @return mixed
	 */
	public static function ignore_originals( $ignored, $path ) {
		return is_string( $path ) && OriginalStore::contains( $path ) ? true : $ignored;
	}
}
