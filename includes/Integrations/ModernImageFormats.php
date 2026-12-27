<?php
/**
 * Working with Performance Lab's Modern Image Formats.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Modern Image Formats makes WebP or AVIF files itself (and can serve them),
 * so this plugin makes and serves no versions while it is active.
 */
final class ModernImageFormats implements Integration {

	/**
	 * Hooks the plugin's own filter, before the default priority: a site's
	 * callback gets this answer and can change it.
	 */
	public static function register(): void {
		add_filter( 'open_optimizer_versions_blocked', array( self::class, 'block_versions' ), 1 );
	}

	/**
	 * Its main file defines the constant (checked against version 2.7.1).
	 *
	 * @param mixed $blocked Whether versions are blocked.
	 * @return mixed
	 */
	public static function block_versions( $blocked ) {
		return defined( 'WEBP_UPLOADS_VERSION' ) ? true : $blocked;
	}
}
