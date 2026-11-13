<?php
/**
 * Keeps uploads scanners out of the originals folder.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Originals;

use OpenOptimizer\Media\FileSet;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins that walk the uploads folder see the original copies as files no
 * image uses: Media Cleaner reports them as orphans and moves them to its
 * trash, Media Sync imports them as new images. Both have a filter for
 * leaving folders out; they are used while the originals folder is inside
 * uploads (a folder elsewhere isn't scanned).
 */
final class Scanners {

	/**
	 * Hooks the scanners' exclusion filters. Runs when the plugin file
	 * loads: Media Cleaner reads its list once, in a plugins_loaded
	 * callback that can run before this plugin's.
	 */
	public static function register(): void {
		add_filter( 'wpmc_excluded_dirs', array( self::class, 'media_cleaner' ) );
		add_filter( 'media_sync_filter_is_scan_object_ignored', array( self::class, 'media_sync' ), 10, 2 );
	}

	/**
	 * Media Cleaner skips files and folders by name, at any depth.
	 *
	 * @param mixed $names Names to skip.
	 * @return mixed
	 */
	public static function media_cleaner( $names ) {
		if ( is_array( $names ) && self::in_uploads() ) {
			$names[] = wp_basename( OriginalStore::dir() );
		}
		return $names;
	}

	/**
	 * Media Sync asks about each file and folder by path; a boolean
	 * replaces its own decision, so other paths keep theirs.
	 *
	 * @param mixed $ignored Whether Media Sync skips it.
	 * @param mixed $path    Absolute path.
	 * @return mixed
	 */
	public static function media_sync( $ignored, $path ) {
		return is_string( $path ) && OriginalStore::contains( $path ) ? true : $ignored;
	}

	/**
	 * Whether the originals folder is inside the uploads folder.
	 */
	private static function in_uploads(): bool {
		return null !== FileSet::key_for( OriginalStore::dir() );
	}
}
