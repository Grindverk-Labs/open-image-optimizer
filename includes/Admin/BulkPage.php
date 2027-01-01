<?php
/**
 * Media › Bulk Optimize, and the Media list's "Optimize" bulk action.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\Support;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The bulk screen: start a run over the whole library
 * or a selection, then follow its progress. The Media list view's bulk
 * action opens it with the selection filled in.
 */
final class BulkPage {

	public const PAGE = 'open-optimizer-bulk';

	public const ACTION = 'open_optimizer_bulk';

	/**
	 * Hooks the page and the bulk action.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_filter( 'bulk_actions-upload', array( self::class, 'add_bulk_action' ) );
		add_filter( 'handle_bulk_actions-upload', array( self::class, 'handle_bulk_action' ), 10, 3 );
	}

	/**
	 * Whether the current user can run bulk work: a manager whose browser
	 * also runs the queue, since only the runner processes a run.
	 */
	public static function allowed(): bool {
		return current_user_can( Capabilities::MANAGE ) && current_user_can( Capabilities::OPTIMIZE );
	}

	/**
	 * Adds the page under Media, for users who can run bulk work.
	 */
	public static function add_page(): void {
		if ( ! self::allowed() ) {
			return;
		}
		$hook = add_media_page(
			__( 'Open Image Optimizer: Bulk Optimize', 'open-image-optimizer' ),
			__( 'Bulk Optimize', 'open-image-optimizer' ),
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
		return admin_url( 'upload.php?page=' . self::PAGE );
	}

	/**
	 * Adds "Optimize" to the Media list's bulk actions.
	 *
	 * @param array<string, string> $actions Bulk actions.
	 * @return array<string, string>
	 */
	public static function add_bulk_action( array $actions ): array {
		if ( self::allowed() ) {
			$actions[ self::ACTION ] = __( 'Optimize', 'open-image-optimizer' );
		}
		return $actions;
	}

	/**
	 * Sends the selection to the Bulk page. Core has checked the list's
	 * nonce before this filter runs.
	 *
	 * @param string $redirect Where core would go.
	 * @param string $action   Chosen action.
	 * @param int[]  $ids      Selected attachments.
	 */
	public static function handle_bulk_action( string $redirect, string $action, array $ids ): string {
		if ( self::ACTION !== $action || ! self::allowed() ) {
			return $redirect;
		}
		return add_query_arg( 'ids', implode( ',', array_map( 'intval', $ids ) ), self::url() );
	}

	/**
	 * The selection passed from the Media list: supported images only.
	 *
	 * @return int[]
	 */
	public static function selection(): array {
		$raw = isset( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only prefill; starting a run is a nonce-checked REST call.
		$ids = array_slice( array_unique( array_filter( array_map( 'intval', explode( ',', $raw ) ) ) ), 0, 5000 );
		return array_values( array_filter( $ids, array( Support::class, 'is_supported' ) ) );
	}

	/**
	 * Enqueues the bulk app.
	 */
	public static function enqueue(): void {
		$handle = Assets::enqueue( 'bulk' );
		wp_enqueue_script( 'wp-a11y' );
		wp_add_inline_script(
			$handle,
			'window.openOptimizerBulk = ' . wp_json_encode(
				array(
					'selected'      => self::selection(),
					'queueUrl'      => QueuePage::url(),
					'logsUrl'       => LogsPage::url(),
					'keepOriginals' => (bool) Settings::get()['keep_originals'],
					// Missing versions are made for images already optimized.
					'webpVersions'  => in_array( 'webp', Versions::enabled(), true ),
					// Shown on the form: a run uses the site's qualities.
					'quality'       => array(
						'jpeg' => (int) Settings::get()['quality']['jpeg'],
						'webp' => (int) Settings::get()['quality']['webp'],
					),
					'confirmed'     => Settings::is_setup_complete(),
					'settingsUrl'   => Setup::url(),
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
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1><div id="open-optimizer-bulk"></div></div>';
	}
}
