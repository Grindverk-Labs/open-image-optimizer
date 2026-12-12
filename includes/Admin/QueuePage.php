<?php
/**
 * Media › Optimization Queue.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * The queue screen (stage 4, Q17): active jobs (everyone's for managers,
 * one's own otherwise) with Pause, Resume, Cancel and Take over, paginated,
 * a bulk run as one row (stage 5), jobs finished in the last day, and this
 * browser's runner numbers.
 */
final class QueuePage {

	public const PAGE = 'open-optimizer-queue';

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
			__( 'Open Image Optimizer: Queue', 'open-optimizer' ),
			__( 'Optimization Queue', 'open-optimizer' ),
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
	 * Enqueues the queue app.
	 */
	public static function enqueue(): void {
		$handle = Assets::enqueue( 'queue' );
		wp_enqueue_script( 'wp-a11y' );
		wp_add_inline_script(
			$handle,
			'window.openOptimizerQueue = ' . wp_json_encode(
				array(
					'canManage' => current_user_can( Capabilities::MANAGE ),
					'userId'    => get_current_user_id(),
					'bulkUrl'   => BulkPage::url(),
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
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1><div id="open-optimizer-queue"></div></div>';
	}
}
