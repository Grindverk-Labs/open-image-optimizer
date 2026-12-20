<?php
/**
 * Bulk runs: start, advance, finish, pause, resume, cancel, take over.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\Reconciler;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Bulk\Regenerator;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\Lock;
use OpenOptimizer\Settings\Settings;
use WP_Error;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Bulk\BulkService
 * @covers \OpenOptimizer\Bulk\BulkRepository
 * @covers \OpenOptimizer\Bulk\Regenerator
 * @covers \OpenOptimizer\Originals\StaleGuard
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
	 * Settles every queued file of a job: skipped, but the first one as asked.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $first   The first file's outcome: skipped, optimized
	 *                        (replaced with a smaller one) or failed.
	 * @param int    $quality Quality of the smaller one.
	 */
	private function finish_job( int $job_id, string $first = 'skipped', int $quality = 30 ): void {
		foreach ( JobRepository::items( $job_id ) as $n => $item ) {
			if ( 'queued' !== $item['status'] ) {
				continue;
			}
			$this->assertIsArray( JobService::claim_item( $item ) );
			$item   = (array) JobRepository::item( $item['id'] );
			$upload = null;
			if ( 'optimized' === $first && 0 === $n ) {
				$path   = (string) FileSet::path_for( $item['file_key'] );
				$editor = wp_get_image_editor( $path );
				$this->assertNotWPError( $editor );
				$editor->set_quality( $quality );
				$mime  = (string) wp_get_image_mime( $path );
				$saved = $editor->save( $this->temp_path( 'optimized.' . wp_get_default_extension_for_mime_type( $mime ) ), $mime );
				$this->assertIsArray( $saved );
				$upload = $saved['path'];
			}
			if ( $upload ) {
				$report = array( 'outcome' => 'optimized' );
			} elseif ( 'failed' === $first && 0 === $n ) {
				// A reason that isn't retried.
				$report = array(
					'outcome' => 'failed',
					'reason'  => 'upload-too-large',
				);
			} else {
				$report = array(
					'outcome' => 'skipped',
					'reason'  => 'test',
				);
			}
			$this->assertNotWPError( JobService::record( $item, $report, $upload ) );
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
		$run  = $this->start( 'selected', array( $bulk ) );
		BulkService::advance( $this->admin );
		$manual = JobService::start( $this->upload( 'photo.webp' ), $this->admin );
		$upload = JobService::start( $this->upload( 'graphic-alpha.png' ), $this->admin, false, 'upload' );

		// One item at a time: each claim takes the highest priority first.
		// Each file says which bulk run it belongs to, if any.
		$expected = array(
			array( (int) $upload['id'], 0 ),
			array( (int) $manual['id'], 0 ),
			array( (int) JobRepository::active_job_for( $bulk )['id'], (int) $run['id'] ),
		);
		foreach ( $expected as list( $job_id, $run_id ) ) {
			$item = JobService::claim( 1 )['items'][0];
			$this->assertSame( array( $job_id, $run_id ), array( $item['jobId'], $item['runId'] ) );
			JobService::cancel( $job_id );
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
		$hash  = JobService::settings_hash( JobService::worker_options( false ), 'image/jpeg' );
		foreach ( array(
			$done  => $hash,
			$other => 'older-settings',
		) as $id => $settings ) {
			foreach ( FileSet::for_attachment( $id ) as $file ) {
				$this->assertTrue( OriginalStore::keep( $id, $file ) );
				State::record_file(
					$id,
					$file['key'],
					array(
						'source_bytes'    => $file['bytes'],
						'optimized_bytes' => $file['bytes'],
						'optimized_sha1'  => $file['fingerprint'],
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
		$this->assertCount( count( FileSet::for_attachment( $other ) ), JobRepository::items( JobRepository::active_job_for( $other )['id'] ), 'Redone from originals.' );
	}

	public function test_lossy_png_files_a_run_would_make_lossless_are_counted(): void {
		$optimize = function ( int $id, string $mime, bool $lossy, bool $keep = true ): int {
			$files = FileSet::for_attachment( $id );
			foreach ( $files as $file ) {
				if ( $keep ) {
					$this->assertTrue( OriginalStore::keep( $id, $file ) );
				}
				State::record_file(
					$id,
					$file['key'],
					array(
						'source_bytes'    => $file['bytes'],
						'optimized_bytes' => $file['bytes'],
						'optimized_sha1'  => $file['fingerprint'],
						'settings_hash'   => 'h',
						'encoding'        => array(
							'mime'    => $mime,
							'lossy'   => $lossy,
							'quality' => $lossy ? 80 : null,
						),
					)
				);
			}
			return count( $files );
		};
		$lossy    = $this->upload( 'graphic-alpha.png' );
		$files    = $optimize( $lossy, 'image/png', true );
		$optimize( $this->upload( 'graphic-alpha.png' ), 'image/png', false );
		$optimize( $this->upload( 'photo.jpg' ), 'image/jpeg', true );
		// Without an original, a run leaves it alone.
		$optimize( $this->upload( 'graphic-alpha.png' ), 'image/png', true, false );
		// A size the image no longer has.
		$state                     = State::get( $lossy );
		$state['files']['old.png'] = current( $state['files'] );
		update_post_meta( $lossy, State::META, $state );

		$this->assertSame( array( $lossy => $files ), BulkRepository::lossy_png_files() );

		// Files a run wouldn't take, or couldn't start from the original.
		$keys = array_keys( FileSet::for_attachment( $lossy ) );
		$this->assertGreaterThan( 3, count( $keys ) );
		file_put_contents( (string) FileSet::path_for( $keys[0] ), 'x', FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		clearstatcache();
		$this->assertSame( array( $lossy => $files - 1 ), BulkRepository::lossy_png_files(), 'Rewritten.' );
		wp_delete_file( OriginalStore::path( $keys[1] ) );
		$this->assertSame( array( $lossy => $files - 2 ), BulkRepository::lossy_png_files(), 'Its original is gone.' );
		$originals                      = State::originals( $lossy );
		$originals[ $keys[2] ]['bytes'] = Settings::get()['limits']['max_bytes'] + 1;
		State::save_originals( $lossy, $originals );
		$this->assertSame( array( $lossy => $files - 3 ), BulkRepository::lossy_png_files(), 'Over the size limit.' );
		// As an offload plugin leaves an image whose local files it removed.
		foreach ( $keys as $key ) {
			wp_delete_file( (string) FileSet::path_for( $key ) );
		}
		$this->assertSame( array(), BulkRepository::lossy_png_files(), 'No local files.' );
	}

	public function test_a_run_finishes_with_its_jobs_and_reports_counts(): void {
		$ids      = array( $this->upload( 'photo.jpg' ), $this->upload( 'graphic-alpha.png' ) );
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
		$this->assertSame( 0, $finished[2]['done'] );
		$this->assertSame( 2, $finished[2]['skipped'], 'Nothing optimized: skipped, though their jobs are done.' );
	}

	public function test_images_count_with_the_outcome_their_log_records_get(): void {
		$ids = array( $this->upload( 'photo.jpg' ), $this->upload( 'photo.jpg' ), $this->upload( 'photo.jpg' ) );
		$run = $this->start( 'selected', $ids );
		BulkService::advance( $this->admin );

		$optimized = (int) JobRepository::active_job_for( $ids[0] )['id'];
		$this->finish_job( $optimized, 'optimized' );
		$this->finish_job( JobRepository::active_job_for( $ids[1] )['id'] );
		$this->finish_job( JobRepository::active_job_for( $ids[2] )['id'], 'failed' );

		$counts = BulkRepository::counts( $run['id'] );
		$this->assertSame( array( 1, 1, 1 ), array( $counts['done'], $counts['skipped'], $counts['failed'] ) );
		foreach ( array( 'optimized', 'skipped', 'failed' ) as $n => $outcome ) {
			$this->assertSame( $outcome, Logger::for_attachment( $ids[ $n ] )[0]['outcome'] );
		}
		$finished = BulkRepository::run( $run['id'] );
		$this->assertSame( 'done', $finished['status'] );
		$this->assertSame( 1, $finished['files_done'] );
		$this->assertGreaterThan( 0, $finished['bytes_saved'] );
		// The size before of the one file optimized, the base of the saving.
		$done = array_values( array_filter( JobRepository::items( $optimized ), static fn( $i ): bool => 'done' === $i['status'] ) );
		$this->assertCount( 1, $done );
		$this->assertSame( (int) $done[0]['result']['source_bytes'], $finished['source_bytes'] );
		$this->assertSame( $finished['source_bytes'] - (int) $done[0]['result']['optimized_bytes'], $finished['bytes_saved'] );
		$this->assertSame( 0, $finished['versions_saved'] );
	}

	public function test_a_run_counts_the_versions_it_made(): void {
		// Optimized with versions off.
		$id = $this->upload( 'photo.jpg' );
		// Large enough for a WebP version to beat it.
		$this->finish_job( (int) JobService::start( $id, $this->admin )['id'], 'optimized', 70 );
		$key = (string) array_key_first( FileSet::for_attachment( $id ) );
		$this->assertArrayHasKey( $key, State::get( $id )['files'] );

		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$run    = $this->start( 'selected', array( $id ) );
		$counts = array();
		add_action(
			'open_optimizer_bulk_finished',
			static function ( $run_id, $status, $finished ) use ( &$counts ): void {
				$counts = $finished;
			},
			10,
			3
		);
		BulkService::advance( $this->admin );
		$job = (int) JobRepository::active_job_for( $id )['id'];
		$this->assertSame( array( $key ), JobRepository::job( $job )['options']['versionsOnly'] );
		$sizes = array();
		foreach ( JobRepository::items( $job ) as $item ) {
			$this->assertIsArray( JobService::claim_item( $item ) );
			$item     = (array) JobRepository::item( $item['id'] );
			$path     = (string) FileSet::path_for( $item['file_key'] );
			$versions = array();
			if ( $key === $item['file_key'] ) {
				$editor = wp_get_image_editor( $path );
				$this->assertNotWPError( $editor );
				$editor->set_quality( 20 );
				$versions['webp'] = $editor->save( $this->temp_path( 'version.webp' ), 'image/webp' )['path'];
				$sizes            = array( filesize( $path ), filesize( $versions['webp'] ) );
			}
			$report = array(
				'outcome'  => 'skipped',
				'reason'   => 'test',
				'versions' => array(
					'webp' => $versions ? array( 'outcome' => 'optimized' ) : array(
						'outcome' => 'skipped',
						'reason'  => 'not-smaller',
					),
				),
			);
			$this->assertNotWPError( JobService::record( $item, $report, null, $versions ) );
		}

		$finished = BulkRepository::run( $run['id'] );
		$this->assertSame( 'done', $finished['status'] );
		$this->assertSame( 1, $finished['versions_made'] );
		$this->assertSame( array( 0, 0, 0 ), array( $finished['files_done'], $finished['bytes_saved'], $finished['source_bytes'] ) );
		// Against the optimized file it stands in for, as it is on disk.
		$this->assertGreaterThan( 0, $sizes[0] - $sizes[1] );
		$this->assertSame( $sizes[0] - $sizes[1], $finished['versions_saved'] );
		$this->assertSame( 1, BulkRepository::counts( $run['id'] )['skipped'], 'No file optimized.' );
		$this->assertFileExists( FileSet::path_for( $key ) . '.webp' );
		$this->assertSame( 1, $counts['versions_made'], 'Passed to open_optimizer_bulk_finished.' );
		$this->assertSame( $finished['versions_saved'], $counts['versions_saved'] );
		$this->assertSame( 0, $counts['source_bytes'] );
	}

	public function test_a_version_of_a_file_optimized_in_the_run_saves_against_the_optimized_file(): void {
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$id  = $this->upload( 'photo.jpg' );
		$key = (string) array_key_first( FileSet::for_attachment( $id ) );
		$run = $this->start( 'selected', array( $id ) );
		BulkService::advance( $this->admin );
		$job   = (int) JobRepository::active_job_for( $id )['id'];
		$sizes = array();
		foreach ( JobRepository::items( $job ) as $item ) {
			$this->assertIsArray( JobService::claim_item( $item ) );
			$item     = (array) JobRepository::item( $item['id'] );
			$upload   = null;
			$versions = array();
			$report   = array(
				'outcome' => 'skipped',
				'reason'  => 'test',
			);
			if ( $key === $item['file_key'] ) {
				$path   = (string) FileSet::path_for( $key );
				$editor = wp_get_image_editor( $path );
				$this->assertNotWPError( $editor );
				// Smaller than the upload, and larger than the version.
				$editor->set_quality( 85 );
				$upload = $editor->save( $this->temp_path( 'optimized.jpg' ), 'image/jpeg' )['path'];
				$editor->set_quality( 20 );
				$versions['webp'] = $editor->save( $this->temp_path( 'version.webp' ), 'image/webp' )['path'];
				$sizes            = array( filesize( $path ), filesize( $upload ), filesize( $versions['webp'] ) );
				$report           = array(
					'outcome'  => 'optimized',
					'versions' => array( 'webp' => array( 'outcome' => 'optimized' ) ),
				);
			}
			$this->assertNotWPError( JobService::record( $item, $report, $upload, $versions ) );
		}

		list( $before, $optimized, $version ) = $sizes;
		$this->assertLessThan( $optimized, $version, 'The version is kept: smaller than the optimized file.' );
		$this->assertFileExists( FileSet::path_for( $key ) . '.webp' );
		$finished = BulkRepository::run( $run['id'] );
		$this->assertSame( 'done', $finished['status'] );
		$this->assertSame( array( 1, 1 ), array( $finished['files_done'], $finished['versions_made'] ) );
		$this->assertSame( $before, $finished['source_bytes'] );
		$this->assertSame( $before - $optimized, $finished['bytes_saved'] );
		// Against the optimized file it stands in for, not the file before.
		$this->assertSame( $optimized - $version, $finished['versions_saved'] );
	}

	public function test_pause_resume_cancel_and_take_over(): void {
		$ids = array( $this->upload( 'photo.jpg' ), $this->upload( 'photo.webp' ), $this->upload( 'graphic-alpha.png' ) );
		$run = $this->start( 'selected', $ids );

		$this->assertNull( BulkService::pause( $run['id'] ) );
		$this->assertSame( 0, BulkService::advance( $this->admin )['prepared'], 'A paused run is not advanced.' );
		$this->assertNull( BulkService::pause( $run['id'] ), 'Pausing again is allowed (it pauses jobs a first attempt missed).' );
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
		$this->assertNull( BulkService::cancel( $run['id'] ), 'Cancelling again is allowed.' );
		$this->assertSame( 'open_optimizer_run_state', BulkService::resume( $run['id'] )->get_error_code() );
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

	public function test_a_rewritten_size_loses_its_copy_and_record(): void {
		$id   = $this->upload( 'photo.jpg' );
		$meta = wp_get_attachment_metadata( $id );
		$name = (string) array_key_first( $meta['sizes'] );
		$key  = (string) FileSet::key_for( dirname( get_attached_file( $id ) ) . '/' . $meta['sizes'][ $name ]['file'] );
		$file = FileSet::file( $id, $key );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		State::record_file(
			$id,
			$key,
			array(
				'source_bytes'    => 1,
				'optimized_bytes' => 1,
				'settings_hash'   => 'x',
			)
		);
		$usage = OriginalStore::usage();

		// WordPress makes the size again at the same path, in a later request
		// than the upload (nothing remembered from it).
		unset( $meta['sizes'][ $name ] );
		wp_update_attachment_metadata( $id, $meta );
		StaleGuard::clear( null );
		Regenerator::fill_missing( $id );

		$this->assertArrayNotHasKey( $key, State::originals( $id ) );
		$this->assertArrayNotHasKey( $key, State::get( $id )['files'] );
		$this->assertFileDoesNotExist( OriginalStore::path( $key ) );
		$this->assertSame( $usage - (int) $file['bytes'], OriginalStore::usage() );
	}

	/**
	 * An uploaded image with one size backed up and recorded as optimized.
	 *
	 * @return array{0: int, 1: string, 2: string} Attachment ID, size name, file key.
	 */
	private function optimized_size(): array {
		$id   = $this->upload( 'photo.jpg' );
		$meta = wp_get_attachment_metadata( $id );
		$name = (string) array_key_first( $meta['sizes'] );
		$key  = (string) FileSet::key_for( dirname( get_attached_file( $id ) ) . '/' . $meta['sizes'][ $name ]['file'] );
		$this->assertTrue( OriginalStore::keep( $id, FileSet::file( $id, $key ) ) );
		State::record_file(
			$id,
			$key,
			array(
				'source_bytes'    => 1,
				'optimized_bytes' => 1,
				'settings_hash'   => 'x',
			)
		);
		return array( $id, $name, $key );
	}

	public function test_core_regenerating_missing_sizes_forgets_rewritten_files(): void {
		list( $id, $name, $key ) = $this->optimized_size();
		$meta                    = wp_get_attachment_metadata( $id );
		unset( $meta['sizes'][ $name ] );
		wp_update_attachment_metadata( $id, $meta );
		StaleGuard::clear( null );

		// Core's own retry path, which doesn't fire intermediate_image_sizes_advanced.
		wp_update_image_subsizes( $id );
		$this->assertArrayNotHasKey( $key, State::originals( $id, true ) );
		$this->assertArrayNotHasKey( $key, State::get( $id )['files'] );
	}

	public function test_a_copy_that_cannot_be_deleted_is_kept_stale_and_never_used(): void {
		list( $id, , $key ) = $this->optimized_size();
		$usage              = OriginalStore::usage();
		add_filter( 'wp_delete_file', '__return_empty_string' );
		$this->assertTrue( Reconciler::invalidate_file( $id, $key ) );
		remove_filter( 'wp_delete_file', '__return_empty_string' );

		$this->assertFileExists( OriginalStore::path( $key ) );
		$this->assertTrue( State::originals( $id, true )[ $key ]['stale'] );
		$this->assertArrayNotHasKey( $key, State::originals( $id ), 'Not offered for restore.' );
		$file = FileSet::file( $id, $key );
		$this->assertNull( $file['original'] );
		$this->assertSame( $file['path'], OriginalStore::source_for( $file ), 'Optimized from the current file.' );
		$this->assertSame( $usage, OriginalStore::usage(), 'Still counted while on disk.' );

		// Keeping the original again deletes it and copies the current file.
		file_put_contents( OriginalStore::path( $key ), 'older' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		$this->assertFileEquals( $file['path'], OriginalStore::path( $key ) );
		$this->assertArrayNotHasKey( 'stale', State::originals( $id )[ $key ] );
	}

	public function test_a_run_whose_images_cannot_be_listed_is_not_started(): void {
		$id     = $this->upload( 'photo.jpg' );
		$fail   = static fn( $query ) => false !== strpos( $query, 'INSERT IGNORE INTO' ) && false !== strpos( $query, 'oo_bulk_items' ) ? 'SELECT broken FROM nowhere' : $query;
		add_filter( 'query', $fail );
		$result = BulkService::start( $this->admin, 'selected', array( $id ), array() );
		remove_filter( 'query', $fail );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'open_optimizer_db_error', $result->get_error_code() );
		$this->assertNull( BulkRepository::active_run() );
		$this->assertNull( BulkRepository::last_finished() );
		$this->assertIsArray( $this->start( 'selected', array( $id ) ), 'Nothing is left blocking a new run.' );
	}

	public function test_images_made_from_original_copies_are_left_out_and_get_no_sizes(): void {
		$dir = wp_get_upload_dir()['basedir'] . '/open-optimizer-originals-' . strtolower( wp_generate_password( 8, false ) );
		add_filter( 'open_optimizer_originals_dir', static fn(): string => $dir );
		$regular = $this->upload( 'photo.jpg' );
		// An uploads scanner imported an original as an image of its own.
		$copy = OriginalStore::path( '2026/11/imported.jpg' );
		wp_mkdir_p( dirname( $copy ) );
		copy( dirname( __DIR__ ) . '/fixtures/photo.jpg', $copy );
		$imported = (int) wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Imported',
				'post_status'    => 'inherit',
			),
			$copy
		);
		$size     = (array) getimagesize( $copy );
		wp_update_attachment_metadata(
			$imported,
			array(
				'width'  => $size[0],
				'height' => $size[1],
				'file'   => FileSet::key_for( $copy ),
				'sizes'  => array(),
			)
		);

		// A folder of the same name elsewhere in uploads, in either case, isn't the originals folder.
		$namesake = array();
		foreach ( array( wp_basename( $dir ), strtoupper( wp_basename( $dir ) ) ) as $name ) {
			$namesake[] = (int) wp_insert_attachment(
				array(
					'post_mime_type' => 'image/jpeg',
					'post_title'     => 'Namesake',
					'post_status'    => 'inherit',
				),
				wp_get_upload_dir()['basedir'] . "/2026/11/$name/photo.jpg"
			);
		}

		$run = $this->start();
		$ids = wp_list_pluck( BulkRepository::items_with_status( $run['id'], 'waiting', 1000 ), 'attachment_id' );
		$this->assertContains( $regular, $ids );
		foreach ( $namesake as $id ) {
			$this->assertContains( $id, $ids );
		}
		$this->assertNotContains( $imported, $ids );
		$this->assertSame( BulkRepository::supported_count(), $run['total'], 'The estimate matches the run.' );
		BulkService::cancel( $run['id'] );

		// Added by the filter: refused before sizes are made, which would land in the originals folder.
		$only = static fn(): array => array( $imported );
		add_filter( 'open_optimizer_bulk_attachment_ids', $only );
		$run  = $this->start( 'all', array(), array( 'regenerate' => true ) );
		remove_filter( 'open_optimizer_bulk_attachment_ids', $only );
		BulkService::advance( $this->admin );
		$this->assertSame( 1, BulkRepository::counts( $run['id'] )['skipped'] );
		$this->assertSame( array( $copy ), glob( dirname( $copy ) . '/*' ) );
		$this->assertNull( JobRepository::active_job_for( $imported ) );
	}

	public function test_filtered_ids_are_deduplicated(): void {
		$id  = $this->upload( 'photo.jpg' );
		$add = static fn( $ids ) => array_merge( $ids, array( $id, (string) $id, 0 ) );
		add_filter( 'open_optimizer_bulk_attachment_ids', $add );
		$run = $this->start();
		remove_filter( 'open_optimizer_bulk_attachment_ids', $add );
		$this->assertSame( array_sum( BulkRepository::counts( $run['id'] ) ), $run['total'] );
	}

	public function test_an_advance_that_waited_for_a_pause_does_nothing(): void {
		$run   = $this->start( 'selected', array( $this->upload( 'photo.jpg' ) ) );
		$once  = false;
		$pause = static function ( $query ) use ( $run, &$once ) {
			if ( ! $once && false !== strpos( $query, 'GET_LOCK' ) ) {
				$once = true;
				BulkRepository::transition_run( $run['id'], array( 'running' ), 'paused' ); // Another request, before this one got the lock.
			}
			return $query;
		};
		add_filter( 'query', $pause );
		$result = BulkService::advance( $this->admin );
		remove_filter( 'query', $pause );
		$this->assertSame( 0, $result['prepared'] );
		$this->assertSame( 1, BulkRepository::counts( $run['id'] )['waiting'] );
	}

	public function test_recovery_links_a_job_made_before_the_request_died(): void {
		$open = $this->upload( 'photo.jpg' );
		$done = $this->upload( 'photo.webp' );
		$run  = $this->start( 'selected', array( $open, $done ) );
		$jobs = array();
		foreach ( BulkRepository::items_with_status( $run['id'], 'waiting', 2 ) as $item ) {
			BulkRepository::update_item( $item['id'], 'waiting', array( 'status' => 'preparing' ) );
			$jobs[ $item['attachment_id'] ] = (int) JobService::start( $item['attachment_id'], $this->admin, false, 'bulk', 'queued', $run['id'] )['id'];
		}
		$this->finish_job( $jobs[ $done ] ); // It even finished before the link.

		BulkService::advance( $this->admin );
		$this->assertSame( $jobs[ $open ], BulkRepository::item_for_job( $jobs[ $open ] )['job_id'] );
		$this->assertSame( 'queued', BulkRepository::item_for_job( $jobs[ $open ] )['status'], 'Not skipped as busy.' );
		$this->assertSame( 'skipped', BulkRepository::item_for_job( $jobs[ $done ] )['status'], 'Settled on linking; nothing was optimized.' );
		$this->assertGreaterThan( 0, BulkRepository::run( $run['id'] )['files_skipped'], 'Its files are counted.' );
	}

	public function test_a_busy_image_gets_no_new_sizes(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->assertIsArray( JobService::start( $id, $this->admin ) );
		add_image_size( 'oo_test', 123, 123, true );
		$run = $this->start( 'selected', array( $id ), array( 'regenerate' => true ) );

		BulkService::advance( $this->admin );
		$this->assertSame( 1, BulkRepository::counts( $run['id'] )['skipped'] );
		$this->assertArrayNotHasKey( 'oo_test', wp_get_attachment_metadata( $id )['sizes'] );
	}

	public function test_run_actions_that_miss_a_busy_job_stop_it_and_can_be_repeated(): void {
		$id  = $this->upload( 'photo.jpg' );
		$run = $this->start( 'selected', array( $id ) );
		BulkService::advance( $this->admin );
		$job  = JobRepository::active_job_for( $id );
		$name = Lock::name( $id );
		$busy = static fn( $query ) => false !== strpos( $query, 'GET_LOCK' ) && false !== strpos( $query, "'{$name}'" ) ? 'SELECT 0' : $query;

		add_filter( 'query', $busy );
		$error = BulkService::cancel( $run['id'] );
		remove_filter( 'query', $busy );
		$this->assertSame( 'open_optimizer_run_incomplete', $error->get_error_code() );
		$this->assertSame( 'cancelled', BulkRepository::run( $run['id'] )['status'] );
		$this->assertSame( 'queued', JobRepository::job( $job['id'] )['status'] );
		$this->assertSame( array(), JobService::claim( 5 )['items'], 'A job of a cancelled run is not claimed.' );

		$this->assertNull( BulkService::cancel( $run['id'] ) );
		$this->assertSame( 'cancelled', JobRepository::job( $job['id'] )['status'] );
	}

	public function test_a_job_left_with_the_old_owner_is_not_claimed_by_them(): void {
		$id  = $this->upload( 'photo.jpg' );
		$run = $this->start( 'selected', array( $id ) );
		BulkService::advance( $this->admin );
		BulkRepository::reassign_run( $run['id'], self::factory()->user->create( array( 'role' => 'administrator' ) ) ); // Its job wasn't moved.
		$this->assertSame( array(), JobService::claim( 5 )['items'] );
	}

	public function test_advance_keeps_images_waiting_while_restore_is_running(): void {
		$id = $this->upload( 'photo.jpg' );
		add_image_size( 'oo_test', 123, 123, true );
		$run = $this->start( 'selected', array( $id ), array( 'regenerate' => true ) );

		set_transient( RestoreAll::RUNNING, 1, MINUTE_IN_SECONDS );
		try {
			$result = BulkService::advance( $this->admin );
		} finally {
			delete_transient( RestoreAll::RUNNING );
		}

		$this->assertSame(
			array(
				'prepared' => 0,
				'waiting'  => 1,
			),
			$result
		);
		$counts = BulkRepository::counts( $run['id'] );
		$this->assertSame( 1, $counts['waiting'], 'Not permanently skipped during restore.' );
		$this->assertSame( 0, $counts['skipped'] );
		$this->assertNull( JobRepository::active_job_for( $id ) );
		$this->assertArrayNotHasKey( 'oo_test', wp_get_attachment_metadata( $id )['sizes'], 'No sizes generated during restore.' );

		BulkService::advance( $this->admin );
		$this->assertSame( 1, BulkRepository::counts( $run['id'] )['queued'] );
		$this->assertNotNull( JobRepository::active_job_for( $id ) );
	}
}
