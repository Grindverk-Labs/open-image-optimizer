<?php
/**
 * Queue REST endpoints.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use OpenOptimizer\Admin\Runner;
use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Capabilities;
use OpenOptimizer\Plugin;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\Progress;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes the runner and the queue screens use: claiming and leasing items,
 * listing jobs (bulk runs as one row each), and pausing, resuming,
 * releasing or taking over a job, or everything the runner works on.
 */
final class QueueController {

	private const ID = '(?P<id>\d+)';

	/** Jobs finished this long ago still show on the queue screens. */
	private const FINISHED_WINDOW = DAY_IN_SECONDS;

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$ns     = Plugin::REST_NAMESPACE;
		$leases = array(
			'leases' => array(
				'description' => 'Item ID => lease token, as an object or a JSON string (sendBeacon).',
				'required'    => true,
			),
		);
		register_rest_route(
			$ns,
			'/queue',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_queue' ),
				'permission_callback' => array( $this, 'can_list' ),
				'args'                => array(
					'scope'    => array(
						'type'    => 'string',
						'enum'    => array( 'mine', 'all' ),
						'default' => 'mine',
					),
					'finished' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'bulk'     => array(
						'description' => 'List the jobs of bulk runs one by one too (the media panels watch them).',
						'type'        => 'boolean',
						'default'     => false,
					),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 50,
					),
				),
			)
		);
		foreach ( array( 'pause', 'resume' ) as $action ) {
			register_rest_route(
				$ns,
				'/queue/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'queue_action' ),
					'permission_callback' => array( $this, 'can_run' ),
				)
			);
		}
		register_rest_route(
			$ns,
			'/queue/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel_mine' ),
				'permission_callback' => array( $this, 'can_run' ),
			)
		);
		register_rest_route(
			$ns,
			'/queue/claim',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'claim' ),
				'permission_callback' => array( $this, 'can_run' ),
				'args'                => array(
					'count' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 8,
						'default' => 1,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/queue/heartbeat',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'heartbeat' ),
				'permission_callback' => array( $this, 'can_run' ),
				'args'                => $leases,
			)
		);
		register_rest_route(
			$ns,
			'/queue/release',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'release' ),
				'permission_callback' => array( $this, 'can_run' ),
				'args'                => $leases,
			)
		);
		foreach ( array( 'pause', 'resume', 'release' ) as $action ) {
			register_rest_route(
				$ns,
				'/jobs/' . self::ID . '/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'job_action' ),
					'permission_callback' => array( $this, 'can_change_job' ),
				)
			);
		}
		register_rest_route(
			$ns,
			'/jobs/' . self::ID . '/quality',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'set_quality' ),
				'permission_callback' => array( $this, 'can_set_quality' ),
				'args'                => array(
					'quality' => array(
						'type'                 => 'object',
						'required'             => true,
						'properties'           => array(
							'jpeg'      => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 100,
							),
							'webp'      => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 100,
							),
							'png_lossy' => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 100,
							),
						),
						'additionalProperties' => false,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/jobs/' . self::ID . '/takeover',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'job_action' ),
				'permission_callback' => array( $this, 'can_take_over' ),
			)
		);
		register_rest_route(
			$ns,
			'/items/' . self::ID . '/claim',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'claim_item' ),
				'permission_callback' => array( $this, 'can_claim_item' ),
			)
		);
	}

	/**
	 * Permission: run a queue (optimize anything at all).
	 */
	public function can_run(): bool {
		return current_user_can( Capabilities::OPTIMIZE );
	}

	/**
	 * Permission: list jobs; everyone's only for managers.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function can_list( WP_REST_Request $request ): bool {
		return 'all' === $request['scope'] ? current_user_can( Capabilities::MANAGE ) : $this->can_run();
	}

	/**
	 * Permission: pause, resume or release a job (its owner with OPTIMIZE, or a manager).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function can_change_job( WP_REST_Request $request ): bool {
		$job = JobRepository::job( (int) $request['id'] );
		return $job && ( $this->can_run() || current_user_can( Capabilities::MANAGE ) ) && JobService::may_run( $job );
	}

	/**
	 * Permission: change quality on a held preview (requires OPTIMIZE, and ownership is enforced by JobService::set_quality).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function can_set_quality( WP_REST_Request $request ): bool {
		$job = JobRepository::job( (int) $request['id'] );
		return $job && $this->can_run() && JobService::may_run( $job );
	}

	/**
	 * Permission: take over a job.
	 */
	public function can_take_over(): bool {
		return current_user_can( Capabilities::MANAGE );
	}

	/**
	 * Permission: lease one item of a job the user may run.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function can_claim_item( WP_REST_Request $request ): bool {
		$item = JobRepository::item( (int) $request['id'] );
		return $item && current_user_can( Capabilities::OPTIMIZE, $item['attachment_id'] );
	}

	/**
	 * GET /queue: jobs for the widget and the Queue page.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_queue( WP_REST_Request $request ): WP_REST_Response {
		JobService::expire_held();
		$owner    = 'all' === $request['scope'] ? null : get_current_user_id();
		$bulk     = (bool) $request['bulk'];
		$per_page = (int) $request['per_page'];
		$total    = JobRepository::count_jobs( $owner, JobRepository::JOB_ACTIVE, $bulk );
		$jobs     = JobRepository::list_jobs( $owner, JobRepository::JOB_ACTIVE, '', $per_page, ( (int) $request['page'] - 1 ) * $per_page, $bulk );
		$data     = array(
			'active'    => array_map( array( self::class, 'job_summary' ), $jobs ),
			'total'     => $total,
			'pages'     => max( 1, (int) ceil( $total / $per_page ) ),
			'claimable' => JobRepository::claimable_count( get_current_user_id(), current_user_can( Capabilities::MANAGE ) ),
			'runs'      => self::runs( $owner, (bool) $request['finished'] ),
			'mine'      => self::mine( get_current_user_id() ),
		);
		if ( $request['finished'] ) {
			$data['finished'] = array_map(
				array( self::class, 'job_summary' ),
				JobRepository::list_jobs( $owner, array( 'done', 'cancelled' ), JobRepository::now( -self::FINISHED_WINDOW ), 50, 0, false )
			);
		}
		return new WP_REST_Response( $data );
	}

	/**
	 * Bulk runs to show on the Queue page: the active one, and with
	 * `$finished` the last one if it finished within the window.
	 *
	 * @param int|null $owner    Only this owner's runs, or null for all.
	 * @param bool     $finished Include the last finished run.
	 * @return array<int, array<string, mixed>>
	 */
	private static function runs( ?int $owner, bool $finished ): array {
		$runs   = array();
		$active = BulkRepository::active_run();
		if ( $active ) {
			$runs[] = $active;
		}
		$last = $finished ? BulkRepository::last_finished() : null;
		if ( $last && $last['finished_at'] >= JobRepository::now( -self::FINISHED_WINDOW ) ) {
			$runs[] = $last;
		}
		$runs = array_filter( $runs, static fn( array $run ): bool => null === $owner || $owner === $run['owner_id'] );
		return array_values( array_map( array( BulkController::class, 'run_summary' ), $runs ) );
	}

	/**
	 * POST /queue/(pause|resume): every job the user's runner works on, and
	 * their bulk run.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Error when something was busy and was
	 *                                   left; the rest changed, and asking
	 *                                   again finishes the job.
	 */
	public function queue_action( WP_REST_Request $request ) {
		$pause   = '/pause' === substr( $request->get_route(), -6 );
		$user_id = get_current_user_id();
		$manager = current_user_can( Capabilities::MANAGE );
		$changed = 0;
		$busy    = false;
		$run     = BulkRepository::active_run();
		// Pausing a paused run again pauses the jobs an earlier attempt missed.
		if ( $run && $run['owner_id'] === $user_id && ( $pause || 'paused' === $run['status'] ) ) {
			$error    = $pause ? BulkService::pause( $run['id'] ) : BulkService::resume( $run['id'] );
			$changed += null === $error && ( $pause ? 'running' : 'paused' ) === $run['status'] ? 1 : 0;
			// Jobs of the run it missed are retried below.
			$busy = self::is_locked( $error );
		}
		$statuses = $pause ? JobRepository::JOB_CLAIMABLE : array( 'paused' );
		foreach ( JobRepository::runnable_job_ids( $user_id, $manager, $statuses ) as $job_id ) {
			$error    = $pause ? JobService::pause( $job_id ) : JobService::resume( $job_id );
			$changed += null === $error ? 1 : 0;
			$busy     = $busy || self::is_locked( $error );
		}
		if ( $busy ) {
			return new WP_Error(
				'open_optimizer_queue_incomplete',
				$pause ? __( 'Some jobs were busy and were not paused. Try again.', 'open-image-optimizer' ) : __( 'Some jobs were busy and were not resumed. Try again.', 'open-image-optimizer' ),
				array( 'status' => 503 )
			);
		}
		return new WP_REST_Response( array( 'changed' => $changed ) + Runner::summary( $user_id ) );
	}

	/**
	 * The user's own unfinished work, which "Cancel all my jobs" cancels:
	 * jobs outside bulk runs, and whether they have the active bulk run.
	 *
	 * @param int $user_id User ID.
	 * @return array{jobs: int, run: bool}
	 */
	private static function mine( int $user_id ): array {
		$run = BulkRepository::active_run();
		return array(
			'jobs' => JobRepository::count_jobs( $user_id, JobRepository::JOB_ACTIVE, false ),
			'run'  => $run && $run['owner_id'] === $user_id,
		);
	}

	/**
	 * POST /queue/cancel: the user's own unfinished jobs and their bulk run.
	 * Unowned jobs and other users' jobs are left alone; finished files stay
	 * optimized.
	 *
	 * @return WP_REST_Response|WP_Error Error when something was busy and was
	 *                                   left; the rest is cancelled, and
	 *                                   asking again finishes the job.
	 */
	public function cancel_mine() {
		$user_id = get_current_user_id();
		$changed = 0;
		$busy    = false;
		$run     = BulkRepository::active_run();
		if ( $run && $run['owner_id'] === $user_id ) {
			$error    = BulkService::cancel( $run['id'] );
			$changed += null === $error ? 1 : 0;
			// Jobs of the run it missed are retried below.
			$busy = self::is_locked( $error );
		}
		// The run's jobs were cancelled with it; the rest one by one.
		foreach ( JobRepository::runnable_job_ids( $user_id, false, JobRepository::JOB_ACTIVE ) as $job_id ) {
			$error    = JobService::cancel( $job_id );
			$changed += null === $error ? 1 : 0;
			$busy     = $busy || self::is_locked( $error );
		}
		if ( $busy ) {
			return new WP_Error( 'open_optimizer_cancel_incomplete', __( 'Some of your jobs were busy and were not cancelled. Try again.', 'open-image-optimizer' ), array( 'status' => 503 ) );
		}
		return new WP_REST_Response( array( 'changed' => $changed ) + Runner::summary( $user_id ) + array( 'mine' => self::mine( $user_id ) ) );
	}

	/**
	 * Whether a change was left undone because another request held a lock
	 * (other errors mean it no longer applied, e.g. the job had finished).
	 *
	 * @param WP_Error|null $error A change's result.
	 */
	private static function is_locked( ?WP_Error $error ): bool {
		return null !== $error && 'open_optimizer_locked' === $error->get_error_code();
	}

	/**
	 * POST /queue/claim.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function claim( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		return new WP_REST_Response(
			JobService::claim( (int) $request['count'] ) + array(
				'bulkWaiting' => BulkService::waiting_for( $user_id ),
				'progress'    => Progress::for_user( $user_id ),
			)
		);
	}

	/**
	 * POST /queue/heartbeat: renews leases and reports the ones lost.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function heartbeat( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$manager = current_user_can( Capabilities::MANAGE );
		return new WP_REST_Response(
			array(
				'lost'      => JobRepository::renew( self::leases( $request ), JobService::lease_seconds(), $user_id, $manager ),
				'claimable' => JobRepository::claimable_count( $user_id, $manager ),
			)
		);
	}

	/**
	 * POST /queue/release: gives leased items back, e.g. when a page closes.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function release( WP_REST_Request $request ): WP_REST_Response {
		JobRepository::release( self::leases( $request ), get_current_user_id(), current_user_can( Capabilities::MANAGE ) );
		return new WP_REST_Response( null, 204 );
	}

	/**
	 * POST /jobs/{id}/(pause|resume|release|takeover).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function job_action( WP_REST_Request $request ) {
		$id      = (int) $request['id'];
		$action  = substr( (string) strrchr( $request->get_route(), '/' ), 1 );
		$methods = array(
			'pause'    => 'pause',
			'resume'   => 'resume',
			'release'  => 'release_held',
			'takeover' => 'take_over',
		);
		$error   = JobService::{$methods[ $action ]}( $id );
		if ( $error ) {
			return $error;
		}
		$job = JobRepository::job_with_counts( $id );
		return new WP_REST_Response( $job ? self::job_summary( $job ) : null );
	}

	/**
	 * POST /jobs/{id}/quality: the qualities a held preview's run uses.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_quality( WP_REST_Request $request ) {
		$options = JobService::set_quality( (int) $request['id'], (array) $request['quality'] );
		return is_wp_error( $options ) ? $options : new WP_REST_Response( array( 'options' => $options ) );
	}

	/**
	 * POST /items/{id}/claim: leases one item (a held job's preview).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function claim_item( WP_REST_Request $request ) {
		$item = JobRepository::item( (int) $request['id'] );
		if ( ! $item ) {
			return new WP_Error( 'open_optimizer_not_active', __( 'This item is no longer being processed.', 'open-image-optimizer' ), array( 'status' => 404 ) );
		}
		$lease = JobService::claim_item( $item );
		return is_wp_error( $lease ) ? $lease : new WP_REST_Response( $lease );
	}

	/**
	 * A job as the queue screens show it.
	 *
	 * @param array<string, mixed> $job Row from JobRepository::list_jobs().
	 * @return array<string, mixed>
	 */
	public static function job_summary( array $job ): array {
		$counts  = $job['counts'];
		$total   = array_sum( array_intersect_key( $counts, array_flip( array_merge( array( 'queued' ), JobRepository::ITEM_FINAL ) ) ) );
		$owner   = $job['owner_id'] ? get_userdata( $job['owner_id'] ) : false;
		$from    = $job['taken_over_from'] ? get_userdata( $job['taken_over_from'] ) : false;
		$manager = current_user_can( Capabilities::MANAGE );
		$user_id = get_current_user_id();
		$mine    = $user_id > 0 && $user_id === $job['owner_id'];
		$active  = in_array( $job['status'], JobRepository::JOB_ACTIVE, true );
		$post    = $job['attachment_id'] ? get_post( $job['attachment_id'] ) : null;
		return array(
			'id'            => $job['id'],
			'type'          => $job['type'],
			'status'        => $job['status'],
			'priority'      => $job['priority'],
			'attachmentId'  => $job['attachment_id'],
			'title'         => $post ? get_the_title( $post ) : '',
			'editLink'      => $post ? (string) get_edit_post_link( $post->ID, 'raw' ) : '',
			'thumb'         => $post ? (string) wp_get_attachment_image_url( $post->ID, 'thumbnail' ) : '',
			'ownerId'       => $job['owner_id'],
			'ownerName'     => $owner ? $owner->display_name : '',
			'takenOverFrom' => $from ? $from->display_name : '',
			'mine'          => $mine,
			'counts'        => array(
				'total'     => $total,
				'queued'    => (int) ( $counts['queued'] ?? 0 ),
				'leased'    => (int) ( $counts['leased'] ?? 0 ),
				'done'      => (int) ( $counts['done'] ?? 0 ),
				'skipped'   => (int) ( $counts['skipped'] ?? 0 ),
				'failed'    => (int) ( $counts['failed'] ?? 0 ),
				'cancelled' => (int) ( $counts['cancelled'] ?? 0 ),
			),
			'createdAt'     => mysql_to_rfc3339( (string) $job['created_at'] ),
			'updatedAt'     => mysql_to_rfc3339( (string) $job['updated_at'] ),
			'can'           => array(
				'pause'    => $active && in_array( $job['status'], JobRepository::JOB_CLAIMABLE, true ) && ( $mine || $manager ),
				'resume'   => 'paused' === $job['status'] && ( $mine || $manager ),
				// A held preview nobody is looking at (its lease lapsed): queue the rest.
				'release'  => 'held' === $job['status'] && 0 === (int) ( $counts['leased'] ?? 0 ) && ( $mine || $manager ),
				'cancel'   => $active && ( $mine || $manager ),
				'takeOver' => $active && $manager && ! $mine,
			),
		);
	}

	/**
	 * Item ID => token from the `leases` parameter.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<int, string>
	 */
	private static function leases( WP_REST_Request $request ): array {
		$leases = $request['leases'];
		if ( is_string( $leases ) ) {
			$leases = json_decode( $leases, true );
		}
		$clean = array();
		foreach ( is_array( $leases ) ? $leases : array() as $id => $token ) {
			if ( is_scalar( $token ) && (int) $id > 0 ) {
				$clean[ (int) $id ] = (string) $token;
			}
		}
		return array_slice( $clean, 0, 64, true );
	}
}
