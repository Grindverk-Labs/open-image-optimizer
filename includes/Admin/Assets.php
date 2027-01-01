<?php
/**
 * Script registration helper.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Plugin;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues built bundles using their generated .asset.php dependency files.
 */
final class Assets {

	/**
	 * Enqueues build/{name}.js (and .css when present).
	 *
	 * @param string $name Entry name.
	 * @return string Script handle.
	 */
	public static function enqueue( string $name ): string {
		$handle     = 'open-optimizer-' . $name;
		$asset_file = OPEN_OPTIMIZER_DIR . "build/{$name}.asset.php";
		$asset      = is_readable( $asset_file )
			? require $asset_file
			: array(
				'dependencies' => array(),
				'version'      => OPEN_OPTIMIZER_VERSION,
			);

		wp_enqueue_script(
			$handle,
			OPEN_OPTIMIZER_URL . "build/{$name}.js",
			$asset['dependencies'],
			$asset['version'],
			array( 'in_footer' => true )
		);
		wp_set_script_translations( $handle, 'open-image-optimizer', OPEN_OPTIMIZER_DIR . 'languages' );
		// The REST protocol this page is built for, sent with its requests: a page
		// left open across an update that changed it is told to reload.
		wp_add_inline_script( $handle, 'window.openOptimizerProtocol = ' . Plugin::REST_PROTOCOL . ';', 'before' );

		if ( is_readable( OPEN_OPTIMIZER_DIR . "build/{$name}.css" ) ) {
			wp_enqueue_style(
				$handle,
				OPEN_OPTIMIZER_URL . "build/{$name}.css",
				in_array( 'wp-components', $asset['dependencies'], true ) ? array( 'wp-components' ) : array(),
				$asset['version']
			);
		}

		return $handle;
	}

	/**
	 * The size limits, for pages that explain why a file is over one.
	 *
	 * @return array{maxBytes: int, maxMegapixels: int}
	 */
	public static function limits(): array {
		$limits = Settings::get()['limits'];
		return array(
			'maxBytes'      => (int) $limits['max_bytes'],
			'maxMegapixels' => (int) $limits['max_megapixels'],
		);
	}

	/**
	 * URL of the codec worker and the directory holding codec binaries.
	 *
	 * @return array{workerUrl: string, codecBase: string}
	 */
	public static function worker_config(): array {
		$asset_file = OPEN_OPTIMIZER_DIR . 'build/optimize-worker.js';
		$version    = is_readable( $asset_file ) ? (string) filemtime( $asset_file ) : OPEN_OPTIMIZER_VERSION;
		return array(
			'workerUrl' => add_query_arg( 'ver', $version, OPEN_OPTIMIZER_URL . 'build/optimize-worker.js' ),
			'codecBase' => OPEN_OPTIMIZER_URL . 'build/codecs/',
		);
	}
}
