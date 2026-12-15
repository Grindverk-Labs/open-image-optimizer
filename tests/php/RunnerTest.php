<?php
/**
 * Runner loading, admin bar node and Heartbeat tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\QueuePage;
use OpenOptimizer\Admin\Runner;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Plugin;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Admin\Runner
 */
class RunnerTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
		tear_down as uploads_tear_down;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		set_current_screen( 'dashboard' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		wp_dequeue_script( Runner::HANDLE );
		$this->uploads_tear_down();
	}

	/**
	 * Confirms setup.
	 */
	private function complete_setup(): void {
		Settings::update( array_merge( Settings::get(), array( 'setup_complete' => true ) ) );
	}

	public function test_the_runner_loads_for_users_who_may_optimize(): void {
		$this->assertTrue( Runner::applies(), 'Manual jobs need a runner before setup too.' );

		Runner::enqueue();
		$this->assertTrue( wp_script_is( Runner::HANDLE ) );
		$this->assertStringContainsString( 'window.openOptimizerRunner', (string) wp_scripts()->get_inline_script_data( Runner::HANDLE, 'before' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( Runner::applies() );
		set_current_screen( 'front' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertFalse( Runner::applies(), 'Not on the front end.' );
	}

	public function test_config_names_the_lock_and_channel_per_site_and_user(): void {
		$this->complete_setup();
		$config = Runner::config();
		$this->assertSame( 'open-optimizer-' . get_current_blog_id() . '-' . get_current_user_id() . '-p' . Plugin::REST_PROTOCOL . '-runner', $config['lockName'] );
		$this->assertSame( 'open-optimizer-' . get_current_blog_id() . '-' . get_current_user_id() . '-p' . Plugin::REST_PROTOCOL, $config['channel'] );
		$this->assertFalse( $config['canManage'] );
		$this->assertSame( rest_url(), $config['restRoot'] );
		$this->assertArrayHasKey( 'workerUrl', $config );
		$this->assertSame( admin_url( 'upload.php?page=' . QueuePage::PAGE ), $config['queueUrl'] );
		$this->assertSame( array( 'claimable', 'active', 'paused', 'bulkWaiting', 'progress' ), array_keys( $config['initial'] ) );
		$this->assertSame( 0, array_sum( array_diff_key( $config['initial'], array( 'progress' => 1 ) ) ) );
		$this->assertSame( 0, $config['initial']['progress']['batch']['total'] );
	}

	public function test_heartbeat_reports_the_users_queue_when_asked(): void {
		$this->complete_setup();
		$id  = $this->upload( 'photo.jpg' ); // Queued automatically.
		$job = JobRepository::active_job_for( $id );
		$this->assertSame( 'upload', $job['type'] );
		JobService::pause( $job['id'] );

		$this->assertSame( array(), Runner::heartbeat( array(), array() ), 'Only when the runner asks.' );
		$summary = Runner::heartbeat( array(), array( 'open_optimizer' => 1 ) )['open_optimizer'];
		$this->assertSame( 1, $summary['active'] );
		$this->assertSame( 1, $summary['paused'] );
		$this->assertSame( 0, $summary['claimable'], 'Paused jobs are not claimable.' );
	}

	public function test_summary_counts_unowned_jobs_for_managers(): void {
		$author = get_current_user_id();
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$mine   = JobService::start( $this->upload( 'photo.jpg' ), $author );
		$nobody = JobService::start( $this->upload( 'photo.jpg' ), 0 );
		$this->assertIsArray( $mine );
		$this->assertIsArray( $nobody );
		JobService::pause( $nobody['id'] );

		$this->assertSame( 1, Runner::summary( $author )['active'] );
		$this->assertSame( 0, Runner::summary( $author )['paused'] );
		$this->assertSame(
			array(
				'claimable'   => 0, // Paused.
				'active'      => 1,
				'paused'      => 1,
				'bulkWaiting' => 0,
			),
			array_diff_key( Runner::summary( $admin ), array( 'progress' => 1 ) ),
			'An administrator\'s runner works on unowned jobs.'
		);
	}

	public function test_the_progress_notice_is_printed_on_the_media_pages_only(): void {
		foreach ( array( 'upload', 'media' ) as $screen ) {
			set_current_screen( $screen );
			ob_start();
			Runner::progress_notice();
			$this->assertStringContainsString( 'class="notice notice-info open-optimizer-progress"', (string) ob_get_clean(), $screen );
		}
		foreach ( array( 'dashboard', 'media_page_open-optimizer-queue', 'attachment' ) as $screen ) {
			set_current_screen( $screen );
			ob_start();
			Runner::progress_notice();
			$this->assertSame( '', ob_get_clean(), $screen );
		}

		set_current_screen( 'upload' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ob_start();
		Runner::progress_notice();
		$this->assertSame( '', ob_get_clean(), 'Not for users without the runner.' );
	}

	public function test_admin_bar_node(): void {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$bar = new \WP_Admin_Bar();
		Runner::admin_bar( $bar );
		$node = $bar->get_node( Runner::NODE );
		$this->assertSame( 'top-secondary', $node->parent );
		$this->assertStringContainsString( 'is-hidden', $node->meta['class'] );
	}
}
