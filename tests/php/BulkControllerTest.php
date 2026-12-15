<?php
/**
 * Bulk REST endpoints, queue pagination, queue-wide pause and resume, and
 * cancelling all of a user's jobs.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Capabilities;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\Lock;
use OpenOptimizer\Settings\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Rest\BulkController
 * @covers \OpenOptimizer\Rest\QueueController
 */
class BulkControllerTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * Users by role.
	 *
	 * @var array<string, int>
	 */
	private array $users = array();

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		foreach ( array( 'administrator', 'author' ) as $role ) {
			$this->users[ $role ] = self::factory()->user->create( array( 'role' => $role ) );
		}
		$this->users['admin2'] = self::factory()->user->create( array( 'role' => 'administrator' ) );
		// Confirmed, without optimizing the test uploads on their own.
		Settings::update(
			array(
				'setup_complete' => true,
				'automatic'      => false,
			)
		);
	}

	/**
	 * Dispatches a request as a user.
	 *
	 * @param string               $user   Key in $this->users.
	 * @param string               $method HTTP method.
	 * @param string               $route  Route under the namespace.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function as( string $user, string $method, string $route, array $params = array() ): WP_REST_Response {
		wp_set_current_user( $this->users[ $user ] );
		$request = new WP_REST_Request( $method, '/open-optimizer/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_only_managers_run_bulk(): void {
		$this->upload( 'photo.jpg' );
		$this->assertSame( 403, $this->as( 'author', 'GET', '/bulk' )->get_status() );
		$this->assertSame( 403, $this->as( 'author', 'POST', '/bulk' )->get_status() );
		$this->assertSame( 403, $this->as( 'author', 'POST', '/bulk/advance' )->get_status() );

		$get = $this->as( 'administrator', 'GET', '/bulk' )->get_data();
		$this->assertNull( $get['active'] );
		$this->assertSame( 1, $get['supported'] );
	}

	public function test_managers_who_cannot_optimize_cannot_run_bulk(): void {
		// No browser of theirs runs the queue, so nothing would process a run.
		$map = static function ( $map ) {
			$map[ Capabilities::OPTIMIZE ] = 'do_not_allow';
			return $map;
		};
		add_filter( 'open_optimizer_capability_map', $map );
		try {
			$this->assertSame( 403, $this->as( 'administrator', 'GET', '/bulk' )->get_status() );
			$this->assertSame( 403, $this->as( 'administrator', 'POST', '/bulk' )->get_status() );
			$this->assertSame( 403, $this->as( 'administrator', 'POST', '/bulk/advance' )->get_status() );
		} finally {
			remove_filter( 'open_optimizer_capability_map', $map );
		}
	}

	public function test_a_run_waits_for_the_settings_to_be_confirmed(): void {
		$id = $this->upload( 'photo.jpg' );
		Settings::update( array( 'setup_complete' => false ) );
		$refused = $this->as( 'administrator', 'POST', '/bulk', array( 'scope' => 'all' ) );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'open_optimizer_setup_incomplete', $refused->get_data()['code'] );
		$this->assertNull( BulkRepository::active_run() );

		Settings::update( array( 'setup_complete' => true ) );
		$started = $this->as(
			'administrator',
			'POST',
			'/bulk',
			array(
				'scope' => 'selected',
				'ids'   => array( $id ),
			)
		);
		$this->assertSame( 201, $started->get_status() );
	}

	public function test_start_advance_and_run_actions(): void {
		$ids     = array( $this->upload( 'photo.jpg' ), $this->upload( 'photo.webp' ) );
		$started = $this->as(
			'administrator',
			'POST',
			'/bulk',
			array(
				'scope'    => 'selected',
				'ids'      => $ids,
				'pngLossy' => true,
			)
		);
		$this->assertSame( 201, $started->get_status() );
		$run = $started->get_data();
		$this->assertSame( 2, $run['total'] );
		$this->assertSame( 2, $run['images']['waiting'] );
		$this->assertTrue( $run['options']['pngLossy'] );
		$this->assertSame( array( 'pause' => true, 'resume' => false, 'cancel' => true, 'takeOver' => false ), $run['can'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$again = $this->as( 'admin2', 'POST', '/bulk', array( 'scope' => 'all' ) );
		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( $run['id'], $again->get_data()['data']['run_id'] );

		// The claim tells the owner's runner to advance; another manager's isn't told.
		$this->assertSame( 2, $this->as( 'administrator', 'POST', '/queue/claim' )->get_data()['bulkWaiting'] );
		$this->assertSame( 0, $this->as( 'admin2', 'POST', '/queue/claim' )->get_data()['bulkWaiting'] );
		$this->assertSame( 2, $this->as( 'administrator', 'POST', '/bulk/advance' )->get_data()['prepared'] );
		$this->assertSame( 2, $this->as( 'administrator', 'GET', '/bulk' )->get_data()['active']['images']['queued'] );

		$this->assertSame( 'paused', $this->as( 'administrator', 'POST', "/bulk/{$run['id']}/pause" )->get_data()['status'] );
		$this->assertSame( 200, $this->as( 'administrator', 'POST', "/bulk/{$run['id']}/pause" )->get_status(), 'Repeating an action is allowed.' );
		$this->assertSame( 'running', $this->as( 'administrator', 'POST', "/bulk/{$run['id']}/resume" )->get_data()['status'] );
		$taken = $this->as( 'admin2', 'POST', "/bulk/{$run['id']}/takeover" )->get_data();
		$this->assertTrue( $taken['mine'] );
		$this->assertSame( get_userdata( $this->users['administrator'] )->display_name, $taken['takenOverFrom'] );
		$cancelled = $this->as( 'admin2', 'POST', "/bulk/{$run['id']}/cancel" )->get_data();
		$this->assertSame( 'cancelled', $cancelled['status'] );
		$this->assertSame( $run['id'], $this->as( 'admin2', 'GET', '/bulk' )->get_data()['last']['id'] );
		$this->assertSame( 404, $this->as( 'admin2', 'POST', '/bulk/999999/pause' )->get_status() );
	}

	public function test_a_run_reports_what_its_files_and_versions_saved(): void {
		$id  = $this->upload( 'photo.jpg' );
		$run = $this->as(
			'administrator',
			'POST',
			'/bulk',
			array(
				'scope' => 'selected',
				'ids'   => array( $id ),
			)
		)->get_data();
		$this->assertSame( 0, $run['sourceBytes'] );
		$this->assertSame( 0, $run['versionsSaved'] );
		$this->as( 'administrator', 'POST', '/bulk/advance' );
		$item = BulkRepository::item_for_job( (int) JobRepository::active_job_for( $id )['id'] );
		$this->assertIsArray( $item );
		$this->assertTrue( BulkRepository::finish_item( $item, 'done', 2, 0, 0, 300, 2, 1000, 150 ) );

		$active = $this->as( 'administrator', 'GET', '/bulk' )->get_data()['active'];
		$this->assertSame(
			array(
				'bytesSaved'    => 300,
				'sourceBytes'   => 1000,
				'versionsMade'  => 2,
				'versionsSaved' => 150,
			),
			array_intersect_key( $active, array_flip( array( 'bytesSaved', 'sourceBytes', 'versionsMade', 'versionsSaved' ) ) )
		);
	}

	public function test_the_queue_folds_bulk_jobs_into_their_run_and_pages(): void {
		$bulk = $this->upload( 'photo.jpg' );
		wp_set_current_user( $this->users['administrator'] );
		$manual = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$manual[] = (int) JobService::start( $this->upload( 'photo.webp' ), $this->users['administrator'] )['id'];
		}
		$this->as(
			'administrator',
			'POST',
			'/bulk',
			array(
				'scope' => 'selected',
				'ids'   => array( $bulk ),
			)
		);
		$this->as( 'administrator', 'POST', '/bulk/advance' );

		$page = $this->as(
			'administrator',
			'GET',
			'/queue',
			array(
				'scope'    => 'all',
				'per_page' => 2,
			)
		)->get_data();
		$this->assertSame( 3, $page['total'], 'The bulk job is folded into its run.' );
		$this->assertSame( 2, $page['pages'] );
		$this->assertSame( array( $manual[2], $manual[1] ), array_column( $page['active'], 'id' ) );
		$this->assertCount( 1, $page['runs'] );
		$this->assertSame( 1, $page['runs'][0]['images']['queued'] );

		$second = $this->as(
			'administrator',
			'GET',
			'/queue',
			array(
				'scope'    => 'all',
				'per_page' => 2,
				'page'     => 2,
			)
		)->get_data();
		$this->assertSame( array( $manual[0] ), array_column( $second['active'], 'id' ) );

		$watched = $this->as( 'administrator', 'GET', '/queue', array( 'bulk' => true ) )->get_data();
		$this->assertSame( 4, $watched['total'], 'The media panels see bulk jobs too.' );
	}

	public function test_queue_pause_and_resume_cover_everything_the_runner_works_on(): void {
		wp_set_current_user( $this->users['administrator'] );
		$own     = (int) JobService::start( $this->upload( 'photo.jpg' ), $this->users['administrator'] )['id'];
		$nobody  = (int) JobService::start( $this->upload( 'photo.jpg' ), 0 )['id'];
		$theirs  = (int) JobService::start( $this->upload( 'photo.jpg' ), $this->users['admin2'] )['id'];
		$started = $this->as(
			'administrator',
			'POST',
			'/bulk',
			array(
				'scope' => 'selected',
				'ids'   => array( $this->upload( 'photo.webp' ) ),
			)
		)->get_data();

		$paused = $this->as( 'administrator', 'POST', '/queue/pause' )->get_data();
		$this->assertSame( 3, $paused['changed'], 'Own job, unowned job and the run.' );
		$this->assertSame( 'paused', JobRepository::job( $own )['status'] );
		$this->assertSame( 'paused', JobRepository::job( $nobody )['status'] );
		$this->assertSame( 'queued', JobRepository::job( $theirs )['status'] );
		$this->assertSame( 'paused', BulkRepository::run( $started['id'] )['status'] );
		$this->assertSame( 0, $paused['claimable'] );
		$this->assertSame( 3, $paused['paused'], 'The new summary counts the paused run, so the widget offers Resume.' );

		$this->assertSame( 3, $this->as( 'administrator', 'POST', '/queue/resume' )->get_data()['changed'] );
		$this->assertSame( 'queued', JobRepository::job( $own )['status'] );
		$this->assertSame( 'running', BulkRepository::run( $started['id'] )['status'] );

		// An author pauses only their own.
		$this->assertSame( 0, $this->as( 'author', 'POST', '/queue/pause' )->get_data()['changed'] );
	}

	public function test_queue_pause_and_resume_report_what_was_busy_and_can_be_repeated(): void {
		wp_set_current_user( $this->users['administrator'] );
		$own   = (int) JobService::start( $this->upload( 'photo.jpg' ), $this->users['administrator'] )['id'];
		$image = $this->upload( 'photo.webp' );
		$run   = $this->as(
			'administrator',
			'POST',
			'/bulk',
			array(
				'scope' => 'selected',
				'ids'   => array( $image ),
			)
		)->get_data();
		BulkService::advance( $this->users['administrator'] );
		$run_job = (int) JobRepository::active_job_for( $image )['id'];
		$name    = Lock::name( $image );
		$busy    = static fn( $query ) => false !== strpos( $query, 'GET_LOCK' ) && false !== strpos( $query, "'{$name}'" ) ? 'SELECT 0' : $query;

		add_filter( 'query', $busy );
		$paused = $this->as( 'administrator', 'POST', '/queue/pause' );
		remove_filter( 'query', $busy );
		$this->assertSame( 503, $paused->get_status() );
		$this->assertSame( 'open_optimizer_queue_incomplete', $paused->get_data()['code'] );
		$this->assertSame( 'paused', JobRepository::job( $own )['status'], 'The rest is paused.' );
		$this->assertSame( 'paused', BulkRepository::run( $run['id'] )['status'] );
		$this->assertSame( 'queued', JobRepository::job( $run_job )['status'] );

		// Pausing the paused run again catches the job it missed.
		$this->assertSame( 200, $this->as( 'administrator', 'POST', '/queue/pause' )->get_status() );
		$this->assertSame( 'paused', JobRepository::job( $run_job )['status'] );

		add_filter( 'query', $busy );
		$resumed = $this->as( 'administrator', 'POST', '/queue/resume' );
		remove_filter( 'query', $busy );
		$this->assertSame( 503, $resumed->get_status() );
		$this->assertSame( 'queued', JobRepository::job( $own )['status'] );
		$this->assertSame( 'running', BulkRepository::run( $run['id'] )['status'] );
		$this->assertSame( 'paused', JobRepository::job( $run_job )['status'] );

		$this->assertSame( 200, $this->as( 'administrator', 'POST', '/queue/resume' )->get_status() );
		$this->assertSame( 'queued', JobRepository::job( $run_job )['status'] );
	}

	public function test_cancel_all_my_jobs_leaves_unowned_and_other_users_jobs(): void {
		wp_set_current_user( $this->users['administrator'] );
		$own     = (int) JobService::start( $this->upload( 'photo.jpg' ), $this->users['administrator'] )['id'];
		$held    = (int) JobService::start( $this->upload( 'photo.jpg' ), $this->users['administrator'], false, 'manual', 'held' )['id'];
		$paused  = (int) JobService::start( $this->upload( 'graphic-alpha.png' ), $this->users['administrator'] )['id'];
		$nobody  = (int) JobService::start( $this->upload( 'photo.jpg' ), 0 )['id'];
		$theirs  = (int) JobService::start( $this->upload( 'photo.jpg' ), $this->users['admin2'] )['id'];
		$started = $this->as(
			'administrator',
			'POST',
			'/bulk',
			array(
				'scope' => 'selected',
				'ids'   => array( $this->upload( 'photo.webp' ) ),
			)
		)->get_data();
		JobService::pause( $paused );

		$mine = $this->as( 'administrator', 'GET', '/queue', array( 'scope' => 'all' ) )->get_data()['mine'];
		$this->assertSame(
			array(
				'jobs' => 3,
				'run'  => true,
			),
			$mine,
			'Own jobs outside the run, and the run.'
		);
		$this->assertFalse( $this->as( 'admin2', 'GET', '/queue' )->get_data()['mine']['run'], 'Not their run.' );

		$cancelled = $this->as( 'administrator', 'POST', '/queue/cancel' )->get_data();
		$this->assertSame( 4, $cancelled['changed'], 'Three jobs and the run.' );
		foreach ( array( $own, $held, $paused ) as $job_id ) {
			$this->assertSame( 'cancelled', JobRepository::job( $job_id )['status'] );
		}
		$this->assertSame( 'cancelled', BulkRepository::run( $started['id'] )['status'] );
		$this->assertSame( 'queued', JobRepository::job( $nobody )['status'], 'Unowned jobs are left to any administrator.' );
		$this->assertSame( 'queued', JobRepository::job( $theirs )['status'] );
		$this->assertSame(
			array(
				'jobs' => 0,
				'run'  => false,
			),
			$cancelled['mine']
		);

		// An author without jobs changes nothing.
		$this->assertSame( 0, $this->as( 'author', 'POST', '/queue/cancel' )->get_data()['changed'] );
	}

	public function test_cancel_all_my_jobs_reports_what_was_busy_and_can_be_repeated(): void {
		wp_set_current_user( $this->users['administrator'] );
		$own     = (int) JobService::start( $this->upload( 'photo.jpg' ), $this->users['administrator'] )['id'];
		$image   = $this->upload( 'photo.webp' );
		$started = $this->as(
			'administrator',
			'POST',
			'/bulk',
			array(
				'scope' => 'selected',
				'ids'   => array( $image ),
			)
		)->get_data();
		BulkService::advance( $this->users['administrator'] );
		$run_job = (int) JobRepository::active_job_for( $image )['id'];

		// Another request holds the lock of the run's image, on the run's
		// attempt and on the retry of its job.
		$name     = Lock::name( $image );
		$busy     = static fn( $query ) => false !== strpos( $query, 'GET_LOCK' ) && false !== strpos( $query, "'{$name}'" ) ? 'SELECT 0' : $query;
		add_filter( 'query', $busy );
		$response = $this->as( 'administrator', 'POST', '/queue/cancel' );
		remove_filter( 'query', $busy );
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'open_optimizer_cancel_incomplete', $response->get_data()['code'] );
		$this->assertSame( 'cancelled', JobRepository::job( $own )['status'], 'The rest is cancelled.' );
		$this->assertSame( 'cancelled', BulkRepository::run( $started['id'] )['status'] );
		$this->assertSame( 'queued', JobRepository::job( $run_job )['status'] );

		$this->assertSame( 200, $this->as( 'administrator', 'POST', '/queue/cancel' )->get_status() );
		$this->assertSame( 'cancelled', JobRepository::job( $run_job )['status'], 'Asking again finishes it.' );
	}

	public function test_cancel_all_my_jobs_reports_a_busy_bulk_run(): void {
		wp_set_current_user( $this->users['administrator'] );
		$started = $this->as(
			'administrator',
			'POST',
			'/bulk',
			array(
				'scope' => 'selected',
				'ids'   => array( $this->upload( 'photo.webp' ) ),
			)
		)->get_data();

		$busy     = static fn( $query ) => false !== strpos( $query, 'GET_LOCK' ) && false !== strpos( $query, "_run-{$started['id']}'" ) ? 'SELECT 0' : $query;
		add_filter( 'query', $busy );
		$response = $this->as( 'administrator', 'POST', '/queue/cancel' );
		remove_filter( 'query', $busy );
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'running', BulkRepository::run( $started['id'] )['status'] );
		$this->assertTrue( $this->as( 'administrator', 'GET', '/queue' )->get_data()['mine']['run'], 'The button stays for another try.' );

		$this->assertSame( 200, $this->as( 'administrator', 'POST', '/queue/cancel' )->get_status() );
		$this->assertSame( 'cancelled', BulkRepository::run( $started['id'] )['status'] );
	}
}
