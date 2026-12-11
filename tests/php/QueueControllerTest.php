<?php
/**
 * Queue REST endpoint tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Rest\QueueController
 */
class QueueControllerTest extends WP_UnitTestCase {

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
		foreach ( array( 'administrator', 'editor', 'author', 'subscriber' ) as $role ) {
			$this->users[ $role ] = self::factory()->user->create( array( 'role' => $role ) );
		}
		$this->users['author2'] = self::factory()->user->create( array( 'role' => 'author' ) );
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

	/**
	 * A job owned by a user, on an image they uploaded.
	 *
	 * @param string $user   Key in $this->users.
	 * @param string $status Initial status.
	 */
	private function job_for( string $user, string $status = 'queued' ): int {
		wp_set_current_user( $this->users[ $user ] );
		$id = $this->upload( 'photo.jpg' );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_author' => $this->users[ $user ],
			)
		);
		$job = JobService::start( $id, $this->users[ $user ], false, 'manual', $status );
		$this->assertIsArray( $job );
		return (int) $job['id'];
	}

	public function test_claim_heartbeat_and_release(): void {
		$job = $this->job_for( 'author' );
		$this->assertSame( 403, $this->as( 'subscriber', 'POST', '/queue/claim' )->get_status() );
		$this->assertSame( array(), $this->as( 'author2', 'POST', '/queue/claim', array( 'count' => 8 ) )->get_data()['items'], 'Not someone else\'s job.' );

		$claim = $this->as( 'author', 'POST', '/queue/claim', array( 'count' => 2 ) )->get_data();
		$this->assertCount( 2, $claim['items'] );
		$this->assertSame( $job, $claim['items'][0]['jobId'] );
		$this->assertSame( 0, $claim['items'][0]['runId'], 'Not in a bulk run.' );
		$this->assertSame( 82, ( (array) $claim['jobs'] )[ $job ]['options']['quality']['jpeg'] );
		$this->assertGreaterThan( 0, $claim['maxUploadBytes'] );
		$leases = array_column( $claim['items'], 'leaseToken', 'id' );

		$beat = $this->as( 'author', 'POST', '/queue/heartbeat', array( 'leases' => $leases + array( 999999 => 'x' ) ) )->get_data();
		$this->assertSame( array( 999999 ), $beat['lost'] );
		$this->assertSame( count( JobRepository::items( $job ) ), $beat['claimable'] );

		// sendBeacon posts form data, so the leases arrive as a JSON string.
		$this->assertSame( 204, $this->as( 'author', 'POST', '/queue/release', array( 'leases' => wp_json_encode( $leases ) ) )->get_status() );
		$again = $this->as( 'author', 'POST', '/queue/claim', array( 'count' => 2 ) )->get_data();
		$this->assertSame( array_keys( $leases ), array_column( $again['items'], 'id' ) );
	}

	public function test_the_source_needs_the_current_lease(): void {
		$job  = $this->job_for( 'author' );
		$item = $this->as( 'author', 'POST', '/queue/claim' )->get_data()['items'][0];
		$this->assertSame( 400, $this->as( 'author', 'GET', "/items/{$item['id']}/source" )->get_status(), 'Token required.' );
		$this->assertSame( 409, $this->as( 'author', 'GET', "/items/{$item['id']}/source", array( 'leaseToken' => 'nope' ) )->get_status() );
		$this->assertSame( 200, $this->as( 'author', 'GET', "/items/{$item['id']}/source", array( 'leaseToken' => $item['leaseToken'] ) )->get_status() );
		$this->assertSame( 'running', JobRepository::job( $job )['status'] );
	}

	public function test_queue_listing_is_scoped(): void {
		$own   = $this->job_for( 'author' );
		$other = $this->job_for( 'author2' );

		$mine = $this->as( 'author', 'GET', '/queue' )->get_data();
		$this->assertSame( array( $own ), array_column( $mine['active'], 'id' ) );
		$this->assertTrue( $mine['active'][0]['mine'] );
		$this->assertSame( array( 'pause' => true, 'resume' => false, 'release' => false, 'cancel' => true, 'takeOver' => false ), $mine['active'][0]['can'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( get_the_title( JobRepository::job( $own )['attachment_id'] ), $mine['active'][0]['title'] );
		$this->assertSame( 0, $mine['active'][0]['counts']['done'] );

		$this->assertSame( 403, $this->as( 'author', 'GET', '/queue', array( 'scope' => 'all' ) )->get_status() );
		$all = $this->as( 'administrator', 'GET', '/queue', array( 'scope' => 'all' ) )->get_data();
		$this->assertEqualsCanonicalizing( array( $own, $other ), array_column( $all['active'], 'id' ) );
		$this->assertTrue( $all['active'][0]['can']['takeOver'] );

		JobService::cancel( $own );
		$this->assertSame( array(), $this->as( 'author', 'GET', '/queue' )->get_data()['active'] );
		$finished = $this->as( 'author', 'GET', '/queue', array( 'finished' => true ) )->get_data()['finished'];
		$this->assertSame( array( $own ), array_column( $finished, 'id' ) );
		$this->assertSame( 'cancelled', $finished[0]['status'] );
	}

	public function test_pause_resume_and_takeover_permissions(): void {
		$job = $this->job_for( 'author' );
		$this->assertSame( 403, $this->as( 'author2', 'POST', "/jobs/$job/pause" )->get_status() );
		$this->assertSame( 'paused', $this->as( 'author', 'POST', "/jobs/$job/pause" )->get_data()['status'] );
		$this->assertSame( 409, $this->as( 'author', 'POST', "/jobs/$job/pause" )->get_status(), 'Already paused.' );
		$this->assertSame( 'queued', $this->as( 'administrator', 'POST', "/jobs/$job/resume" )->get_data()['status'], 'Managers may resume any job.' );

		$this->assertSame( 403, $this->as( 'editor', 'POST', "/jobs/$job/takeover" )->get_status() );
		$taken = $this->as( 'administrator', 'POST', "/jobs/$job/takeover" )->get_data();
		$this->assertTrue( $taken['mine'] );
		$this->assertSame( get_userdata( $this->users['author'] )->display_name, $taken['takenOverFrom'] );
		$this->assertSame( array(), $this->as( 'author', 'POST', '/queue/claim', array( 'count' => 8 ) )->get_data()['items'] );
		$this->assertSame( 403, $this->as( 'author', 'POST', "/jobs/$job/pause" )->get_status(), 'No longer the author\'s.' );
	}

	public function test_a_held_job_is_previewed_then_released(): void {
		$job   = $this->job_for( 'author', 'held' );
		$items = JobRepository::items( $job );

		$this->assertSame( array(), $this->as( 'author', 'POST', '/queue/claim', array( 'count' => 8 ) )->get_data()['items'] );
		$this->assertSame( 403, $this->as( 'author2', 'POST', "/items/{$items[0]['id']}/claim" )->get_status() );
		$lease = $this->as( 'author', 'POST', "/items/{$items[0]['id']}/claim" )->get_data();
		$this->assertSame( $items[0]['id'], $lease['id'] );
		$this->assertSame( 409, $this->as( 'author', 'POST', "/items/{$items[0]['id']}/claim" )->get_status(), 'Already leased.' );

		$this->assertSame( 'queued', $this->as( 'author', 'POST', "/jobs/$job/release" )->get_data()['status'] );
		$this->assertCount( count( $items ) - 1, $this->as( 'author', 'POST', '/queue/claim', array( 'count' => 8 ) )->get_data()['items'] );
	}

	public function test_a_held_preview_sets_the_qualities_of_its_run(): void {
		$job   = $this->job_for( 'author', 'held' );
		$set   = fn( string $user, array $quality ): WP_REST_Response => $this->as( $user, 'POST', "/jobs/$job/quality", array( 'quality' => $quality ) );
		$jpeg  = array( 'jpeg' => 70 );
		$items = JobRepository::items( $job );

		$this->assertSame( 403, $set( 'author2', $jpeg )->get_status() );
		$this->assertSame( 403, $set( 'administrator', $jpeg )->get_status(), 'Not even a manager: the preview is the owner\'s.' );
		$this->assertSame( 400, $set( 'author', array( 'jpeg' => 0 ) )->get_status() );
		$this->assertSame( 400, $set( 'author', array( 'avif' => 50 ) )->get_status() );
		$options = $set(
			'author',
			array(
				'jpeg' => 70,
				'webp' => 65,
			)
		)->get_data()['options'];
		$this->assertSame( array( 70, 65, 80 ), array_values( $options['quality'] ) );

		// The run uses them; the settings stay as they were.
		$this->assertSame( 'queued', $this->as( 'author', 'POST', "/jobs/$job/release" )->get_data()['status'] );
		$claim = $this->as( 'author', 'POST', '/queue/claim', array( 'count' => 8 ) )->get_data();
		$this->assertSame( 70, ( (array) $claim['jobs'] )[ $job ]['options']['quality']['jpeg'] );
		$this->assertCount( count( $items ), $claim['items'] );
		$this->assertSame( 82, Settings::get()['quality']['jpeg'] );
		$this->assertSame( 409, $set( 'author', $jpeg )->get_status(), 'Only while held.' );
	}

	public function test_a_held_job_left_behind_can_be_continued_or_taken_over(): void {
		$job   = $this->job_for( 'author', 'held' );
		$items = JobRepository::items( $job );
		$can   = fn( string $user ): array => $this->as( $user, 'GET', '/queue', array( 'scope' => 'administrator' === $user ? 'all' : 'mine' ) )->get_data()['active'][0]['can'];

		// While its preview is open (leased), only the previewer continues it.
		$this->as( 'author', 'POST', "/items/{$items[0]['id']}/claim" );
		$this->assertFalse( $can( 'author' )['release'] );

		// The preview was left: its lease lapsed.
		JobRepository::update_item( $items[0]['id'], array( 'lease_expires' => JobRepository::now( -1 ) ) );
		$this->assertTrue( $can( 'author' )['release'] );
		$this->assertTrue( $can( 'administrator' )['release'] );

		// A manager taking it over gets a queued job, which their runner claims.
		$taken = $this->as( 'administrator', 'POST', "/jobs/$job/takeover" )->get_data();
		$this->assertSame( 'queued', $taken['status'] );
		$this->assertCount( count( $items ), $this->as( 'administrator', 'POST', '/queue/claim', array( 'count' => 8 ) )->get_data()['items'] );
	}

	public function test_manager_without_optimize_can_still_pause_and_resume_jobs(): void {
		$job = $this->job_for( 'author' );
		Settings::update(
			array(
				'capabilities' => array(
					'manage'   => 'manage_options',
					'optimize' => 'open_optimizer_custom_opt',
				),
			)
		);
		// Grant custom cap to author only, not administrator (in single-site, admin doesn't have unregistered caps).
		get_userdata( $this->users['author'] )->add_cap( 'open_optimizer_custom_opt' );

		$this->assertSame( 'paused', $this->as( 'administrator', 'POST', "/jobs/$job/pause" )->get_data()['status'] );
		$this->assertSame( 'queued', $this->as( 'administrator', 'POST', "/jobs/$job/resume" )->get_data()['status'] );

		// A manager without OPTIMIZE cannot change quality even on a held preview they own.
		$held = JobService::start( JobRepository::job( $job )['attachment_id'], $this->users['administrator'], false, 'manual', 'held' );
		if ( is_wp_error( $held ) ) {
			JobService::cancel( $job );
			$held = JobService::start( JobRepository::job( $job )['attachment_id'], $this->users['administrator'], false, 'manual', 'held' );
		}
		$this->assertIsArray( $held );
		$this->assertSame( 403, $this->as( 'administrator', 'POST', "/jobs/{$held['id']}/quality", array( 'quality' => array( 'jpeg' => 70 ) ) )->get_status() );
	}

	public function test_another_user_cannot_renew_or_release_a_lease_even_with_its_token(): void {
		$job    = $this->job_for( 'author' );
		$leased = $this->as( 'author', 'POST', '/queue/claim', array( 'count' => 1 ) )->get_data()['items'][0];
		$leases = array( $leased['id'] => $leased['leaseToken'] );

		$beat = $this->as( 'author2', 'POST', '/queue/heartbeat', array( 'leases' => $leases ) )->get_data();
		$this->assertSame( array( $leased['id'] ), $beat['lost'] );

		$this->as( 'author2', 'POST', '/queue/release', array( 'leases' => $leases ) );
		$this->assertTrue( JobRepository::holds( $leased['id'], $leased['leaseToken'], $this->users['author'], false ), 'Still leased to the owner.' );

		$this->as( 'author', 'POST', "/jobs/$job/pause" );
		$items = JobRepository::items( $job );
		$this->assertSame( 409, $this->as( 'author', 'POST', "/items/{$items[1]['id']}/claim" )->get_status(), 'Paused jobs cannot be claimed.' );
	}
}
