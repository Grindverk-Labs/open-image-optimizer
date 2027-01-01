<?php
/**
 * Log records: what is logged, who sees it, deleting and pruning.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Log\LogRepository;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Log\LogRepository
 * @covers \OpenOptimizer\Log\Logger
 */
class LogTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * Administrator.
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

	/**
	 * Inserts a log record.
	 *
	 * @param array<string, mixed> $fields Columns to set.
	 * @return int Record ID.
	 */
	private function record( array $fields ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			JobRepository::table( 'opimop_log' ),
			$fields + array(
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'attachment_id' => 1,
				'user_id'       => $this->admin,
				'outcome'       => 'optimized',
				'settings'      => '{}',
				'files'         => '[]',
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * IDs a viewer sees.
	 *
	 * @param int                  $viewer  User ID.
	 * @param bool                 $all     May view all.
	 * @param array<string, mixed> $filters Filters.
	 * @return int[]
	 */
	private function seen( int $viewer, bool $all, array $filters = array() ): array {
		return array_column( LogRepository::query( $viewer, $all, $filters, 1, 100 )['rows'], 'id' );
	}

	/**
	 * Turns automatic optimization on.
	 */
	private function automatic(): void {
		Settings::update(
			array_merge(
				Settings::get(),
				array(
					'setup_complete' => true,
					'automatic'      => true,
				)
			)
		);
	}

	public function test_visibility_follows_the_owner_and_takeovers(): void {
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$own     = $this->record( array( 'user_id' => $author ) );
		$taken   = $this->record(
			array(
				'user_id'         => $this->admin,
				'taken_over_from' => $author,
			)
		);
		$admins  = $this->record( array() );
		$unowned = $this->record( array( 'user_id' => 0 ) );

		$this->assertSame( array( $taken, $own ), $this->seen( $author, false ) );
		$this->assertSame( array( $taken, $own ), $this->seen( $author, false, array( 'user' => $this->admin ) ), 'A user filter does not widen what they see.' );
		$this->assertSame( array( $unowned, $admins, $taken, $own ), $this->seen( $this->admin, true ) );
		$this->assertSame( array( $taken, $own ), $this->seen( $this->admin, true, array( 'user' => $author ) ) );
		$this->assertSame( array(), $this->seen( 0, false ), 'Viewer 0 without view-all fails closed.' );
	}

	public function test_filters_and_pages(): void {
		$failed = $this->record(
			array(
				'outcome'       => 'failed',
				'attachment_id' => 7,
			)
		);
		$in_run = $this->record( array( 'run_id' => 3 ) );
		$this->record( array() );

		$this->assertSame( array( $failed ), $this->seen( $this->admin, true, array( 'outcome' => 'failed' ) ) );
		$this->assertSame( array( $failed ), $this->seen( $this->admin, true, array( 'attachment' => 7 ) ) );
		$this->assertSame( array( $in_run ), $this->seen( $this->admin, true, array( 'run' => 3 ) ) );
		$this->assertCount( 3, $this->seen( $this->admin, true, array( 'outcome' => 'bogus' ) ), 'An unknown outcome is ignored.' );

		$page = LogRepository::query( $this->admin, true, array(), 2, 2 );
		$this->assertSame( 3, $page['total'] );
		$this->assertSame( array( $failed ), array_column( $page['rows'], 'id' ) );
		$this->assertIsInt( $page['rows'][0]['attachment_id'] );
	}

	public function test_prune_by_age_then_count_in_batches(): void {
		global $wpdb;
		$old = gmdate( 'Y-m-d H:i:s', time() - 91 * DAY_IN_SECONDS );
		$this->record( array( 'created_at' => $old ) );
		$table = JobRepository::table( 'opimop_log' );
		// 1,200 recent rows, more than one delete batch.
		$values = implode( ',', array_fill( 0, 1200, $wpdb->prepare( "(%s, 1, %d, 'optimized', '{}', '[]')", gmdate( 'Y-m-d H:i:s' ), $this->admin ) ) );
		$wpdb->query( "INSERT INTO {$table} (created_at, attachment_id, user_id, outcome, settings, files) VALUES {$values}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$newest = $this->record( array() );
		$pruned = 0;
		add_action(
			'open_optimizer_logs_pruned',
			static function ( $deleted ) use ( &$pruned ): void {
				$pruned = $deleted;
			}
		);

		$this->assertSame( 1, LogRepository::prune( 90, 5000 ), 'Only the old row.' );
		$this->assertSame( 1101, LogRepository::prune( 90, 100 ) );
		$this->assertSame( 1101, $pruned );
		$left = LogRepository::query( $this->admin, true, array(), 1, 200 );
		$this->assertSame( 100, $left['total'] );
		$this->assertSame( $newest, $left['rows'][0]['id'], 'The newest are kept.' );
		$this->assertSame( 0, LogRepository::prune( 90, 100 ) );
	}

	public function test_delete_all(): void {
		$this->record( array() );
		$this->record( array() );
		$this->assertSame( 2, LogRepository::delete_all() );
		$this->assertSame( 0, LogRepository::query( $this->admin, true, array(), 1, 10 )['total'] );
	}

	public function test_an_animated_upload_is_logged_as_skipped(): void {
		$this->automatic();
		$id  = $this->upload( 'gen/animated.webp' );
		$log = Logger::for_attachment( $id );
		$this->assertCount( 1, $log );
		$this->assertSame( 'skipped', $log[0]['outcome'] );
		$this->assertSame( 'animated', $log[0]['reason'] );
		$this->assertSame( 'animated', $log[0]['files'][0]['reason'] );
		$this->assertSame( filesize( get_attached_file( $id ) ), $log[0]['files'][0]['source_bytes'], 'Its size is kept.' );
		$this->assertNull( JobRepository::active_job_for( $id ), 'Its job finished at once.' );

		// Optimizing it by hand still says so at once, without a job.
		$this->assertSame( 'open_optimizer_nothing_to_do', JobService::start( $id, $this->admin )->get_error_code() );
	}

	public function test_already_optimized_ineligible_files_are_not_logged_again(): void {
		$id = $this->upload( 'photo.jpg' );
		add_filter(
			'open_optimizer_settings',
			static function ( $settings ) {
				$settings['limits']['max_megapixels'] = 0.01; // Every file is now over the limit.
				return $settings;
			}
		);
		$files = FileSet::for_attachment( $id );
		$keys  = array_keys( $files );
		State::record_file(
			$id,
			$keys[0],
			array(
				'source_bytes'    => 1,
				'optimized_bytes' => 1,
				'optimized_sha1'  => $files[ $keys[0] ]['fingerprint'],
				'settings_hash'   => 'x',
			)
		);

		$job   = JobService::start( $id, $this->admin, false, 'upload' );
		$items = JobRepository::items( $job['id'] );
		$this->assertNotContains( $keys[0], array_column( $items, 'file_key' ) );
		$this->assertSame( array( 'skipped' ), array_values( array_unique( array_column( $items, 'status' ) ) ) );
	}

	public function test_a_bulk_image_deleted_while_waiting_is_logged_with_its_run(): void {
		$keep = $this->upload( 'photo.jpg' );
		$gone = $this->upload( 'photo.webp' );
		$run  = BulkService::start( $this->admin, 'selected', array( $keep, $gone ), array() );

		wp_delete_attachment( $gone, true );
		$log = Logger::for_attachment( $gone );
		$this->assertCount( 1, $log );
		$this->assertSame( array( 'skipped', 'deleted', $run['id'], $this->admin ), array( $log[0]['outcome'], $log[0]['reason'], $log[0]['run_id'], $log[0]['user_id'] ) );
		$this->assertSame( 'photo', preg_replace( '/-\d+$/', '', pathinfo( $log[0]['files'][0]['key'], PATHINFO_FILENAME ) ), 'Its file is named.' );

		BulkService::advance( $this->admin );
		$job = JobRepository::active_job_for( $keep );
		$this->assertSame( $run['id'], $job['run_id'] );
		JobService::cancel( $job['id'] );
		$this->assertSame( $run['id'], Logger::for_attachment( $keep )[0]['run_id'], 'Job records carry the run.' );
		$this->assertSame( 1, BulkRepository::counts( $run['id'] )['skipped'] );
	}

	public function test_every_image_a_run_skips_without_a_job_is_logged_with_why(): void {
		$current = $this->upload( 'photo.jpg' );
		$busy    = $this->upload( 'photo.webp' );
		$hash    = JobService::settings_hash( JobService::worker_options( false ), 'image/jpeg' );
		foreach ( FileSet::for_attachment( $current ) as $file ) {
			$this->assertTrue( OriginalStore::keep( $current, $file ) );
			State::record_file(
				$current,
				$file['key'],
				array(
					'source_bytes'    => $file['bytes'],
					'optimized_bytes' => $file['bytes'],
					'optimized_sha1'  => $file['fingerprint'],
					'settings_hash'   => $hash,
				)
			);
		}
		$manual = JobService::start( $busy, $this->admin );
		$run    = BulkService::start( $this->admin, 'selected', array( $current, $busy ), array() );
		BulkService::advance( $this->admin );

		$this->assertSame( 2, BulkRepository::counts( $run['id'] )['skipped'] );
		foreach ( array(
			$current => 'nothing-to-do',
			$busy    => 'busy',
		) as $id => $reason ) {
			$log = array_values( array_filter( Logger::for_attachment( $id ), static fn( $row ) => $row['run_id'] === $run['id'] ) );
			$this->assertCount( 1, $log, "Image {$id}." );
			$this->assertSame( array( 'skipped', $reason, $this->admin ), array( $log[0]['outcome'], $log[0]['reason'], $log[0]['user_id'] ) );
		}
		$this->assertNotNull( JobRepository::job( $manual['id'] ), 'The other job is left alone.' );
	}

	public function test_a_taken_over_run_logs_its_skips_for_both_owners(): void {
		$first  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$busy   = $this->upload( 'photo.jpg' );
		$manual = JobService::start( $busy, $this->admin );
		$run    = BulkService::start( $first, 'selected', array( $busy ), array() );
		BulkRepository::reassign_run( $run['id'], $this->admin );
		BulkService::advance( $this->admin );

		$log = array_values( array_filter( Logger::for_attachment( $busy ), static fn( $row ) => $row['run_id'] === $run['id'] ) );
		$this->assertCount( 1, $log );
		$this->assertSame( array( 'busy', $this->admin, $first ), array( $log[0]['reason'], $log[0]['user_id'], $log[0]['taken_over_from'] ) );
		$this->assertSame( array( $log[0]['id'] ), $this->seen( $first, false ), 'The first owner still sees it.' );
		$this->assertNotNull( JobRepository::job( $manual['id'] ) );
	}

	public function test_a_deleted_image_with_an_unlinked_job_is_logged_once_and_counted(): void {
		$id   = $this->upload( 'photo.jpg' );
		$run  = BulkService::start( $this->admin, 'selected', array( $id ), array() );
		$item = BulkRepository::items_with_status( $run['id'], 'waiting', 1 )[0];
		BulkRepository::update_item( $item['id'], 'waiting', array( 'status' => 'preparing' ) );
		$this->assertIsArray( JobService::start( $id, $this->admin, false, 'bulk', 'queued', $run['id'] ) ); // The request died before linking it.

		wp_delete_attachment( $id, true );
		$log = Logger::for_attachment( $id );
		$this->assertCount( 1, $log, 'Only the job logs it.' );
		$this->assertSame( $run['id'], $log[0]['run_id'] );
		$this->assertSame( 0, BulkRepository::counts( $run['id'] )['preparing'] );
		$finished = BulkRepository::run( $run['id'] );
		$this->assertSame( 'done', $finished['status'] );
		$this->assertGreaterThan( 0, $finished['files_skipped'], 'Its files count towards the run.' );
	}
}
