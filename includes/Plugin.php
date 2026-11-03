<?php
/**
 * Plugin bootstrap.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer;

use OpenOptimizer\Admin\Setup;
use OpenOptimizer\Admin\SiteHealth;
use OpenOptimizer\Backup\BackupStore;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Rest\FileResponse;
use OpenOptimizer\Rest\MediaController;
use OpenOptimizer\Rest\SettingsController;

defined( 'ABSPATH' ) || exit;

/**
 * Wires services to WordPress hooks.
 */
final class Plugin {

	/**
	 * Registers all hooks. Runs on plugins_loaded.
	 */
	public static function boot(): void {
		Installer::register();
		Capabilities::register();
		BackupStore::register();
		SiteHealth::register();

		add_action(
			'rest_api_init',
			static function (): void {
				( new SettingsController() )->register_routes();
				( new MediaController() )->register_routes();
			}
		);
		FileResponse::register();

		if ( is_admin() ) {
			Setup::register();
		}
	}
}
