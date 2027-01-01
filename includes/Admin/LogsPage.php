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

	/** User option for Screen Options' records per page. */
	public const PER_PAGE = 'open_optimizer_logs_per_page';

	/** The REST endpoint's page size limit. */
	private const MAX_PER_PAGE = 100;

	/**
	 * Hooks the page.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_filter( 'set_screen_option_' . self::PER_PAGE, array( self::class, 'save_per_page' ), 10, 3 );
		// Last, so the Screen Options field and the app see the same bounded value.
		add_filter( 'open_optimizer_logs_per_page', array( self::class, 'bound_per_page' ), PHP_INT_MAX );
	}

	/**
	 * Adds the page under Media.
	 */
	public static function add_page(): void {
		$cap  = current_user_can( Capabilities::OPTIMIZE ) ? Capabilities::OPTIMIZE : Capabilities::VIEW_ALL_LOGS;
		$hook = add_media_page(
			__( 'Open Image Optimizer: Log', 'open-image-optimizer' ),
			__( 'Optimization Log', 'open-image-optimizer' ),
			$cap,
			self::PAGE,
			array( self::class, 'render' )
		);
		if ( $hook ) {
			add_action( "load-{$hook}", array( self::class, 'enqueue' ) );
			add_action( "load-{$hook}", array( self::class, 'add_screen_options' ) );
		}
	}

	/**
	 * The page's URL.
	 */
	public static function url(): string {
		return admin_url( 'upload.php?page=' . self::PAGE );
	}

	/**
	 * Adds WordPress's "Number of items per page" field to Screen Options.
	 */
	public static function add_screen_options(): void {
		add_screen_option(
			'per_page',
			array(
				'default' => 50,
				'option'  => self::PER_PAGE,
			)
		);
	}

	/**
	 * Saves the field's value, limited to what the REST endpoint serves.
	 *
	 * @param mixed  $keep   False, or a value another filter accepted.
	 * @param string $option Option name.
	 * @param mixed  $value  Submitted value.
	 * @return int|false
	 */
	public static function save_per_page( $keep, string $option, $value ) {
		$value = (int) $value;
		return $value < 1 ? false : min( self::MAX_PER_PAGE, $value );
	}

	/**
	 * Keeps a page size within what the REST endpoint serves.
	 *
	 * @param mixed $value Page size.
	 */
	public static function bound_per_page( $value ): int {
		return max( 1, min( self::MAX_PER_PAGE, (int) $value ) );
	}

	/**
	 * The current user's records per page. Like a list table, it applies
	 * the filter named after the option, which Screen Options applies too.
	 */
	public static function per_page(): int {
		$value = (int) get_user_option( self::PER_PAGE );
		/** This filter is documented in docs/hooks.md. */
		return self::bound_per_page( apply_filters( 'open_optimizer_logs_per_page', $value < 1 ? 50 : $value ) );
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
					'perPage'    => self::per_page(),
					'limits'     => Assets::limits(),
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
