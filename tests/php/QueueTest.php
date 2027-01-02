<?php
/**
 * Queue tests: claiming, leases, pause, resume, held jobs and takeover.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Queue\JobRepository
 * @covers \OpenOptimizer\Queue\JobService
 */
class QueueTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	private const SKIPPED = array(
		'outcome' => 'skipped',
		'reason'  => 'test',
	);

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
		wp_set_current_user( $this->users['author'] );
	}

	/**
	 * Starts a job and returns its ID.
	 *
	 * @param int    $owner  Owner.
	 * @param string $type   Job type.
	 * @param string $status Initial status.
	 */
	private function job( int $owner, string $type = 'manual', string $status = 'queued' ): int {
		$job = JobService::start( $this->upload( 'photo.jpg' ), $owner, false, $type, $status );
		$this->assertIsArray( $job );
		return (int) $job['id'];
	}

	/**
	 * Item ID => token for leased items.
	 *
	 * @param array<int, array<string, mixed>> $items Lease payloads.
	 * @return array<int, string>
	 */
	private function tokens( array $items ): array {
		return array_column( $items, 'leaseToken', 'id' );
	}

	public function test_claims_follow_priority_and_never_overlap(): void {
		$manual = $this->job( $this->users['author'] );
		$upload = $this->job( $this->users['author'], 'upload' );
		$total  = count( JobRepository::items( $manual ) ) + count( JobRepository::items( $upload ) );

		$first = JobService::claim( 2 );
		$this->assertSame( array( $upload ), array_values( array_unique( array_column( $first['items'], 'jobId' ) ) ), 'Uploads come first.' );
		$this->assertSame( 'running', JobRepository::job( $upload )['status'] );
		$this->assertArrayHasKey( $upload, (array) $first['jobs'] );
		$this->assertGreaterThan( 0, $first['items'][0]['width'] );

		$seen = array_column( $first['items'], 'id' );
		for ( $next = JobService::claim( 3 )['items']; $next; $next = JobService::claim( 3 )['items'] ) {
			$this->assertSame( array(), array_intersect( $seen, array_column( $next, 'id' ) ), 'No item is leased twice.' );
			$seen = array_merge( $seen, array_column( $next, 'id' ) );
		}
		$this->assertCount( $total, $seen );
		$this->assertSame( $total, JobRepository::claimable_count( $this->users['author'], false ), 'Leased items are still queued.' );
	}

	public function test_small_files_of_an_image_are_claimed_first(): void {
		$job    = $this->job( $this->users['author'] );
		$pixels = array();
		for ( $claim = JobService::claim( 2 )['items']; $claim; $claim = JobService::claim( 2 )['items'] ) {
			foreach ( $claim as $item ) {
				$this->assertSame( $job, $item['jobId'] );
				$pixels[] = $item['width'] * $item['height'];
			}
		}
		$sorted = $pixels;
		sort( $sorted );
		$this->assertGreaterThan( 2, count( array_unique( $pixels ) ) );
		$this->assertSame( $sorted, $pixels );
	}

	public function test_runners_claim_their_own_jobs_and_managers_unowned_ones(): void {
		$authors = $this->job( $this->users['author'] );
		$nobody  = $this->job( 0, 'upload' );

		wp_set_current_user( $this->users['administrator'] );
		$this->assertSame( array( $nobody ), array_values( array_unique( array_column( JobService::claim( 8 )['items'], 'jobId' ) ) ), 'Only unowned jobs, not the author\'s.' );

		wp_set_current_user( $this->users['author'] );
		$jobs = array_unique( array_column( JobService::claim( 8 )['items'], 'jobId' ) );
		$this->assertSame( array( $authors ), array_values( $jobs ) );
	}

	public function test_a_job_paused_while_claiming_is_not_leased(): void {
		$job   = $this->job( $this->users['author'] );
		$pause = static function ( string $query ) use ( $job ): string {
			// Pause lands between the claim's SELECT and its UPDATE.
			if ( false !== strpos( $query, 'SET i.lease_token' ) ) {
				JobRepository::transition( $job, JobRepository::JOB_CLAIMABLE, 'paused' );
			}
			return $query;
		};
		add_filter( 'query', $pause );
		$items = JobService::claim( 8 )['items'];
		remove_filter( 'query', $pause );

		$this->assertSame( array(), $items );
		$this->assertSame( 'paused', JobRepository::job( $job )['status'] );
		$this->assertFalse( JobRepository::has_live_lease( $job ) );
	}

	public function test_expired_leases_are_claimable_again_and_renewal_keeps_them(): void {
		add_filter( 'open_optimizer_lease_seconds', static fn() => 60 );
		$job    = $this->job( $this->users['author'] );
		$leased = JobService::claim( 1 )['items'];
		$id     = $leased[0]['id'];

		$this->assertSame( array(), JobRepository::renew( $this->tokens( $leased ), 60 ) );
		$this->assertTrue( JobRepository::has_live_lease( $job ) );

		// The runner went away: its lease ran out.
		JobRepository::update_item( $id, array( 'lease_expires' => JobRepository::now( -1 ) ) );
		$again = JobService::claim( 1 )['items'];
		$this->assertSame( $id, $again[0]['id'] );
		$this->assertNotSame( $leased[0]['leaseToken'], $again[0]['leaseToken'] );
		$this->assertSame( array( $id ), JobRepository::renew( $this->tokens( $leased ), 60 ), 'The old token is lost.' );
		$this->assertSame( 'open_optimizer_bad_lease', JobService::authorize( (array) JobRepository::item( $id ), $leased[0]['leaseToken'] )->get_error_code() );
	}

	public function test_released_items_go_back_to_the_queue(): void {
		$this->job( $this->users['author'] );
		$leased = JobService::claim( 2 )['items'];
		JobRepository::release( $this->tokens( $leased ) );
		$this->assertSame( array_column( $leased, 'id' ), array_column( JobService::claim( 2 )['items'], 'id' ) );
	}

	public function test_pause_stops_claims_but_lets_leased_items_finish(): void {
		$job    = $this->job( $this->users['author'] );
		$leased = JobService::claim( 1 )['items'][0];
		$paused = array();
		add_action(
			'open_optimizer_job_paused',
			static function ( $id ) use ( &$paused ): void {
				$paused[] = $id;
			}
		);

		$this->assertNull( JobService::pause( $job ) );
		$this->assertSame( array( $job ), $paused );
		$this->assertSame( 'paused', JobRepository::job( $job )['status'] );
		$this->assertSame( array(), JobService::claim( 8 )['items'] );
		$this->assertSame( 0, JobRepository::claimable_count( $this->users['author'], false ) );
		$this->assertSame( array(), JobRepository::renew( array( $leased['id'] => $leased['leaseToken'] ), 60 ), 'In-flight items keep their lease.' );

		$item   = (array) JobRepository::item( $leased['id'] );
		$result = JobService::record( $item, self::SKIPPED, null );
		$this->assertSame( 'skipped', $result['status'] );
		$this->assertSame( 'open_optimizer_job_state', JobService::pause( $job )->get_error_code(), 'Already paused.' );

		$this->assertNull( JobService::resume( $job ) );
		$this->assertSame( 'queued', JobRepository::job( $job )['status'] );
		$this->assertNotSame( array(), JobService::claim( 8 )['items'] );
	}

	public function test_held_jobs_are_claimed_only_item_by_item(): void {
		$job   = $this->job( $this->users['author'], 'manual', 'held' );
		$items = JobRepository::items( $job );
		$this->assertSame( array(), JobService::claim( 8 )['items'], 'The queue skips a held job.' );

		$lease = JobService::claim_item( $items[0] );
		$this->assertIsArray( $lease );
		$this->assertSame( 'held', JobRepository::job( $job )['status'] );
		$this->assertSame( 'open_optimizer_leased', JobService::claim_item( (array) JobRepository::item( $items[0]['id'] ) )->get_error_code() );

		$this->assertNull( JobService::release_held( $job ) );
		$this->assertSame( 'queued', JobRepository::job( $job )['status'] );
		$this->assertNotContains( $items[0]['id'], array_column( JobService::claim( 8 )['items'], 'id' ), 'The preview item stays leased.' );
	}

	public function test_abandoned_held_jobs_are_cancelled_but_open_previews_kept(): void {
		global $wpdb;
		$job   = $this->job( $this->users['author'], 'manual', 'held' );
		$items = JobRepository::items( $job );
		$lease = JobService::claim_item( $items[0] );
		$this->assertIsArray( $lease );
		$age = static function () use ( $wpdb, $job ): void {
			$wpdb->update( JobRepository::table( 'opimop_jobs' ), array( 'updated_at' => JobRepository::now( -JobService::HELD_SECONDS - 60 ) ), array( 'id' => $job ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Ages the job.
		};

		// Old, but the compare view keeps renewing its lease.
		$age();
		JobService::expire_held();
		$this->assertSame( 'held', JobRepository::job( $job )['status'] );

		// The tab went away: the lease ran out.
		JobRepository::update_item( $items[0]['id'], array( 'lease_expires' => JobRepository::now( -1 ) ) );
		$age();
		JobService::claim( 1 );
		$this->assertSame( 'cancelled', JobRepository::job( $job )['status'] );
		$this->assertNull( JobRepository::active_job_for( (int) $items[0]['attachment_id'] ), 'The image is free again.' );
	}

	public function test_take_over_moves_the_job_and_revokes_live_leases(): void {
		$job    = $this->job( $this->users['author'] );
		$leased = JobService::claim( 2 )['items'];
		$moves  = array();
		add_action(
			'open_optimizer_job_taken_over',
			static function ( ...$args ) use ( &$moves ): void {
				$moves[] = $args;
			},
			10,
			3
		);

		wp_set_current_user( $this->users['administrator'] );
		$this->assertTrue( JobRepository::has_live_lease( $job ) );
		$this->assertNull( JobService::take_over( $job ) );
		$this->assertSame( array( array( $job, $this->users['author'], $this->users['administrator'] ) ), $moves );
		$this->assertFalse( JobRepository::has_live_lease( $job ) );
		$this->assertSame( $this->users['administrator'], JobRepository::job( $job )['owner_id'] );

		// The author's runner finds out on its next call.
		wp_set_current_user( $this->users['author'] );
		$this->assertEqualsCanonicalizing( array_column( $leased, 'id' ), JobRepository::renew( $this->tokens( $leased ), 60 ) );
		$this->assertSame( 403, JobService::authorize( (array) JobRepository::item( $leased[0]['id'] ), $leased[0]['leaseToken'] )->get_error_data()['status'] );
		$this->assertSame( array(), JobService::claim( 8 )['items'] );

		wp_set_current_user( $this->users['administrator'] );
		$claimed = JobService::claim( 8 )['items'];
		$this->assertCount( count( JobRepository::items( $job ) ), $claimed );
		foreach ( $claimed as $item ) {
			JobService::record( (array) JobRepository::item( $item['id'] ), self::SKIPPED, null );
		}
		$log = Logger::for_attachment( JobRepository::job( $job )['attachment_id'] )[0];
		$this->assertSame( $this->users['administrator'], (int) $log['user_id'] );
		$this->assertSame( $this->users['author'], (int) $log['taken_over_from'] );
	}

	public function test_a_result_racing_a_take_over_is_refused(): void {
		$job  = $this->job( $this->users['author'] );
		$item = (array) JobRepository::item( JobService::claim( 1 )['items'][0]['id'] );
		$this->assertNull( JobService::authorize( $item, $item['lease_token'] ) );

		wp_set_current_user( $this->users['administrator'] );
		JobService::take_over( $job );
		$this->assertSame( 'open_optimizer_bad_lease', JobService::record( $item, array( 'outcome' => 'skipped' ), null )->get_error_code() );
	}

	public function test_listing_counts_items_by_status(): void {
		$job = $this->job( $this->users['author'] );
		JobService::claim( 1 );
		$list = JobRepository::list_jobs( $this->users['author'], JobRepository::JOB_ACTIVE );
		$this->assertSame( array( $job ), array_column( $list, 'id' ) );
		$this->assertSame( count( JobRepository::items( $job ) ), $list[0]['counts']['queued'] );
		$this->assertSame( 1, $list[0]['counts']['leased'] );
		$this->assertSame( array(), JobRepository::list_jobs( $this->users['administrator'], JobRepository::JOB_ACTIVE ) );
	}

	public function test_paused_jobs_cannot_have_individual_items_claimed(): void {
		$job   = $this->job( $this->users['author'] );
		$items = JobRepository::items( $job );
		$this->assertNull( JobService::pause( $job ) );

		$result = JobService::claim_item( $items[0] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'open_optimizer_not_active', $result->get_error_code() );
		$this->assertNull( JobRepository::claim_item( $items[0]['id'], 60, $this->users['author'], false ) );
	}

	public function test_expired_leases_cannot_be_resurrected_and_tokens_are_case_sensitive(): void {
		$job    = $this->job( $this->users['author'] );
		$leased = JobService::claim( 1 )['items'][0];
		$id     = $leased['id'];
		$token  = $leased['leaseToken'];

		// Flip ASCII letter case: BINARY comparison must reject it.
		$flipped = strtr( $token, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz' );
		if ( $flipped !== $token ) {
			$this->assertSame( array( $id ), JobRepository::renew( array( $id => $flipped ), 60, $this->users['author'], false ) );
			JobRepository::release( array( $id => $flipped ), $this->users['author'], false );
			$this->assertTrue( JobRepository::holds( $id, $token, $this->users['author'], false ) );
		}

		// Expired lease cannot be renewed even before another runner reclaims it.
		JobRepository::update_item( $id, array( 'lease_expires' => JobRepository::now( -1 ) ) );
		$this->assertSame( array( $id ), JobRepository::renew( array( $id => $token ), 60, $this->users['author'], false ) );
		$this->assertFalse( JobRepository::holds( $id, $token, $this->users['author'], false ) );
	}

	public function test_lock_accepts_long_keys(): void {
		$ok = \OpenOptimizer\Queue\Lock::with_key( str_repeat( 'k', 80 ), static fn(): bool => true );
		$this->assertTrue( $ok );
	}
}
