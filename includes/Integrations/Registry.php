<?php
/**
 * The other plugins this plugin works with.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Lists every integration, by when its hooks are added. To support another
 * plugin, add a class that implements Integration and list it here.
 */
final class Registry {

	/**
	 * Hooked when the plugin file loads, which is also during uninstall
	 * (uninstall.php loads the file, but the plugin doesn't boot). For
	 * integrations that must be there while uninstalling puts files back, or
	 * whose plugin asks before this one boots. They can't rely on jobs or
	 * tables.
	 *
	 * @var array<int, class-string<Integration>>
	 */
	public const AT_LOAD = array(
		LiteSpeedCache::class,
		MediaCleaner::class,
		MediaSync::class,
		SuperPageCache::class,
	);

	/**
	 * Hooked when the plugin boots, on plugins_loaded: everything else.
	 *
	 * @var array<int, class-string<Integration>>
	 */
	public const AT_BOOT = array(
		Elementor::class,
		MetaSlider::class,
		ModernImageFormats::class,
		WooCommerce::class,
		WpOffloadMedia::class,
	);

	/**
	 * Adds the hooks needed as soon as the plugin file loads.
	 */
	public static function load(): void {
		foreach ( self::AT_LOAD as $integration ) {
			$integration::register();
		}
	}

	/**
	 * Adds the other integrations' hooks.
	 */
	public static function boot(): void {
		foreach ( self::AT_BOOT as $integration ) {
			$integration::register();
		}
	}
}
