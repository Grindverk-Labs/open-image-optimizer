<?php
/**
 * Working with Media Cleaner.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Integrations;

use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Originals\OriginalStore;

defined( 'ABSPATH' ) || exit;

/**
 * Media Cleaner sees the originals as files no image uses, reports them as
 * orphans and moves them to its trash. Its filter leaves folders out by name.
 *
 * It reads the list once, in a plugins_loaded callback that can run before
 * this plugin's, so the filter is added when the plugin file loads.
 */
final class MediaCleaner implements Integration {

	/**
	 * Hooks Media Cleaner's exclusion filter.
	 */
	public static function register(): void {
		add_filter( 'wpmc_excluded_dirs', array( self::class, 'exclude_originals' ) );
	}

	/**
	 * Leaves the originals folder out of its scans. Media Cleaner skips the
	 * name at any depth, so a folder outside uploads, which it doesn't scan,
	 * isn't named.
	 *
	 * @param mixed $names Names to skip.
	 * @return mixed
	 */
	public static function exclude_originals( $names ) {
		if ( is_array( $names ) && null !== FileSet::key_for( OriginalStore::dir() ) ) {
			$names[] = wp_basename( OriginalStore::dir() );
		}
		return $names;
	}
}
