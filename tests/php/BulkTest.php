<?php
/**
 * Bulk runs: start, advance, finish, pause, resume, cancel, take over.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Backup\BackupStore;
use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Bulk\Regenerator;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use WP_Error;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Bulk\BulkService
 * @covers \OpenOptimizer\Bulk\BulkRepository
 * @covers \OpenOptimizer\Bulk\Regenerator
 * @covers \OpenOptimizer\Backup\StaleGuard
 */
class BulkTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
		tear_down as uploads_tear_down;
	}

	/**
	 * The administrator running the tests.
	 *
	 * @var int
	 */
	private int $admin = 0;

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		remove_image_size( 'oo_test' );
		$this->uploads_tear_down();
	}

	/**
	 * Starts a run and returns it.
	 *
	 * @param string               $scope   all or selected.
	 * @param int[]                $ids     Selection.
	 * @param array<string, mixed> $options Options.
	 * @return array<string, mixed>
	 */
	private function start( string $scope = 'all', array $ids = array(), array $options = array() ): array {
		$run = BulkService::start( $this->admin, $scope, $ids, $options );
		$this->assertIsArray( $run );
		return $run;
	}

	/**
	 * Marks every queued file of a job skipped, as a runner would report it.
	 *
	 * @param int $job_id Job ID.
	 */
	private function finish_job( int $job_id ): void {
		foreach ( JobRepository::items( $job_id ) as $item ) {
			if ( 'queued' === $item['status'] ) {
				$this->assertIsArray( JobService::claim_item( $item ) );
				JobService::record(
					(array) JobRepository::item( $item['id'] ),
					array(
						'outcome' => 'skipped',
						'reason'  => 'test',
					),
					null
				);
			}
		}
	}

	public function test_a_run_lists_supported_images_and_only_one_runs_at_a_time(): void {
		$jpeg = $this->upload( 'photo.jpg' );
		$png  = $this->upload( 'graphic-alpha.png' );
		$text = self::factory()->attachment->create( array( 'post_mime_type' => 'text/plain' ) );
		$hook = array();
		add_action(
			'open_optimizer_bulk_started',
			static function ( $id, $options, $total ) use ( &$hook ): void {
				$hook = array( $id, $options, $total );
			},
			10,
			3
		);

		$run = $this->start();
		$this->assertSame( 'running', $run['status'] );
		$this->assertSame( array( $run['id'], array( 'regenerate' => false, 'pngLossy' => false ), 2 ), $hook ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 2, BulkRepository::counts( $run['id'] )['waiting'] );
		$this->assertNotContains( $text, wp_list_pluck( BulkRepository::items_with_status( $run['id'], 'waiting', 10 ), 'attachment_id' ) );

		$again = BulkService::start( $this->admin, 'selected', array( $jpeg ), array() );
		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'open_optimizer_bulk_active', $again->get_error_code() );

		BulkService::cancel( $run['id'] );
		$selected = $this->start( 'selected', array( $png, $text, $png ) );
		$this->assertSame( 1, $selected['total'], 'Unsupported and repeated IDs are dropped.' );
	}

	public function test_advance_makes_priority_three_jobs_for_the_owner_only(): void {
		$ids = array( $this->upload( 'photo.jpg' ), $this->upload( 'photo.webp' ) );
		$run = $this->start( 'selected', $ids );

		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertSame( 0, BulkService::advance( $other )['prepared'], 'Only the owner\'s runner advances it.' );
		$this->assertSame( 2, BulkService::waiting_for( $this->admin ) );

		$result = BulkService::advance( $this->admin );
		$this->assertSame(
			array(
				'prepared' => 2,
				'waiting'  => 0,
			),
			$result
		);
		$job = JobRepository::active_job_for( $ids[0] );
		$this->assertSame( 'bulk', $job['type'] );
		$this->assertSame( 3, $job['priority'] );
		$this->assertSame( $run['id'], $job['run_id'] );
		$this->assertSame( $this->admin, $job['owner_id'] );
		$this->assertSame( 2, BulkRepository::counts( $run['id'] )['queued'] );
	}

	public function test_uploads_and_manual_jobs_are_claimed_before_bulk(): void {
		$bulk = $this->upload( 'photo.jpg' );
		$this->start( 'selected', array( $bulk ) );
		BulkService::advance( $this->admin );
		$manual = JobService::start( $this->upload( 'photo.webp' ), $this->admin );
		$upload = JobService::start( $this->upload( 'photo.png' ), $this->admin, false, 'upload' );

		// One item at a time: each claim takes the highest priority first.
		foreach ( array( (int) $upload['id'], (int) $manual['id'], (int) JobRepository::active_job_for( $bulk )['id'] ) as $expected ) {
			$this->assertSame( $expected, JobService::claim( 1 )['items'][0]['jobId'] );
			JobService::cancel( $expected );
		}
	}

	public function test_advance_stops_at_its_budget(): void {
		add_filter( 'open_optimizer_bulk_advance_seconds', static fn() => 1 );
		$ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = $this->upload( 'photo.jpg' );
		}
		$this->start( 'selected', $ids );
		$slow = static function ( $data ) {
			usleep( 600000 );
			return $data;
		};
		add_filter( 'open_optimizer_job_created', $slow );
		$first = BulkService::advance( $this->admin );
		remove_filter( 'open_optimizer_job_created', $slow );
		$this->assertSame( 2, $first['prepared'] );
		$this->assertSame( 1, $first['waiting'] );
	}

	public function test_files_already_optimized_with_these_settings_are_left_alone(): void {
		$done  = $this->upload( 'photo.jpg' );
		$other = $this->upload( 'photo.jpg' );
		$hash  = JobService::settings_hash( JobService::worker_options( false ) );
		foreach ( array(
			$done  => $hash,
			$other => 'older-settings',
		) as $id => $settings ) {
			foreach ( FileSet::for_attachment( $id ) as $file ) {
				$this->assertTrue( BackupStore::backup( $id, $file ) );
				State::record_file(
					$id,
					$file['key'],
					array(
						'source_bytes'    => $file['bytes'],
						'optimized_bytes' => $file['bytes'],
						'settings_hash'   => $settings,
					)
				);
			}
		}
		$run = $this->start( 'selected', array( $done, $other ) );
		BulkService::advance( $this->admin );

		$counts = BulkRepository::counts( $run['id'] );
		$this->assertSame( 1, $counts['skipped'] );
		$this->assertSame( 1, $counts['queued'] );
		$this->assertNull( JobRepository::active_job_for( $done ) );
		$this->assertCount( count( FileSet::for_attachment( $other ) ), JobRepository::items( JobRepository::active_job_for( $other )['id'] ), 'Redone from backups.' );
	}

	public function test_a_run_finishes_with_its_jobs_and_reports_counts(): void {
		$ids      = array( $this->upload( 'photo.jpg' ), $this->upload( 'photo.png' ) );
		$run      = $this->start( 'selected', $ids );
		$finished = array();
		add_action(
			'open_optimizer_bulk_finished',
			static function ( $id, $status, $counts ) use ( &$finished ): void {
				$finished = array( $id, $status, $counts );
			},
			10,
			3
		);
		BulkService::advance( $this->admin );

		$this->finish_job( JobRepository::active_job_for( $ids[0] )['id'] );
		$this->assertSame( 'running', BulkRepository::run( $run['id'] )['status'] );
		$files = count( FileSet::for_attachment( $ids[1] ) );
		$this->finish_job( JobRepository::active_job_for( $ids[1] )['id'] );

		$done = BulkRepository::run( $run['id'] );
		$this->assertSame( 'done', $done['status'] );
		$this->assertNotNull( $done['finished_at'] );
		$this->assertSame( count( FileSet::for_attachment( $ids[0] ) ) + $files, $done['files_skipped'] );
		$this->assertSame( array( $run['id'], 'done' ), array_slice( $finished, 0, 2 ) );
		$this->assertSame( 2, $finished[2]['done'] );
	}

	public function test_pause_resume_cancel_and_take_over(): void {
		$ids = array( $this->upload( 'photo.jpg' ), $this->upload( 'photo.webp' ), $this->upload( 'photo.png' ) );
		$run = $this->start( 'selected', $ids );

		$this->assertNull( BulkService::pause( $run['id'] ) );
		$this->assertSame( 0, BulkService::advance( $this->admin )['prepared'], 'A paused run is not advanced.' );
		$this->assertSame( 'open_optimizer_run_state', BulkService::pause( $run['id'] )->get_error_code() );
		$this->assertNull( BulkService::resume( $run['id'] ) );
		BulkService::advance( $this->admin );
		$job = JobRepository::active_job_for( $ids[1] );
		$this->assertNull( BulkService::pause( $run['id'] ) );
		$this->assertSame( 'paused', JobRepository::job( $job['id'] )['status'], 'Its jobs pause too.' );
		$this->assertNull( BulkService::resume( $run['id'] ) );
		$this->assertSame( 'queued', JobRepository::job( $job['id'] )['status'] );

		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $other );
		$this->assertNull( BulkService::take_over( $run['id'] ) );
		$this->assertSame( $other, BulkRepository::run( $run['id'] )['owner_id'] );
		$this->assertSame( $this->admin, BulkRepository::run( $run['id'] )['taken_over_from'] );
		$this->assertSame( $other, JobRepository::job( $job['id'] )['owner_id'] );

		$this->assertNull( BulkService::cancel( $run['id'] ) );
		$this->assertSame( 'cancelled', BulkRepository::run( $run['id'] )['status'] );
		$this->assertSame( 'cancelled', JobRepository::job( $job['id'] )['status'] );
		$this->assertSame( 0, BulkRepository::counts( $run['id'] )['waiting'] + BulkRepository::counts( $run['id'] )['queued'] );
		$this->assertSame( 'open_optimizer_run_state', BulkService::cancel( $run['id'] )->get_error_code() );
	}

	public function test_deleted_and_busy_images_are_skipped(): void {
		$gone = $this->upload( 'photo.jpg' );
		$busy = $this->upload( 'photo.webp' );
		$run  = $this->start( 'selected', array( $gone, $busy ) );
		$this->assertIsArray( JobService::start( $busy, $this->admin ) );

		wp_delete_attachment( $gone, true );
		BulkService::advance( $this->admin );
		$this->assertSame( 2, BulkRepository::counts( $run['id'] )['skipped'] );
		$this->assertSame( 'done', BulkRepository::run( $run['id'] )['status'] );
	}

	public function test_missing_sizes_are_generated_and_failures_recorded(): void {
		$id = $this->upload( 'photo.jpg' );
		add_image_size( 'oo_test', 123, 123, true );
		$this->assertArrayHasKey( 'oo_test', wp_get_missing_image_subsizes( $id ) );

		$run = $this->start( 'selected', array( $id ), array( 'regenerate' => true ) );
		BulkService::advance( $this->admin );
		$this->assertArrayHasKey( 'oo_test', wp_get_attachment_metadata( $id )['sizes'] );
		$keys = array_column( JobRepository::items( JobRepository::active_job_for( $id )['id'] ), 'file_key' );
		$this->assertContains( FileSet::key_for( dirname( get_attached_file( $id ) ) . '/' . wp_get_attachment_metadata( $id )['sizes']['oo_test']['file'] ), $keys );
		BulkService::cancel( $run['id'] );

		// No image editor: the size stays missing and is recorded as skipped.
		add_image_size( 'oo_test', 77, 77, true );
		$meta = wp_get_attachment_metadata( $id );
		unset( $meta['sizes']['oo_test'] );
		wp_update_attachment_metadata( $id, $meta );
		add_filter( 'wp_image_editors', '__return_empty_array' );
		$this->assertSame( array( 'size:oo_test' => 'size-not-generated' ), Regenerator::fill_missing( $id ) );
		remove_filter( 'wp_image_editors', '__return_empty_array' );
	}

	public function test_an_image_whose_generation_died_is_optimized_without_it(): void {
		$id   = $this->upload( 'photo.jpg' );
		$run  = $this->start( 'selected', array( $id ), array( 'regenerate' => true ) );
		$item = BulkRepository::items_with_status( $run['id'], 'waiting', 1 )[0];
		BulkRepository::update_item( $item['id'], 'waiting', array( 'status' => 'preparing' ) ); // The request died here.

		BulkService::advance( $this->admin );
		$items  = JobRepository::items( JobRepository::active_job_for( $id )['id'] );
		$failed = array_values( array_filter( $items, static fn( $i ) => 'size:*' === $i['file_key'] ) );
		$this->assertSame( 'skipped', $failed[0]['status'] );
		$this->assertSame( 'generation-failed', $failed[0]['result']['reason'] );
	}

	public function test_a_rewritten_size_loses_its_backup_and_record(): void {
		$id   = $this->upload( 'photo.jpg' );
		$meta = wp_get_attachment_metadata( $id );
		$name = (string) array_key_first( $meta['sizes'] );
		$key  = (string) FileSet::key_for( dirname( get_attached_file( $id ) ) . '/' . $meta['sizes'][ $name ]['file'] );
		$file = FileSet::file( $id, $key );
		$this->assertTrue( BackupStore::backup( $id, $file ) );
		State::record_file(
			$id,
			$key,
			array(
				'source_bytes'    => 1,
				'optimized_bytes' => 1,
				'settings_hash'   => 'x',
			)
		);
		$usage = BackupStore::usage();

		// WordPress makes the size again at the same path.
		unset( $meta['sizes'][ $name ] );
		wp_update_attachment_metadata( $id, $meta );
		Regenerator::fill_missing( $id );

		$this->assertArrayNotHasKey( $key, State::backups( $id ) );
		$this->assertArrayNotHasKey( $key, State::get( $id )['files'] );
		$this->assertFileDoesNotExist( BackupStore::path( $key ) );
		$this->assertSame( $usage - (int) $file['bytes'], BackupStore::usage() );
	}
}
