<?php
/**
 * Queue runner on every admin page.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Capabilities;
use OpenOptimizer\Install\Migrations;
use OpenOptimizer\Plugin;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\Progress;
use WP_Admin_Bar;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the queue runner on every wp-admin page (not the network admin) for
 * users who may optimize, and adds its status
 * widget to the admin bar. Heartbeat carries the user's queue size, so an
 * idle runner hears about new work without polling of its own.
 */
final class Runner {

	public const HANDLE = 'open-optimizer-runner';

	/** Admin bar node ID. */
	public const NODE = 'open-optimizer-queue';

	/** Screens that show the progress notice: the Media Library and Add New. */
	private const PROGRESS_SCREENS = array( 'upload', 'media' );

	/**
	 * Hooks the runner.
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_bar_menu', array( self::class, 'admin_bar' ), 100 );
		add_action( 'admin_notices', array( self::class, 'progress_notice' ) );
		add_filter( 'heartbeat_received', array( self::class, 'heartbeat' ), 10, 2 );
	}

	/**
	 * Whether this request's user gets the runner.
	 */
	public static function applies(): bool {
		// Not gated on setup: manual jobs need a runner too. Uploads are only
		// queued automatically once setup is confirmed (UploadHook). Not while
		// an update is pending: its summary reads the queue tables, and the
		// update's notice says why.
		return is_admin() && ! is_network_admin() && current_user_can( Capabilities::OPTIMIZE ) && ! Migrations::paused();
	}

	/**
	 * Enqueues the runner bundle with its configuration.
	 */
	public static function enqueue(): void {
		if ( ! self::applies() ) {
			return;
		}
		$handle = Assets::enqueue( 'runner' );
		wp_enqueue_script( 'heartbeat' );
		wp_enqueue_script( 'wp-a11y' );
		wp_add_inline_script( $handle, 'window.openOptimizerRunner = ' . wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Runner configuration for the current user.
	 *
	 * @return array<string, mixed>
	 */
	public static function config(): array {
		$user = get_current_user_id();
		// With the protocol: a tab left open from before an update can't work
		// on the queue any more, and mustn't keep it from the tabs that can.
		$name = 'open-optimizer-' . get_current_blog_id() . '-' . $user . '-p' . Plugin::REST_PROTOCOL;
		return Assets::worker_config() + array(
			'lockName'  => $name . '-runner',
			'channel'   => $name,
			'restRoot'  => esc_url_raw( rest_url() ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'canManage' => current_user_can( Capabilities::MANAGE ),
			'queueUrl'  => QueuePage::url(),
			'initial'   => self::summary( $user ),
		);
	}

	/**
	 * The user's queue at a glance: the jobs their runner works on (their
	 * own, plus unowned ones for managers) and their bulk run. `claimable`
	 * counts files; `progress` counts images.
	 *
	 * @param int $user_id User ID.
	 * @return array{claimable: int, active: int, paused: int, bulkWaiting: int, progress: array<string, mixed>}
	 */
	public static function summary( int $user_id ): array {
		$manager = user_can( $user_id, Capabilities::MANAGE );
		$counts  = JobRepository::active_counts( $user_id, $manager );
		$run     = BulkRepository::active_run();
		$run     = $run && $run['owner_id'] === $user_id ? $run : null;
		return array(
			'claimable'   => JobRepository::claimable_count( $user_id, $manager ),
			'active'      => array_sum( $counts ) + ( $run ? 1 : 0 ),
			// A paused bulk run counts, so the widget offers Resume.
			'paused'      => ( $counts['paused'] ?? 0 ) + ( $run && 'paused' === $run['status'] ? 1 : 0 ),
			// Bulk images not yet jobs: the runner advances the run.
			'bulkWaiting' => BulkService::waiting_for( $user_id ),
			'progress'    => Progress::for_user( $user_id ),
		);
	}

	/**
	 * Adds the widget's mount point to the admin bar.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( WP_Admin_Bar $bar ): void {
		if ( ! self::applies() ) {
			return;
		}
		$bar->add_node(
			array(
				'id'     => self::NODE,
				'parent' => 'top-secondary',
				'title'  => '<span class="open-optimizer-widget-mount"></span>',
				'meta'   => array( 'class' => 'open-optimizer-widget is-hidden' ),
			)
		);
	}

	/**
	 * Prints the mount point of the progress notice on the Media pages. It
	 * stays hidden until the runner bundle has something to show; core moves
	 * it under the heading with the other notices.
	 */
	public static function progress_notice(): void {
		$screen = get_current_screen();
		if ( ! self::applies() || ! $screen || ! in_array( $screen->id, self::PROGRESS_SCREENS, true ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info open-optimizer-progress" role="region" aria-label="%s" hidden></div>',
			esc_attr__( 'Image optimization progress', 'open-image-optimizer' )
		);
	}

	/**
	 * Heartbeat: the queue summary, when the runner asks for it.
	 *
	 * @param array<string, mixed> $response Heartbeat response.
	 * @param array<string, mixed> $data     Data the page sent.
	 * @return array<string, mixed>
	 */
	public static function heartbeat( array $response, array $data ): array {
		// A page opened before an update still beats: it gets nothing until the update is done.
		if ( ! empty( $data['open_optimizer'] ) && current_user_can( Capabilities::OPTIMIZE ) && ! Migrations::paused() ) {
			$response['open_optimizer'] = self::summary( get_current_user_id() );
		}
		return $response;
	}
}
