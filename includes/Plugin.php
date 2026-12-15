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
use OpenOptimizer\Admin\ToolsPage;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Front\Delivery;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Install\Migrations;
use OpenOptimizer\Media\Caches;
use OpenOptimizer\Media\MaxSize;
use OpenOptimizer\Media\Offload;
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
use OpenOptimizer\Rest\StorageController;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Wires services to WordPress hooks.
 */
final class Plugin {

	/** The namespace of the plugin's REST routes. */
	public const REST_NAMESPACE = 'open-optimizer/v1';

	/**
	 * What the browser and the server exchange over REST. Bump it with any
	 * change to a route's request or response shape, or to anything else a
	 * page left open sends or reads: pages built for another protocol are
	 * told to reload (Migrations::gate()). Other updates leave them working.
	 */
	public const REST_PROTOCOL = 2;

	/**
	 * Registers all hooks. Runs on plugins_loaded.
	 */
	public static function boot(): void {
		Installer::register();
		Migrations::register();
		Retention::register();
		Capabilities::register();
		OriginalStore::register();
		add_action( 'delete_attachment', array( JobService::class, 'on_delete_attachment' ) );
		BulkService::register();
		add_action( 'before_delete_post', array( self::class, 'on_delete_post' ), 10, 2 );
		StaleGuard::register();
		UploadHook::register();
		SiteHealth::register();
		Diagnostics::register();

		add_action(
			'rest_api_init',
			static function (): void {
				( new SettingsController() )->register_routes();
				( new MediaController() )->register_routes();
				( new StorageController() )->register_routes();
				( new QueueController() )->register_routes();
				( new BulkController() )->register_routes();
				( new LogsController() )->register_routes();
				( new DiagnosticsController() )->register_routes();
			}
		);
		FileResponse::register();
		// Jobs finish in REST requests; the notice shows on the next admin page.
		add_action( 'open_optimizer_purge_cache', array( MediaIntegration::class, 'remember_cache_notice' ) );
		Offload::register();
		Caches::register();
		// Front-end image tags; does nothing unless WebP copies are on.
		Delivery::register();
		// WordPress's big image threshold, from the settings.
		MaxSize::register();

		// Heartbeat runs through admin-ajax.php, which is_admin() covers too.
		Runner::register();

		if ( is_admin() ) {
			Setup::register();
			ToolsPage::register();
			QueuePage::register();
			BulkPage::register();
			LogsPage::register();
			MediaIntegration::register();
			MediaSettings::register();
		}
	}

	/**
	 * Runs the attachment deletion handlers for an attachment that was
	 * turned into another post type before it was deleted, such as Media
	 * Cleaner's trash (`wmpc-trash`): WordPress then deletes it as a post,
	 * which fires before_delete_post but never delete_attachment. Its meta,
	 * the only record of its original copies, is still there.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post being deleted.
	 */
	public static function on_delete_post( int $post_id, WP_Post $post ): void {
		if ( 'attachment' === $post->post_type || '' === (string) get_post_meta( $post_id, '_wp_attached_file', true ) ) {
			return;
		}
		OriginalStore::on_delete_attachment( $post_id );
		Offload::on_delete_attachment( $post_id );
		JobService::on_delete_attachment( $post_id );
		BulkService::on_delete_attachment( $post_id );
	}
}
