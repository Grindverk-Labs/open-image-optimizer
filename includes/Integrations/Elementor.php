<?php
/**
 * Working with Elementor.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Integrations;

use OpenOptimizer\Front\Delivery;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Most of Elementor's widgets show images WordPress builds, which are sent as
 * WebP without help. Two things need it (checked against Elementor 4.4.4):
 *
 * - Elementor saves the HTML of widgets, for a day by default, with the URLs
 *   of WebP versions in it. Once those are deleted the images would be broken,
 *   and images optimized since would wait for theirs.
 * - The Image Carousel and the v4 Image element build their own `<img>` tags,
 *   without the attachment's ID.
 */
final class Elementor implements Integration {

	/**
	 * Post meta where Elementor saves a page's HTML; it builds it again when
	 * it is gone. Elementor has no hook to clear it, and its `clear_cache()`
	 * also deletes the pages' CSS files, which cached pages still load.
	 */
	private const SAVED_HTML = '_elementor_element_cache';

	/**
	 * Hooks the plugin's own signals, and Elementor's filter for a widget's HTML.
	 */
	public static function register(): void {
		add_action( 'open_optimizer_purge_cache', array( self::class, 'on_files_changed' ), 10, 2 );
		add_action( 'update_option_' . Settings::OPTION, array( self::class, 'on_settings_changed' ), 10, 2 );
		add_filter( 'elementor/widget/render_content', array( self::class, 'widget' ), 10, 2 );
	}

	/**
	 * Clears the saved HTML when WebP versions were written or deleted.
	 *
	 * @param mixed $attachment_id Attachment ID.
	 * @param mixed $urls          Changed file URLs.
	 */
	public static function on_files_changed( $attachment_id, $urls = array() ): void {
		if ( is_array( $urls ) && preg_grep( '/\.(?:jpe?g|jpe|png)\.webp(?:[?#]|$)/i', $urls ) ) {
			self::clear_saved_html();
		}
	}

	/**
	 * Clears the saved HTML when WebP versions are turned on or off.
	 *
	 * @param mixed $before Settings before.
	 * @param mixed $after  Settings now.
	 */
	public static function on_settings_changed( $before, $after = array() ): void {
		$formats = static fn( $settings ) => is_array( $settings ) ? ( $settings['formats'] ?? null ) : null;
		if ( $formats( $before ) !== $formats( $after ) ) {
			self::clear_saved_html();
		}
	}

	/**
	 * Points the images of the widgets that build their own tags to their WebP
	 * versions.
	 *
	 * @param mixed $html   HTML of the widget.
	 * @param mixed $widget The widget.
	 * @return mixed
	 */
	public static function widget( $html, $widget = null ) {
		if ( ! is_string( $html ) || ! is_object( $widget ) || ! method_exists( $widget, 'get_name' ) ) {
			return $html;
		}
		$name = $widget->get_name();
		$ids  = array();
		if ( 'image-carousel' === $name && method_exists( $widget, 'get_settings_for_display' ) ) {
			$images = $widget->get_settings_for_display( 'carousel' );
			$ids    = is_array( $images ) ? array_column( $images, 'id' ) : array();
		} elseif ( 'e-image' === $name && method_exists( $widget, 'get_atomic_setting' ) ) {
			$image = $widget->get_atomic_setting( 'image' );
			$ids   = is_array( $image ) ? array( $image['id'] ?? 0 ) : array();
		}
		$ids = array_filter( array_map( static fn( $id ): int => is_numeric( $id ) ? (int) $id : 0, $ids ) );
		// With lazy loading on, the carousel keeps the URL in `data-src` alone.
		return $ids ? Delivery::rewrite_all( $html, $ids, 'elementor', 'data-' ) : $html;
	}

	/**
	 * Deletes the HTML Elementor saved, on every page: it doesn't say which
	 * images are in it.
	 */
	private static function clear_saved_html(): void {
		if ( did_action( 'elementor/loaded' ) ) {
			delete_post_meta_by_key( self::SAVED_HTML );
		}
	}
}
