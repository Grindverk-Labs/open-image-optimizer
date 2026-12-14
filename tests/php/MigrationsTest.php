<?php
/**
 * Migration step tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\Diagnostics;
use OpenOptimizer\Admin\MediaIntegration;
use OpenOptimizer\Admin\Runner;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Install\Migrations;
use OpenOptimizer\Install\Uninstaller;
use OpenOptimizer\Log\Retention;
use OpenOptimizer\Media\State;
use OpenOptimizer\Plugin;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Install\Migrations
 * @covers \OpenOptimizer\Install\Installer
 */
class MigrationsTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
		tear_down as uploads_tear_down;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
	}

	public function tear_down(): void {
		$this->uploads_tear_down();
	}

	/**
	 * Stores a schema version, as a release would have left it.
	 *
	 * @param int $version Schema version.
	 */
	private function stored( int $version ): void {
		update_option( Installer::SCHEMA_OPTION, $version, true );
	}

	/**
	 * A plugin REST request, optionally from a page built for a REST protocol.
	 *
	 * @param string|null $protocol The page's protocol, or null for no header.
	 */
	private function settings_request( ?string $protocol = null ): \WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'GET', '/open-optimizer/v1/settings' );
		if ( null !== $protocol ) {
			$request->set_header( 'X-Open-Optimizer-Protocol', $protocol );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_a_new_site_starts_at_the_current_schema_autoloaded(): void {
		global $wpdb;
		delete_option( Installer::SCHEMA_OPTION );

		Installer::install();

		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Installer::SCHEMA_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'on', 'yes' ), 'Checked on every request, so it costs no query.' );
		$this->assertFalse( Migrations::paused() );
	}

	public function test_activating_over_data_from_another_release_keeps_its_version(): void {
		foreach ( array( Migrations::OLDEST - 1, Installer::SCHEMA_VERSION + 1 ) as $version ) {
			$this->stored( $version );
			Installer::activate();
			$this->assertSame( $version, Migrations::stored(), 'Storing the current version would mark the data converted.' );
			$this->assertTrue( Migrations::paused() );
		}
	}

	public function test_steps_run_in_order_and_store_each_version(): void {
		$this->stored( Installer::SCHEMA_VERSION );
		$ran   = array();
		$steps = array(
			Installer::SCHEMA_VERSION + 2 => static function () use ( &$ran ) {
				$ran[] = 'second';
				return true;
			},
			Installer::SCHEMA_VERSION + 1 => static function () use ( &$ran ) {
				$ran[] = 'first';
				return true;
			},
		);

		Migrations::run( $steps );

		$this->assertSame( array( 'first', 'second' ), $ran );
		$this->assertSame( Installer::SCHEMA_VERSION + 2, Migrations::stored() );
		$this->assertFalse( get_option( Migrations::OPTION ), 'Progress goes when the steps are done.' );

		Migrations::run( $steps );
		$this->assertCount( 2, $ran, 'A site that is up to date runs nothing.' );
	}

	public function test_a_step_resumes_from_its_cursor_in_later_requests(): void {
		$this->stored( Installer::SCHEMA_VERSION );
		$cursors = array();
		$steps   = array(
			Installer::SCHEMA_VERSION + 1 => static function ( $cursor ) use ( &$cursors ) {
				$cursors[] = $cursor;
				return 2 === $cursor ? true : (int) $cursor + 1;
			},
		);

		// No time budget: one batch per request.
		Migrations::run( $steps, 0.0 );
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored(), 'The version moves only when the step is done.' );
		Migrations::run( $steps, 0.0 );
		Migrations::run( $steps, 0.0 );

		$this->assertSame( array( null, 1, 2 ), $cursors );
		$this->assertSame( Installer::SCHEMA_VERSION + 1, Migrations::stored() );
	}

	public function test_a_failing_step_is_recorded_and_tried_again(): void {
		$this->stored( Installer::SCHEMA_VERSION );
		$calls = 0;
		$steps = array(
			Installer::SCHEMA_VERSION + 1 => static function () use ( &$calls ) {
				++$calls;
				if ( 1 === $calls ) {
					throw new \RuntimeException( 'Table is locked.' );
				}
				return true;
			},
		);

		Migrations::run( $steps );
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->assertSame( 'Table is locked.', Migrations::last_error() );

		Migrations::run( $steps );
		$this->assertSame( Installer::SCHEMA_VERSION + 1, Migrations::stored() );
		$this->assertSame( '', Migrations::last_error() );
	}

	public function test_plugin_routes_wait_while_the_data_is_from_another_release(): void {
		foreach ( array( Migrations::OLDEST - 1, Installer::SCHEMA_VERSION + 1 ) as $version ) {
			$this->stored( $version );
			$response = $this->settings_request();
			$this->assertSame( 503, $response->get_status() );
			$this->assertSame( 'open_optimizer_updating', $response->get_data()['code'] );
		}

		$core = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/types' ) );
		$this->assertSame( 200, $core->get_status(), 'Other routes are not paused.' );

		$this->stored( Installer::SCHEMA_VERSION );
		$this->assertSame( 200, $this->settings_request()->get_status() );
	}

	public function test_a_page_built_for_another_protocol_is_told_to_reload(): void {
		$response = $this->settings_request( (string) ( Plugin::REST_PROTOCOL - 1 ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'open_optimizer_updated', $response->get_data()['code'] );

		$this->assertSame( 200, $this->settings_request( (string) Plugin::REST_PROTOCOL )->get_status() );
		$this->assertSame( 200, $this->settings_request()->get_status(), 'Requests without the header (beacons) pass.' );
	}

	public function test_uploads_wait_during_the_pause_and_are_queued_after_it(): void {
		Settings::update(
			array(
				'setup_complete' => true,
				'automatic'      => true,
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->stored( Installer::SCHEMA_VERSION + 1 );

		$during = $this->upload( 'photo.jpg' );
		$this->assertNull( JobRepository::active_job_for( $during ), 'Not queued while paused.' );
		// Begun shortly before the pause and finished during it; and one from
		// long before, which is left alone.
		$before = $this->upload( 'photo.jpg' );
		$older  = $this->upload( 'photo.jpg' );
		$this->dated( $before, time() - 30 * MINUTE_IN_SECONDS );
		$this->dated( $older, time() - 2 * HOUR_IN_SECONDS );

		// The steps finish (one injected), then the code's version is stored again.
		$this->stored( Installer::SCHEMA_VERSION );
		Migrations::run( array( Installer::SCHEMA_VERSION + 1 => static fn() => true ) );
		$this->stored( Installer::SCHEMA_VERSION );
		$this->assertFalse( get_option( Migrations::OPTION ) );
		$this->assertNotFalse( wp_next_scheduled( Migrations::CATCH_UP_HOOK ), 'Queued from WP-Cron, a batch at a time.' );
		$this->assertNull( JobRepository::active_job_for( $during ), 'Not while the steps hold their lock.' );

		Migrations::catch_up();

		$this->assertNotNull( JobRepository::active_job_for( $during ) );
		$this->assertNotNull( JobRepository::active_job_for( $before ) );
		$this->assertNull( JobRepository::active_job_for( $older ) );
		$this->assertFalse( get_option( Migrations::CATCH_UP ), 'Done: the batch wasn\'t full.' );
	}

	public function test_the_catch_up_waits_while_paused_again(): void {
		$pending = array(
			'since' => time() - HOUR_IN_SECONDS,
			'after' => 0,
		);
		update_option( Migrations::CATCH_UP, $pending, false );
		$this->stored( Installer::SCHEMA_VERSION + 1 );

		Migrations::catch_up();

		$this->assertSame( $pending, get_option( Migrations::CATCH_UP ) );
	}

	public function test_the_last_version_is_stored_after_the_tables_get_their_shape(): void {
		$this->stored( Installer::SCHEMA_VERSION );
		$calls = 0;
		$steps = array(
			Installer::SCHEMA_VERSION + 1 => static function () use ( &$calls ) {
				++$calls;
				return true;
			},
		);
		// The request ends while the tables get their shape.
		$end = static function (): array {
			throw new \RuntimeException( 'Request ended.' );
		};
		add_filter( 'dbdelta_create_queries', $end );
		try {
			Migrations::run( $steps );
			$this->fail( 'The request should have ended.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Request ended.', $e->getMessage() );
		} finally {
			remove_filter( 'dbdelta_create_queries', $end );
		}
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored(), 'Stored, the tables would never get their shape.' );

		Migrations::run( $steps );
		$this->assertSame( Installer::SCHEMA_VERSION + 1, Migrations::stored() );
		$this->assertSame( 2, $calls, 'The last step runs again.' );
	}

	public function test_rest_callers_get_no_error_details(): void {
		if ( Installer::SCHEMA_VERSION === Migrations::OLDEST ) {
			$this->markTestSkipped( 'No schema to be behind on until the first step.' );
		}
		$this->stored( Installer::SCHEMA_VERSION - 1 );
		update_option(
			Migrations::OPTION,
			array(
				'step'       => Installer::SCHEMA_VERSION,
				'cursor'     => null,
				'started_at' => time(),
				'last_error' => 'Table wp_example is locked.',
			),
			false
		);
		$this->assertStringContainsString( 'wp_example', Migrations::message(), 'Managers see it in the notice.' );
		// The gate itself: a dispatched request would run the steps first.
		$answer = Migrations::gate( null, rest_get_server(), new WP_REST_Request( 'GET', '/open-optimizer/v1/settings' ) );
		$this->assertInstanceOf( \WP_Error::class, $answer );
		$this->assertSame( 503, $answer->get_error_data()['status'] );
		$this->assertStringNotContainsString( 'wp_example', $answer->get_error_message() );
	}

	public function test_admin_pages_cron_and_site_health_leave_the_data_alone_while_paused(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'upload' );
		$id  = $this->upload( 'photo.jpg' );
		$log = JobRepository::table( 'oo_log' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A log record from three days ago.
			$log,
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ),
				'attachment_id' => $id,
				'user_id'       => 1,
				'outcome'       => 'optimized',
				'settings'      => '{}',
				'files'         => '[]',
			)
		);
		$settings                              = Settings::get();
		$settings['log_retention']['max_days'] = 1;
		Settings::update( $settings );
		$logs = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$log}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.

		$this->stored( Installer::SCHEMA_VERSION + 1 );

		$this->assertFalse( Runner::applies() );
		$this->assertSame( array(), Runner::heartbeat( array(), array( 'open_optimizer' => true ) ), 'A page opened before gets no summary.' );
		$this->assertStringNotContainsString( 'data-status', MediaIntegration::container( $id, 'column' ), 'The panel asks; the REST gate answers.' );
		$this->assertSame( array( 'version' ), array_keys( Diagnostics::fields() ) );
		Retention::prune();
		$this->assertSame( 1, $logs() );

		$this->stored( Installer::SCHEMA_VERSION );

		$this->assertTrue( Runner::applies() );
		$this->assertArrayHasKey( 'open_optimizer', Runner::heartbeat( array(), array( 'open_optimizer' => true ) ) );
		$this->assertStringContainsString( 'data-status', MediaIntegration::container( $id, 'column' ) );
		$this->assertGreaterThan( 1, count( Diagnostics::fields() ) );
		Retention::prune();
		$this->assertSame( 0, $logs() );
	}

	/**
	 * Sets when an attachment was added.
	 *
	 * @param int $id   Attachment ID.
	 * @param int $time Unix time.
	 */
	private function dated( int $id, int $time ): void {
		wp_update_post(
			array(
				'ID'            => $id,
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $time ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $time ),
			)
		);
	}

	/**
	 * The hash a 0.9.9 job stored with the current settings, mode `whitelist`.
	 *
	 * @param bool $png_lossy Lossy PNG.
	 */
	private function whitelist_hash( bool $png_lossy ): string {
		$options                     = JobService::worker_options( $png_lossy );
		$options['metadata']['mode'] = 'whitelist';
		return JobService::settings_hash( $options );
	}

	public function test_step_9_renames_whitelist_to_keep_list_everywhere_the_code_reads_it(): void {
		global $wpdb;
		Settings::update( array( 'quality' => array( 'jpeg' => 75 ) ) );
		$stored                     = get_option( Settings::OPTION );
		$stored['metadata']['mode'] = 'whitelist';
		update_option( Settings::OPTION, $stored );
		$lossless = $this->whitelist_hash( false );
		$lossy    = $this->whitelist_hash( true );

		$id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		update_post_meta(
			$id,
			State::META,
			array(
				'files'       => array(
					'full'      => array( 'settings_hash' => $lossless ),
					'medium'    => array( 'settings_hash' => $lossy ),
					'thumbnail' => array( 'settings_hash' => 'other-settings' ),
				),
				'copies'      => array(),
				'declined'    => array( 'full' => array( 'webp' => array( 'settings_hash' => $lossless ) ) ),
				'last_job_id' => 3,
			)
		);
		$old_options = (string) wp_json_encode( array_replace_recursive( JobService::worker_options(), array( 'metadata' => array( 'mode' => 'whitelist' ) ) ) );
		$now         = current_time( 'mysql', true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			JobRepository::table( 'oo_jobs' ),
			array(
				'type'       => 'manual',
				'priority'   => 1,
				'owner_id'   => 1,
				'options'    => $old_options,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$job = (int) $wpdb->insert_id;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			JobRepository::table( 'oo_log' ),
			array(
				'created_at'    => $now,
				'attachment_id' => $id,
				'user_id'       => 1,
				'outcome'       => 'done',
				'settings'      => $old_options,
			)
		);
		$log = (int) $wpdb->insert_id;
		$this->stored( 8 );

		// One batch per request, then once more over finished data.
		$requests = 0;
		while ( Migrations::paused() && ++$requests < 20 ) {
			Migrations::run( null, 0.0 );
		}
		$this->assertSame( 9, Migrations::stored() );
		$this->stored( 8 );
		Migrations::run();
		$this->assertSame( 9, Migrations::stored() );

		$this->assertSame( 'keep-list', get_option( Settings::OPTION )['metadata']['mode'] );
		$this->assertSame( 75, Settings::get()['quality']['jpeg'], 'Other settings are kept.' );
		$state = State::get( $id );
		$this->assertSame( JobService::settings_hash( JobService::worker_options( false ) ), $state['files']['full']['settings_hash'], 'Files optimized with the current settings stay current.' );
		$this->assertSame( JobService::settings_hash( JobService::worker_options( true ) ), $state['files']['medium']['settings_hash'] );
		$this->assertSame( 'other-settings', $state['files']['thumbnail']['settings_hash'], 'Other settings optimize again in either release.' );
		$this->assertSame( $state['files']['full']['settings_hash'], $state['declined']['full']['webp']['settings_hash'] );
		$this->assertSame( 'keep-list', JobRepository::job( $job )['options']['metadata']['mode'] );
		$settings = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT settings FROM ' . JobRepository::table( 'oo_log' ) . ' WHERE id = %d', $log ) ), true ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( 'keep-list', $settings['metadata']['mode'] );
	}

	public function test_step_9_reads_a_batch_again_when_the_read_fails(): void {
		global $wpdb;
		$jobs     = JobRepository::table( 'oo_jobs' );
		$reads    = array(
			'image records' => "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta}",
			'jobs'          => "SELECT id FROM {$jobs} WHERE",
		);
		$suppress = $wpdb->suppress_errors( true );
		foreach ( $reads as $what => $read ) {
			Settings::update( array( 'quality' => array( 'jpeg' => 75 ) ) );
			$stored                     = get_option( Settings::OPTION );
			$stored['metadata']['mode'] = 'whitelist';
			update_option( Settings::OPTION, $stored );
			$id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
			update_post_meta( $id, State::META, array( 'files' => array( 'full' => array( 'settings_hash' => $this->whitelist_hash( false ) ) ) ) );
			$now = current_time( 'mysql', true );
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$jobs,
				array(
					'type'       => 'manual',
					'priority'   => 1,
					'owner_id'   => 1,
					'options'    => '{"metadata":{"mode":"whitelist"}}',
					'created_at' => $now,
					'updated_at' => $now,
				)
			);
			$job = (int) $wpdb->insert_id;
			$this->stored( 8 );

			// The read fails once: the step stops there and keeps its place.
			$fail = static fn( string $query ): string => 0 === strpos( $query, $read ) ? str_replace( 'SELECT ', 'SELECT no_such_column, ', $query ) : $query;
			add_filter( 'query', $fail );
			Migrations::run();
			remove_filter( 'query', $fail );
			$this->assertSame( 8, Migrations::stored(), $what );
			$this->assertStringContainsString( 'no_such_column', Migrations::last_error(), $what );

			Migrations::run();

			$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored(), $what );
			$this->assertNotSame( $this->whitelist_hash( false ), State::get( $id )['files']['full']['settings_hash'], $what );
			$this->assertStringContainsString( '"keep-list"', (string) $wpdb->get_var( $wpdb->prepare( "SELECT options FROM {$jobs} WHERE id = %d", $job ) ), $what ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		}
		$wpdb->suppress_errors( $suppress );
	}

	public function test_step_9_saves_again_when_a_write_fails(): void {
		global $wpdb;
		$writes   = array(
			'settings'     => array( "UPDATE `{$wpdb->options}`", "'" . Settings::OPTION . "'" ),
			'image record' => array( "UPDATE `{$wpdb->postmeta}`", "'" . State::META . "'" ),
		);
		$suppress = $wpdb->suppress_errors( true );
		foreach ( $writes as $what => list( $start, $key ) ) {
			Settings::update( array( 'quality' => array( 'jpeg' => 75 ) ) );
			$stored                     = get_option( Settings::OPTION );
			$stored['metadata']['mode'] = 'whitelist';
			update_option( Settings::OPTION, $stored );
			$id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
			update_post_meta( $id, State::META, array( 'files' => array( 'full' => array( 'settings_hash' => $this->whitelist_hash( false ) ) ) ) );
			$this->stored( 8 );

			// The write fails once: the step stops there and keeps its place.
			$fail = static fn( string $query ): string => 0 === strpos( $query, $start ) && false !== strpos( $query, $key ) ? preg_replace( '/ SET /', ' SET no_such_column = 1, ', $query, 1 ) : $query;
			add_filter( 'query', $fail );
			Migrations::run();
			remove_filter( 'query', $fail );
			$this->assertSame( 8, Migrations::stored(), $what );
			$this->assertStringContainsString( 'no_such_column', Migrations::last_error(), $what );

			Migrations::run();

			$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored(), $what );
			$this->assertSame( 'keep-list', get_option( Settings::OPTION )['metadata']['mode'], $what );
			$this->assertNotSame( $this->whitelist_hash( false ), State::get( $id )['files']['full']['settings_hash'], $what );
		}
		$wpdb->suppress_errors( $suppress );
	}

	public function test_step_9_leaves_hashes_alone_for_the_other_modes(): void {
		Settings::update( array( 'metadata' => array( 'mode' => 'strip' ) ) );
		$id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		update_post_meta( $id, State::META, array( 'files' => array( 'full' => array( 'settings_hash' => $this->whitelist_hash( false ) ) ) ) );
		$this->stored( 8 );

		Migrations::run();

		$this->assertSame( 'strip', Settings::get()['metadata']['mode'] );
		$this->assertSame( $this->whitelist_hash( false ), State::get( $id )['files']['full']['settings_hash'] );
	}

	public function test_uninstall_keeps_everything_while_the_data_cant_be_updated(): void {
		Settings::update(
			array(
				'uninstall' => array(
					'images'   => 'keep',
					'settings' => true,
					'logs'     => true,
					'queue'    => true,
					'records'  => true,
				),
			)
		);
		$this->stored( Installer::SCHEMA_VERSION + 1 );

		Uninstaller::site();

		$this->assertNotFalse( get_option( Settings::OPTION ), 'Settings of a newer release are left for it.' );
		$this->assertSame( Installer::SCHEMA_VERSION + 1, Migrations::stored() );
	}
}
