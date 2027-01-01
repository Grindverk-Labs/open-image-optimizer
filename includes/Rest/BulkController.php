<?php
/**
 * Bulk REST endpoints.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use OpenOptimizer\Admin\BulkPage;
use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Capabilities;
use OpenOptimizer\Plugin;
use OpenOptimizer\Settings\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes for the Bulk page and the runner: start a run, advance it, and
 * pause, resume, cancel or take it over.
 */
final class BulkController {

	private const ID = '(?P<id>\d+)';

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$ns = Plugin::REST_NAMESPACE;
		register_rest_route(
			$ns,
			'/bulk',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_bulk' ),
					'permission_callback' => array( $this, 'can_run_bulk' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start' ),
					'permission_callback' => array( $this, 'can_run_bulk' ),
					'args'                => array(
						'scope'      => array(
							'type'    => 'string',
							'enum'    => array( 'all', 'selected' ),
							'default' => 'all',
						),
						'ids'        => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'integer' ),
							'maxItems' => 5000,
							'default'  => array(),
						),
						'regenerate' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'pngLossy'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/bulk/lossy-png',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_lossy_png' ),
				'permission_callback' => array( $this, 'can_run_bulk' ),
			)
		);
		register_rest_route(
			$ns,
			'/bulk/advance',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'advance' ),
				'permission_callback' => array( $this, 'can_run_bulk' ),
			)
		);
		foreach ( array( 'pause', 'resume', 'cancel', 'takeover' ) as $action ) {
			register_rest_route(
				$ns,
				'/bulk/' . self::ID . '/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'run_action' ),
					'permission_callback' => array( $this, 'can_run_bulk' ),
				)
			);
		}
	}

	/**
	 * Permission: bulk runs are for managers (the definition's administrators)
	 * whose browser runs the queue.
	 */
	public function can_run_bulk(): bool {
		return BulkPage::allowed();
	}

	/**
	 * GET /bulk: the active run, the last finished one, and the library size.
	 */
	public function get_bulk(): WP_REST_Response {
		$active = BulkRepository::active_run();
		$last   = BulkRepository::last_finished();
		return new WP_REST_Response(
			array(
				'active'    => $active ? self::run_summary( $active ) : null,
				'last'      => $last ? self::run_summary( $last ) : null,
				'supported' => BulkRepository::supported_count(),
			)
		);
	}

	/**
	 * GET /bulk/lossy-png: the images whose PNG files a run without lossy
	 * compression makes lossless again. Apart from GET /bulk, which is polled.
	 */
	public function get_lossy_png(): WP_REST_Response {
		return new WP_REST_Response( array( 'files' => (object) BulkRepository::lossy_png_files() ) );
	}

	/**
	 * POST /bulk: starts a run, once the settings are confirmed: a run
	 * optimizes the whole library with them.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function start( WP_REST_Request $request ) {
		if ( ! Settings::is_setup_complete() ) {
			return new WP_Error( 'open_optimizer_setup_incomplete', __( 'Confirm the plugin’s settings before a bulk run.', 'open-image-optimizer' ), array( 'status' => 409 ) );
		}
		$run = BulkService::start(
			get_current_user_id(),
			(string) $request['scope'],
			array_map( 'intval', (array) $request['ids'] ),
			array(
				'regenerate' => (bool) $request['regenerate'],
				'pngLossy'   => (bool) $request['pngLossy'],
			)
		);
		return is_wp_error( $run ) ? $run : new WP_REST_Response( self::run_summary( $run ), 201 );
	}

	/**
	 * POST /bulk/advance: the runner asks for the next images of its run.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function advance() {
		$result = BulkService::advance( get_current_user_id() );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * POST /bulk/{id}/(pause|resume|cancel|takeover).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function run_action( WP_REST_Request $request ) {
		$id      = (int) $request['id'];
		$action  = substr( (string) strrchr( $request->get_route(), '/' ), 1 );
		$methods = array(
			'pause'    => 'pause',
			'resume'   => 'resume',
			'cancel'   => 'cancel',
			'takeover' => 'take_over',
		);
		$error   = BulkService::{$methods[ $action ]}( $id );
		if ( $error ) {
			return $error;
		}
		$run = BulkRepository::run( $id );
		return new WP_REST_Response( $run ? self::run_summary( $run ) : null );
	}

	/**
	 * A run as the Bulk and Queue pages show it.
	 *
	 * @param array<string, mixed> $run Run row.
	 * @return array<string, mixed>
	 */
	public static function run_summary( array $run ): array {
		$counts = BulkRepository::counts( $run['id'] );
		$owner  = $run['owner_id'] ? get_userdata( $run['owner_id'] ) : false;
		$from   = $run['taken_over_from'] ? get_userdata( $run['taken_over_from'] ) : false;
		$mine   = get_current_user_id() === $run['owner_id'];
		$active = in_array( $run['status'], BulkRepository::RUN_ACTIVE, true );
		$manage = current_user_can( Capabilities::MANAGE );
		return array(
			'id'            => $run['id'],
			'status'        => $run['status'],
			'scope'         => $run['scope'],
			'options'       => $run['options'],
			'total'         => $run['total'],
			'ownerId'       => $run['owner_id'],
			'ownerName'     => $owner ? $owner->display_name : '',
			'takenOverFrom' => $from ? $from->display_name : '',
			'mine'          => $mine,
			'images'        => array(
				'waiting'   => $counts['waiting'] + $counts['preparing'],
				'queued'    => $counts['queued'],
				'done'      => $counts['done'],
				'skipped'   => $counts['skipped'],
				'failed'    => $counts['failed'],
				'cancelled' => $counts['cancelled'],
			),
			'files'         => array(
				'done'    => $run['files_done'],
				'skipped' => $run['files_skipped'],
				'failed'  => $run['files_failed'],
			),
			'bytesSaved'    => $run['bytes_saved'],
			// The size before of the files optimized: the base of the saving.
			'sourceBytes'   => $run['source_bytes'],
			'versionsMade'  => $run['versions_made'],
			'versionsSaved' => $run['versions_saved'],
			'createdAt'     => mysql_to_rfc3339( (string) $run['created_at'] ),
			'finishedAt'    => $run['finished_at'] ? mysql_to_rfc3339( (string) $run['finished_at'] ) : null,
			'can'           => array(
				'pause'    => 'running' === $run['status'] && $manage,
				'resume'   => 'paused' === $run['status'] && $manage,
				'cancel'   => $active && $manage,
				'takeOver' => $active && $manage && ! $mine,
			),
		);
	}
}
