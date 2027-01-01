<?php
/**
 * Queue progress (the batch and the bulk run) tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\Runner;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\Progress;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Queue\Progress
 */
class ProgressTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * Author whose queue is measured.
	 *
	 * @var int
	 */
	private int $author;

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $this->author );
	}

	/**
	 * Queues a job on a new image.
	 *
	 * @param int    $owner Owner; 0 for none.
	 * @param string $type  Job type.
	 * @return int Job ID.
	 */
	private function job( int $owner, string $type = 'manual' ): int {
		$job = JobService::start( $this->upload( 'photo.jpg' ), $owner, false, $type );
		$this->assertIsArray( $job );
		return (int) $job['id'];
	}

	/**
	 * Settles every file of a job, the first one optimized when asked.
	 *
	 * @param int  $job_id   Job ID.
	 * @param bool $optimize Replace the first file with a smaller one.
	 */
	private function finish( int $job_id, bool $optimize = false ): void {
		foreach ( JobRepository::items( $job_id ) as $n => $item ) {
			$this->assertIsArray( JobService::claim_item( $item ) );
			$item   = (array) JobRepository::item( $item['id'] );
			$upload = null;
			if ( $optimize && 0 === $n ) {
				$path   = (string) FileSet::path_for( $item['file_key'] );
				$editor = wp_get_image_editor( $path );
				$this->assertNotWPError( $editor );
				$editor->set_quality( 30 );
				$saved = $editor->save( $this->temp_path( 'optimized.jpg' ), 'image/jpeg' );
				$this->assertIsArray( $saved );
				$upload = $saved['path'];
			}
			$report = $upload
				? array( 'outcome' => 'optimized' )
				: array(
					'outcome' => 'skipped',
					'reason'  => 'not-smaller',
				);
			$this->assertNotWPError( JobService::record( $item, $report + array( 'elapsedMs' => 5 ), $upload ) );
		}
		$this->assertSame( 'done', JobRepository::job( $job_id )['status'] );
	}

	/**
	 * Moves a job's times into the past.
	 *
	 * @param int $job_id  Job ID.
	 * @param int $created Seconds ago it was created.
	 * @param int $updated Seconds ago it last changed.
	 */
	private function age( int $job_id, int $created, int $updated ): void {
		global $wpdb;
		$times = array(
			'created_at' => JobRepository::now( -$created ),
			'updated_at' => JobRepository::now( -$updated ),
		);
		$wpdb->update( JobRepository::table( 'opimop_jobs' ), $times, array( 'id' => $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Ages the job.
	}

	public function test_an_empty_queue_has_no_batch_and_no_bulk_run(): void {
		$this->assertSame(
			array(
				'batch' => array(
					'id'            => 0,
					'total'         => 0,
					'finished'      => 0,
					'paused'        => 0,
					'uploads'       => 0,
					'filesTotal'    => 0,
					'filesFinished' => 0,
					'bytesSaved'    => 0,
				),
				'bulk'  => null,
			),
			Progress::for_user( $this->author )
		);
	}

	public function test_the_batch_counts_images_files_and_bytes(): void {
		$first  = $this->job( $this->author, 'upload' );
		$second = $this->job( $this->author );
		$files  = count( JobRepository::items( $first ) );
		$this->finish( $first, true );

		$batch = Progress::for_user( $this->author )['batch'];
		$this->assertSame( $first, $batch['id'] );
		$this->assertSame( 2, $batch['total'] );
		$this->assertSame( 1, $batch['finished'] );
		$this->assertSame( 1, $batch['uploads'] );
		$this->assertSame( $files + count( JobRepository::items( $second ) ), $batch['filesTotal'] );
		$this->assertSame( $files, $batch['filesFinished'] );
		$this->assertGreaterThan( 0, $batch['bytesSaved'] );

		// One more file of the second image: the files move, the images don't.
		$item = JobRepository::items( $second )[0];
		$this->assertIsArray( JobService::claim_item( $item ) );
		JobService::record(
			(array) JobRepository::item( $item['id'] ),
			array(
				'outcome' => 'skipped',
				'reason'  => 'not-smaller',
			),
			null
		);
		$batch = Progress::for_user( $this->author )['batch'];
		$this->assertSame( 1, $batch['finished'] );
		$this->assertSame( $files + 1, $batch['filesFinished'] );
	}

	public function test_finished_jobs_join_the_batch_only_across_a_short_gap(): void {
		$old     = $this->job( $this->author );
		$earlier = $this->job( $this->author );
		$recent  = $this->job( $this->author );
		$queued  = $this->job( $this->author );
		foreach ( array( $old, $earlier, $recent ) as $job ) {
			$this->finish( $job );
		}
		// The queued job began 100 s ago. One job finished 30 s before that
		// and began at 300 s; the next finished 30 s before that one began.
		$this->age( $queued, 100, 100 );
		$this->age( $recent, 300, 100 + 30 );
		$this->age( $earlier, 400, 300 + 30 );
		// The queue then sat empty for longer than the gap.
		$this->age( $old, 900, 400 + Progress::GAP + 5 );

		$batch = Progress::for_user( $this->author )['batch'];
		$this->assertSame( 3, $batch['total'], 'The batch grows backwards through jobs that overlap or nearly do.' );
		$this->assertSame( 2, $batch['finished'] );
		$this->assertSame( $earlier, $batch['id'] );
	}

	public function test_a_batch_that_just_finished_is_reported_for_a_while(): void {
		$job = $this->job( $this->author );
		$this->finish( $job );
		$batch = Progress::for_user( $this->author )['batch'];
		$this->assertSame( array( 1, 1 ), array( $batch['total'], $batch['finished'] ) );

		$this->age( $job, 600, Progress::GAP + 5 );
		$this->assertSame( 0, Progress::for_user( $this->author )['batch']['total'] );
	}

	public function test_paused_jobs_count_and_cancelled_ones_dont(): void {
		$paused    = $this->job( $this->author );
		$cancelled = $this->job( $this->author );
		$this->job( $this->author );
		$this->assertNull( JobService::pause( $paused ) );
		$this->assertNull( JobService::cancel( $cancelled ) );

		$batch = Progress::for_user( $this->author )['batch'];
		$this->assertSame( 2, $batch['total'] );
		$this->assertSame( 1, $batch['paused'] );
		$this->assertSame( 0, $batch['finished'] );

		// A job paused long ago doesn't start a batch, or stretch one.
		$this->age( $paused, 9000, 9000 );
		$this->assertSame( 1, Progress::for_user( $this->author )['batch']['total'] );
	}

	public function test_the_batch_is_what_the_users_runner_works_on(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->job( $this->author );
		$this->job( 0 );

		$this->assertSame( 1, Progress::for_user( $this->author )['batch']['total'] );
		$this->assertSame( 1, Progress::for_user( $admin )['batch']['total'], 'Unowned jobs, not the author\'s.' );
		$this->assertSame( 0, Progress::for_user( self::factory()->user->create( array( 'role' => 'author' ) ) )['batch']['total'] );
	}

	public function test_a_bulk_run_is_counted_apart_and_only_for_its_owner(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$ids = array( $this->upload( 'photo.jpg' ), $this->upload( 'photo.jpg' ) );
		$run = BulkService::start( $admin, 'selected', $ids, array() );
		$this->assertIsArray( $run );
		$this->assertSame( 2, BulkService::advance( $admin )['prepared'] );

		$progress = Progress::for_user( $admin );
		$this->assertSame(
			array(
				'total'    => 2,
				'finished' => 0,
				'status'   => 'running',
			),
			$progress['bulk']
		);
		$this->assertSame( 0, $progress['batch']['total'], 'The run\'s jobs are not in the batch.' );
		$this->assertNull( Progress::for_user( $this->author )['bulk'] );

		$this->finish( (int) JobRepository::active_job_for( $ids[0] )['id'] );
		$this->assertSame( 1, Progress::for_user( $admin )['bulk']['finished'] );
	}

	public function test_the_summary_and_the_claim_carry_it(): void {
		$job = $this->job( $this->author );
		$this->assertSame( 1, Runner::summary( $this->author )['progress']['batch']['total'] );

		$request = new \WP_REST_Request( 'POST', '/open-optimizer/v1/queue/claim' );
		$request->set_param( 'count', 1 );
		$claim = rest_get_server()->dispatch( $request )->get_data();
		$this->assertSame( 1, $claim['progress']['batch']['total'] );
		$this->assertNull( $claim['progress']['bulk'] );
		$name = ( (array) $claim['jobs'] )[ $job ]['name'];
		$this->assertSame( wp_basename( (string) get_attached_file( $claim['items'][0]['attachmentId'] ) ), $name );
		$this->assertStringEndsWith( '.jpg', $name );
	}
}
