<?php
/**
 * Tools › Image Optimizer: actions on the images already in the library.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * The tools page (notes/tools-page.md): put the original images back, delete
 * the originals, delete the WebP versions. What happens to images from now
 * on is on the settings page (Setup).
 */
final class ToolsPage {

	public const PAGE = 'open-optimizer-tools';

	/**
	 * Hooks the page.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
	}

	/**
	 * Adds the page under Tools.
	 */
	public static function add_page(): void {
		$hook = add_management_page(
			__( 'Open Image Optimizer Tools', 'open-optimizer' ),
			__( 'Image Optimizer', 'open-optimizer' ),
			Capabilities::MANAGE,
			self::PAGE,
			array( self::class, 'render' )
		);
		if ( $hook ) {
			add_action( "load-{$hook}", array( self::class, 'enqueue' ) );
		}
	}

	/**
	 * The page's URL.
	 */
	public static function url(): string {
		return admin_url( 'tools.php?page=' . self::PAGE );
	}

	/**
	 * Enqueues the tools app.
	 */
	public static function enqueue(): void {
		$handle = Assets::enqueue( 'tools' );
		wp_add_inline_script(
			$handle,
			'window.openOptimizerTools = ' . wp_json_encode(
				array(
					'settingsUrl' => Setup::url(),
					// '' for users without the page.
					'bulkUrl'     => BulkPage::allowed() ? BulkPage::url() : '',
				),
				JSON_HEX_TAG | JSON_HEX_AMP
			) . ';',
			'before'
		);
	}

	/**
	 * Page container; the React app mounts into it.
	 */
	public static function render(): void {
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1><div id="open-optimizer-tools"></div></div>';
	}
}
