<?php
/**
 * Keeping listed attachment metadata through the plugin's own changes.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Puts back the attachment metadata keys listed in `metadata.attachment_meta`
 * (top-level keys of `_wp_attachment_metadata`, such as `image_meta` or a
 * focal-point plugin's key) when a change the plugin makes loses or alters
 * them, for example another plugin's filter on size generation. Applies in
 * every metadata mode: the modes concern embedded metadata only.
 */
final class MetaGuard {

	/**
	 * Runs a change to an attachment and restores its listed keys afterwards.
	 *
	 * @template T
	 * @param int           $attachment_id Attachment ID.
	 * @param callable(): T $change        The change.
	 * @return T The change's result.
	 */
	public static function during( int $attachment_id, callable $change ) {
		$before = wp_get_attachment_metadata( $attachment_id, true );
		$kept   = is_array( $before ) ? array_intersect_key( $before, array_flip( self::keys() ) ) : array();
		$result = $change();
		if ( $kept ) {
			$after = wp_get_attachment_metadata( $attachment_id, true );
			if ( is_array( $after ) ) {
				$fixed = array_replace( $after, $kept );
				if ( $fixed !== $after ) {
					// Directly, so the update filter that may have dropped them can't again.
					update_post_meta( $attachment_id, '_wp_attachment_metadata', $fixed );
				}
			}
		}
		return $result;
	}

	/**
	 * The listed keys.
	 *
	 * @return string[]
	 */
	private static function keys(): array {
		return array_map( 'strval', (array) Settings::get()['metadata']['attachment_meta'] );
	}
}
