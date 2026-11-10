<?php
/**
 * Plugin bootstrap.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer;

use OpenOptimizer\Admin\BulkPage;
use OpenOptimizer\Admin\Diagnostics;
use OpenOptimizer\Admin\LogsPage;
use OpenOptimizer\Admin\MediaIntegration;
use OpenOptimizer\Admin\MediaSettings;
use OpenOptimizer\Admin\QueuePage;
use OpenOptimizer\Admin\Runner;
use OpenOptimizer\Admin\Setup;
use OpenOptimizer\Admin\SiteHealth;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Log\Retention;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\UploadHook;
use OpenOptimizer\Rest\BulkController;
use OpenOptimizer\Rest\DiagnosticsController;
use OpenOptimizer\Rest\FileResponse;
use OpenOptimizer\Rest\LogsController;
use OpenOptimizer\Rest\MediaController;
use OpenOptimizer\Rest\QueueController;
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
		Retention::register();
		Capabilities::register();
		OriginalStore::register();
		add_action( 'delete_attachment', array( JobService::class, 'on_delete_attachment' ) );
		BulkService::register();
		StaleGuard::register();
		UploadHook::register();
		SiteHealth::register();
		Diagnostics::register();

		add_action(
			'rest_api_init',
			static function (): void {
				( new SettingsController() )->register_routes();
				( new MediaController() )->register_routes();
				( new QueueController() )->register_routes();
				( new BulkController() )->register_routes();
				( new LogsController() )->register_routes();
				( new DiagnosticsController() )->register_routes();
			}
		);
		FileResponse::register();
		// Jobs finish in REST requests; the notice shows on the next admin page.
		add_action( 'open_optimizer_purge_cache', array( MediaIntegration::class, 'remember_cache_notice' ) );

		// Heartbeat runs through admin-ajax.php, which is_admin() covers too.
		Runner::register();

		if ( is_admin() ) {
			Setup::register();
			QueuePage::register();
			BulkPage::register();
			LogsPage::register();
			MediaIntegration::register();
			MediaSettings::register();
		}
	}
}
