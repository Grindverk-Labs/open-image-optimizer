<?php
/**
 * Media › Optimization Log.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Log\LogRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The log screen: one record per image per job, expandable to its files.
 * Users who may view all logs see everyone's records; others their own.
 */
final class LogsPage {

	public const PAGE = 'open-optimizer-logs';

	/**
	 * Hooks the page.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
	}

	/**
	 * Adds the page under Media.
	 */
	public static function add_page(): void {
		$hook = add_media_page(
			__( 'Open Image Optimizer: Log', 'open-optimizer' ),
			__( 'Optimization Log', 'open-optimizer' ),
			Capabilities::OPTIMIZE,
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
		return admin_url( 'upload.php?page=' . self::PAGE );
	}

	/**
	 * Enqueues the logs app.
	 */
	public static function enqueue(): void {
		$handle = Assets::enqueue( 'logs' );
		wp_enqueue_script( 'wp-a11y' );
		$all = current_user_can( Capabilities::VIEW_ALL_LOGS );
		wp_add_inline_script(
			$handle,
			'window.openOptimizerLogs = ' . wp_json_encode(
				array(
					'canViewAll' => $all,
					'canManage'  => current_user_can( Capabilities::MANAGE ),
					'users'      => $all ? self::users() : array(),
					'filters'    => self::filters(),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Page container; the React app mounts into it.
	 */
	public static function render(): void {
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1><div id="open-optimizer-logs"></div></div>';
	}

	/**
	 * The image and run filters from the links that open the page.
	 *
	 * @return array{attachment: int, run: int}
	 */
	private static function filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		return array(
			'attachment' => isset( $_GET['attachment'] ) ? absint( $_GET['attachment'] ) : 0,
			'run'        => isset( $_GET['run'] ) ? absint( $_GET['run'] ) : 0,
		);
		// phpcs:enable
	}

	/**
	 * Users with records, for the user filter.
	 *
	 * @return array<int, array{id: int, name: string}>
	 */
	private static function users(): array {
		$users = array();
		foreach ( LogRepository::user_ids() as $id ) {
			$user = get_userdata( $id );
			if ( $user ) {
				$users[] = array(
					'id'   => $id,
					'name' => $user->display_name,
				);
			}
		}
		usort( $users, static fn( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) );
		return $users;
	}
}
