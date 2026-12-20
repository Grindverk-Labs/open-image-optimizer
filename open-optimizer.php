<?php
/**
 * Plugin Name:       Open Image Optimizer
 * Plugin URI:        https://github.com/lonmakes/open-optimizer
 * Description:       Optimize JPEG, PNG, and WebP Media Library images in your browser with bundled WebAssembly codecs. No accounts, services, or server image libraries required.
 * Version:           0.9.12
 * Requires at least: 6.6
 * Requires PHP:      8.0
 * Author:            lonmakes
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       open-optimizer
 * Domain Path:       /languages
 *
 * @package OpenOptimizer
 */

defined( 'ABSPATH' ) || exit;

define( 'OPEN_OPTIMIZER_VERSION', '0.9.12' );
define( 'OPEN_OPTIMIZER_FILE', __FILE__ );
define( 'OPEN_OPTIMIZER_DIR', plugin_dir_path( __FILE__ ) );
define( 'OPEN_OPTIMIZER_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'OpenOptimizer\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) );
		$file     = OPEN_OPTIMIZER_DIR . 'includes/' . $relative . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( OpenOptimizer\Install\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( OpenOptimizer\Log\Retention::class, 'deactivate' ) );

// Before plugins_loaded: Media Cleaner reads its exclusions in its own plugins_loaded callback.
OpenOptimizer\Originals\Scanners::register();
add_action( 'plugins_loaded', array( OpenOptimizer\Plugin::class, 'boot' ) );
