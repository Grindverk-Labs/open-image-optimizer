<?php
/**
 * Generating an image's missing sizes before a bulk run optimizes it.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Bulk;

use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Media\MetaGuard;
use OpenOptimizer\Media\RescaleGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the registered sizes an image lacks with WordPress's own
 * `wp_update_image_subsizes()`. Sizes that exist are left alone, even if
 * their registered dimensions changed since. Listed attachment metadata is
 * kept (MetaGuard), and other plugins' "replace the original" filters are
 * left out of the metadata saves (RescaleGuard).
 */
final class Regenerator {

	/**
	 * Generates an attachment's missing sizes.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, string> Sizes WordPress couldn't generate: `size:<name>` => `size-not-generated`.
	 */
	public static function fill_missing( int $attachment_id ): array {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$missing = wp_get_missing_image_subsizes( $attachment_id );
		if ( ! $missing ) {
			return array();
		}
		// Core doesn't name the attachment to the size filters on this path.
		$result = MetaGuard::during(
			$attachment_id,
			static fn() => StaleGuard::during(
				$attachment_id,
				static fn() => RescaleGuard::during( static fn() => wp_update_image_subsizes( $attachment_id ) )
			)
		);
		$still  = is_wp_error( $result ) ? $missing : wp_get_missing_image_subsizes( $attachment_id );

		$skipped = array();
		foreach ( array_keys( $still ) as $name ) {
			$skipped[ 'size:' . $name ] = 'size-not-generated';
		}
		return $skipped;
	}
}
