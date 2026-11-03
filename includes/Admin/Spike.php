<?php
/**
 * TEMPORARY codec spike page. Remove before merging feat/scaffold.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Media › Codec spike: runs each codec in the worker on a chosen file.
 */
final class Spike {

	/**
	 * Hooks the page.
	 */
	public static function register(): void {
		add_action(
			'admin_menu',
			static function (): void {
				$hook = add_media_page( 'Codec spike', 'Codec spike', Capabilities::MANAGE, 'open-optimizer-spike', array( self::class, 'render' ) );
				add_action(
					"load-{$hook}",
					static function (): void {
						$handle = Assets::enqueue( 'spike' );
						wp_add_inline_script(
							$handle,
							'window.openOptimizerWorker = ' . wp_json_encode(
								Assets::worker_config() + array(
									'fixtures' => array_map(
										static fn( $f ) => OPEN_OPTIMIZER_URL . 'tests/fixtures/' . basename( $f ),
										glob( OPEN_OPTIMIZER_DIR . 'tests/fixtures/*.{jpg,png,webp}', GLOB_BRACE ) ? glob( OPEN_OPTIMIZER_DIR . 'tests/fixtures/*.{jpg,png,webp}', GLOB_BRACE ) : array()
									),
								)
							) . ';',
							'before'
						);
					}
				);
			}
		);
	}

	/**
	 * Page container.
	 */
	public static function render(): void {
		echo '<div class="wrap"><h1>Codec spike</h1><div id="open-optimizer-spike"></div></div>';
	}
}
