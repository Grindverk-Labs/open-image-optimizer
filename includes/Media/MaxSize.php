<?php
/**
 * The largest size WordPress keeps as an upload's main image.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sets WordPress's "big image" threshold from the settings (`max_size`):
 * WordPress's own (2560 pixels, or what other plugins make it), another
 * size, or no scaling. WordPress does the scaling, as it always has: uploads
 * over the threshold get a `-scaled` main image and keep the full-size upload
 * as `original_image`. JPEG and WebP from WordPress 5.3, PNG from 6.8.
 *
 * The filter works without the image, so the value WordPress 7.1 gives the
 * browser for client-side media processing (the REST index's
 * `image_size_threshold`, read with placeholder arguments) follows it too.
 */
final class MaxSize {

	public const MIN = 1000;
	public const MAX = 10000;

	/**
	 * Hooks the threshold. Priority 10: another plugin's filter at a later
	 * priority still has the last word.
	 */
	public static function register(): void {
		add_filter( 'big_image_size_threshold', array( self::class, 'threshold' ), 10 );
	}

	/**
	 * The threshold for an upload.
	 *
	 * @param int|false $threshold Pixels, or false for no scaling.
	 * @return int|false
	 */
	public static function threshold( $threshold ) {
		$setting = Settings::get()['max_size'];
		if ( 'off' === $setting['mode'] ) {
			return false;
		}
		return 'custom' === $setting['mode'] ? (int) $setting['px'] : $threshold;
	}
}
