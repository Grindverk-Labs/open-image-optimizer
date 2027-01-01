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
use OpenOptimizer\Originals\RestoreAll;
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

	public function test_a_page_from_before_the_protocol_is_told_to_reload(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array(
			'GET'  => '/settings',
			'POST' => '/queue/claim',
		) as $method => $route ) {
			$request = new WP_REST_Request( $method, '/open-optimizer/v1' . $route );
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
			$response = rest_get_server()->dispatch( $request );
			$this->assertSame( 409, $response->get_status(), $route );
			$this->assertSame( 'open_optimizer_updated', $response->get_data()['code'] );

			$request->set_header( 'X-Open-Optimizer-Protocol', (string) Plugin::REST_PROTOCOL );
			$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status(), $route );
		}

		// A beacon while the page unloads: the nonce is in the form.
		$beacon = new WP_REST_Request( 'POST', '/open-optimizer/v1/queue/release' );
		$beacon->set_body_params(
			array(
				'_wpnonce' => wp_create_nonce( 'wp_rest' ),
				'leases'   => '{}',
			)
		);
		$this->assertNotSame( 409, rest_get_server()->dispatch( $beacon )->get_status() );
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
		$log = JobRepository::table( 'opimop_log' );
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
		return $this->whole_hash( $options );
	}

	/**
	 * The hash releases before schema 12 stored: one over every worker option.
	 *
	 * @param array<string, mixed> $options Worker options.
	 */
	private function whole_hash( array $options ): string {
		unset( $options['targets'], $options['versionsOnly'] );
		return md5( (string) wp_json_encode( $options ) );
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
					'full.jpg'  => array( 'settings_hash' => $lossless ),
					'lossy.png' => array( 'settings_hash' => $lossy ),
					'other.jpg' => array( 'settings_hash' => 'other-settings' ),
				),
				'copies'      => array(),
				'declined'    => array( 'full.jpg' => array( 'webp' => array( 'settings_hash' => $lossless ) ) ),
				'last_job_id' => 3,
			)
		);
		$old_options = (string) wp_json_encode( array_replace_recursive( JobService::worker_options(), array( 'metadata' => array( 'mode' => 'whitelist' ) ) ) );
		$now         = current_time( 'mysql', true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			JobRepository::table( 'opimop_jobs' ),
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
			JobRepository::table( 'opimop_log' ),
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
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->stored( 8 );
		Migrations::run();
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );

		$this->assertArrayNotHasKey( 'metadata', get_option( Settings::OPTION ) );
		$this->assertSame( 75, Settings::get()['quality']['jpeg'], 'Other settings are kept.' );
		$state = State::get( $id );
		$this->assertSame( JobService::settings_hash( JobService::worker_options( false ), 'image/jpeg' ), $state['files']['full.jpg']['settings_hash'], 'Files optimized with the current settings stay current.' );
		$this->assertSame( JobService::settings_hash( JobService::worker_options( true ), 'image/png' ), $state['files']['lossy.png']['settings_hash'] );
		$this->assertSame( 'other-settings', $state['files']['other.jpg']['settings_hash'], 'Other settings optimize again in either release.' );
		$this->assertSame( JobService::settings_hash( JobService::worker_options( false ), 'image/jpeg', 'webp' ), $state['declined']['full.jpg']['webp']['settings_hash'] );
		$this->assertSame( 'keep-list', JobRepository::job( $job )['options']['metadata']['mode'] );
		$settings = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT settings FROM ' . JobRepository::table( 'opimop_log' ) . ' WHERE id = %d', $log ) ), true ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( 'keep-list', $settings['metadata']['mode'] );
	}

	public function test_step_9_reads_a_batch_again_when_the_read_fails(): void {
		global $wpdb;
		$jobs     = JobRepository::table( 'opimop_jobs' );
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
			$this->assertArrayNotHasKey( 'metadata', get_option( Settings::OPTION ), $what );
			$this->assertNotSame( $this->whitelist_hash( false ), State::get( $id )['files']['full']['settings_hash'], $what );
		}
		$wpdb->suppress_errors( $suppress );
	}

	public function test_step_9_leaves_hashes_alone_for_the_other_modes(): void {
		$stored             = Settings::defaults();
		$stored['metadata'] = array( 'mode' => 'strip' ) + Settings::metadata_defaults();
		update_option( Settings::OPTION, $stored );

		$strip_options                     = JobService::worker_options( false );
		$strip_options['metadata']['mode'] = 'strip';
		$strip_hash                        = $this->whole_hash( $strip_options );

		$id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		update_post_meta(
			$id,
			State::META,
			array(
				'files' => array(
					'default.jpg'  => array( 'settings_hash' => $this->whitelist_hash( false ) ),
					'stripped.jpg' => array( 'settings_hash' => $strip_hash ),
				),
			)
		);
		$this->stored( 8 );

		Migrations::run();

		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->assertArrayNotHasKey( 'metadata', get_option( Settings::OPTION ) );
		$this->assertSame( 'keep-list', Settings::get()['metadata']['mode'] );
		$current = JobService::settings_hash( JobService::worker_options( false ), 'image/jpeg' );
		$files   = State::get( $id )['files'];
		$this->assertSame( $current, $files['default.jpg']['settings_hash'], 'Files made with the defaults stay current.' );
		$this->assertSame( $strip_hash, $files['stripped.jpg']['settings_hash'], 'Files made with strip stay out of date.' );
		$this->assertNotSame( $current, $files['stripped.jpg']['settings_hash'] );
	}

	/**
	 * Runs the steps one batch per request until the site is current, then
	 * once more over finished data, as a second request would.
	 *
	 * @param int $from Stored schema version to start from.
	 * @return int Requests the steps took.
	 */
	private function migrate_from( int $from ): int {
		$this->stored( $from );
		$requests = 0;
		while ( Migrations::paused() && ++$requests < 50 ) {
			Migrations::run( null, 0.0 );
		}
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		return $requests;
	}

	/**
	 * A row of a plugin table, as stored.
	 *
	 * @param string $table Table name without the prefix.
	 * @param int    $id    Row ID.
	 * @return array<string, mixed>
	 */
	private function row( string $table, int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . JobRepository::table( $table ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Step 10 is called directly: ALTER TABLE commits the test's transaction,
	 * so nothing a later test would see (such as the stored schema) is
	 * written before it.
	 */
	public function test_step_10_renames_the_bulk_run_columns_and_keeps_their_counts(): void {
		global $wpdb;
		$runs = JobRepository::table( 'opimop_bulk_runs' );
		$now  = current_time( 'mysql', true );
		$wpdb->query( "ALTER TABLE {$runs} CHANGE versions_made copies_made int(10) unsigned NOT NULL DEFAULT 0, CHANGE versions_saved copies_saved bigint(20) unsigned NOT NULL DEFAULT 0" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$runs,
			array(
				'owner_id'     => 1,
				'scope'        => 'all',
				'options'      => '{"regenerate":false,"pngLossy":false}',
				'copies_made'  => 3,
				'copies_saved' => 1234,
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		$run = (int) $wpdb->insert_id;

		$this->assertTrue( Migrations::bulk_run_columns( null ) );
		$this->assertTrue( Migrations::bulk_run_columns( null ), 'It can run again.' );

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$runs}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( array(), array_intersect( array( 'copies_made', 'copies_saved' ), $columns ) );
		$this->assertSame( array( 3, 1234 ), array( (int) $this->row( 'opimop_bulk_runs', $run )['versions_made'], (int) $this->row( 'opimop_bulk_runs', $run )['versions_saved'] ), 'The counts are kept.' );
	}

	public function test_step_10_stops_when_the_columns_cant_be_read(): void {
		global $wpdb;
		$fail     = static fn( string $query ): string => 0 === strpos( $query, 'SHOW COLUMNS FROM ' ) ? str_replace( 'SHOW COLUMNS FROM ', 'SHOW COLUMNS FROM no_such_table_', $query ) : $query;
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );
		$error = '';
		try {
			Migrations::bulk_run_columns( null );
		} catch ( \RuntimeException $e ) {
			$error = $e->getMessage();
		}
		remove_filter( 'query', $fail );
		$wpdb->suppress_errors( $suppress );

		$this->assertStringContainsString( 'no_such_table_', $error, 'A failed read would look like columns already renamed.' );
	}

	public function test_step_11_does_a_batch_again_when_a_record_cant_be_read_or_saved(): void {
		global $wpdb;
		$failures = array(
			'read'  => static fn( string $query ): string => 0 === strpos( $query, "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta}" ) ? str_replace( 'SELECT ', 'SELECT no_such_column, ', $query ) : $query,
			'write' => static fn( string $query ): string => 0 === strpos( $query, "UPDATE `{$wpdb->postmeta}`" ) && false !== strpos( $query, "'" . State::META . "'" ) ? preg_replace( '/ SET /', ' SET no_such_column = 1, ', $query, 1 ) : $query,
		);
		$suppress = $wpdb->suppress_errors( true );
		foreach ( $failures as $what => $fail ) {
			$id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
			update_post_meta( $id, State::META, array( 'copies' => array( 'full' => array( 'webp' => array( 'bytes' => 900 ) ) ) ) );

			add_filter( 'query', $fail );
			$error = '';
			try {
				Migrations::versions( null );
			} catch ( \RuntimeException $e ) {
				$error = $e->getMessage();
			}
			remove_filter( 'query', $fail );
			$this->assertStringContainsString( 'no_such_column', $error, "A failed {$what} would be passed over." );

			// Tried again from the same cursor, the batch goes through.
			$this->assertSame(
				array(
					'phase' => 'meta',
					'after' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $id, State::META ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				),
				Migrations::versions( null ),
				$what
			);
			$state = get_post_meta( $id, State::META, true );
			$this->assertArrayNotHasKey( 'copies', $state, $what );
			$this->assertSame( 900, $state['versions']['full']['webp']['bytes'], $what );
		}
		$wpdb->suppress_errors( $suppress );
	}

	public function test_step_11_renames_copies_to_versions_everywhere_the_code_reads_them(): void {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$webp = array(
			'created'      => 1700000000,
			'bytes'        => 900,
			'sha1'         => 'webp-sha1',
			'source_sha1'  => 'jpeg-sha1',
			'source_bytes' => 1000,
		);
		$id   = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		update_post_meta(
			$id,
			State::META,
			array(
				'files'       => array( 'full' => array( 'settings_hash' => 'h' ) ),
				'copies'      => array( 'full' => array( 'webp' => $webp ) ),
				'declined'    => array(),
				'last_job_id' => 3,
			)
		);
		$empty = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		update_post_meta( $empty, State::META, array( 'copies' => array() ) );
		$plain = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		update_post_meta( $plain, State::META, array( 'files' => array( 'full' => array( 'settings_hash' => 'h' ) ) ) );

		$options = (string) wp_json_encode( JobService::worker_options() + array( 'copiesOnly' => array( 'full' ) ) );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			JobRepository::table( 'opimop_jobs' ),
			array(
				'type'       => 'manual',
				'priority'   => 1,
				'owner_id'   => 1,
				'options'    => $options,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$job    = (int) $wpdb->insert_id;
		$result = array(
			'outcome' => 'skipped',
			'reason'  => 'copies-only',
			'copies'  => array(
				'webp' => array(
					'status' => 'failed',
					'reason' => 'missing-copy',
				),
			),
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			JobRepository::table( 'opimop_job_items' ),
			array(
				'job_id'        => $job,
				'attachment_id' => $id,
				'file_key'      => 'full',
				'file_path'     => 'full.jpg',
				'status'        => 'skipped',
				'result'        => (string) wp_json_encode( $result ),
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);
		$item = (int) $wpdb->insert_id;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			JobRepository::table( 'opimop_log' ),
			array(
				'created_at'    => $now,
				'job_id'        => $job,
				'attachment_id' => $id,
				'user_id'       => 1,
				'outcome'       => 'skipped',
				'reason'        => 'copies-only',
				'settings'      => $options,
				'files'         => (string) wp_json_encode(
					array(
						array(
							'key'    => 'full',
							'status' => 'skipped',
						) + $result,
					)
				),
			)
		);
		$log = (int) $wpdb->insert_id;

		$this->assertGreaterThan( 4, $this->migrate_from( 10 ), 'One batch per request, through every phase.' );
		$this->migrate_from( 10 );

		$this->assertSame( array( 'full' => array( 'webp' => $webp ) ), State::get( $id )['versions'] );
		$this->assertArrayNotHasKey( 'copies', get_post_meta( $id, State::META, true ) );
		$this->assertSame( array( 'versions' => array() ), get_post_meta( $empty, State::META, true ) );
		$this->assertArrayNotHasKey( 'versions', get_post_meta( $plain, State::META, true ), 'A state without copies is left as it was.' );

		$expected = array(
			'outcome'  => 'skipped',
			'reason'   => 'versions-only',
			'versions' => array(
				'webp' => array(
					'status' => 'failed',
					'reason' => 'missing-version',
				),
			),
		);
		$this->assertSame( array( 'full' ), JobRepository::job( $job )['options']['versionsOnly'] );
		$this->assertArrayNotHasKey( 'copiesOnly', JobRepository::job( $job )['options'] );
		$this->assertSame( $expected, json_decode( (string) $this->row( 'opimop_job_items', $item )['result'], true ) );
		$row = $this->row( 'opimop_log', $log );
		$this->assertSame( 'versions-only', $row['reason'] );
		$this->assertSame( array( 'full' ), json_decode( (string) $row['settings'], true )['versionsOnly'] );
		$this->assertSame(
			array(
				array(
					'key'    => 'full',
					'status' => 'skipped',
				) + $expected,
			),
			json_decode( (string) $row['files'], true )
		);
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

	/**
	 * Stores an attachment's state as schema 11 left it: a JPEG at 60 with a
	 * WebP at 55, one whose WebP was made at 40, a lossless PNG, a lossy PNG
	 * with a declined WebP, and a JPEG made with other limits.
	 *
	 * @return int Attachment ID.
	 */
	private function schema_11_state(): int {
		$options            = JobService::worker_options( false );
		$options['quality'] = array(
			'jpeg'      => 60,
			'webp'      => 55,
			'png_lossy' => 85,
		);
		$lossy              = array_replace( $options, array( 'pngLossy' => true ) );
		$older              = $options;
		// Step 9 left the mode in hashes of settings that weren't current.
		$older['metadata']['mode'] = 'whitelist';
		$limits                    = $options;
		$limits['limits']          = array( 'maxBytes' => 1 ) + $options['limits'];

		$file    = static fn( string $mime, ?int $quality, string $hash ): array => array(
			'encoding'      => array(
				'mime'    => $mime,
				'lossy'   => null !== $quality,
				'quality' => $quality,
			),
			'settings_hash' => $hash,
		);
		$version = static fn( ?int $quality ): array => array(
			'webp' => array(
				'lossy'   => null !== $quality,
				'quality' => $quality,
			),
		);
		$id      = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		update_post_meta(
			$id,
			State::META,
			array(
				'files'    => array(
					'a.jpg'         => $file( 'image/jpeg', 60, $this->whole_hash( $options ) ),
					'b.jpg'         => $file( 'image/jpeg', 60, $this->whole_hash( $older ) ),
					'lossless.png'  => $file( 'image/png', null, $this->whole_hash( $options ) ),
					'lossy.png'     => $file( 'image/png', 85, $this->whole_hash( $lossy ) ),
					'lossless.webp' => $file( 'image/webp', null, $this->whole_hash( $options ) ),
					'limits.jpg'    => $file( 'image/jpeg', 60, $this->whole_hash( $limits ) ),
				),
				'versions' => array(
					'a.jpg'        => $version( 55 ),
					'b.jpg'        => $version( 40 ),
					'lossless.png' => $version( null ),
					'limits.jpg'   => $version( 55 ),
				),
				'declined' => array( 'lossy.png' => array( 'webp' => array( 'settings_hash' => $this->whole_hash( $lossy ) ) ) ),
			)
		);
		return $id;
	}

	public function test_step_12_finds_the_settings_behind_each_hash(): void {
		$id     = $this->schema_11_state();
		$before = State::get( $id );
		// The settings now: none of the files' qualities.
		Settings::update( array( 'quality' => array( 'jpeg' => 75 ) ) );
		$this->stored( 11 );
		$requests = 0;
		while ( Migrations::paused() && ++$requests < 20 ) {
			Migrations::run( null, 0.0 );
		}
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );

		$made  = array(
			'quality' => array(
				'jpeg'      => 60,
				'webp'      => 55,
				'png_lossy' => 85,
			),
		) + JobService::worker_options( false );
		$lossy = array( 'pngLossy' => true ) + $made;
		$state = State::get( $id );
		$hash  = static fn( string $key ): ?string => $state['files'][ $key ]['settings_hash'] ?? null;
		$this->assertSame( JobService::settings_hash( $made, 'image/jpeg' ), $hash( 'a.jpg' ) );
		$this->assertSame( JobService::settings_hash( $made, 'image/jpeg' ), $hash( 'b.jpg' ), 'The mode step 9 left.' );
		$this->assertSame( JobService::settings_hash( $made, 'image/png' ), $hash( 'lossless.png' ) );
		$this->assertSame( JobService::settings_hash( $lossy, 'image/png' ), $hash( 'lossy.png' ) );
		$this->assertSame( JobService::settings_hash( $made, 'image/webp', null, true ), $hash( 'lossless.webp' ) );
		$this->assertSame( $before['files']['limits.jpg'], $state['files']['limits.jpg'], 'No match, no guess.' );

		$this->assertSame( JobService::settings_hash( $made, 'image/jpeg', 'webp' ), $state['versions']['a.jpg']['webp']['settings_hash'] );
		$this->assertSame( JobService::settings_hash( $made, 'image/png', 'webp' ), $state['versions']['lossless.png']['webp']['settings_hash'] );
		$this->assertSame( $before['versions']['b.jpg'], $state['versions']['b.jpg'], 'Made at another quality.' );
		$this->assertSame( $before['versions']['limits.jpg'], $state['versions']['limits.jpg'] );
		$this->assertSame( JobService::settings_hash( $lossy, 'image/png', 'webp' ), $state['declined']['lossy.png']['webp']['settings_hash'] );

		// Once more over finished data.
		$this->stored( 11 );
		Migrations::run();
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->assertSame( $state, State::get( $id ) );
	}

	public function test_step_12_does_a_batch_again_when_a_record_cant_be_read_or_saved(): void {
		global $wpdb;
		foreach ( array( 'SELECT meta_id, post_id', "UPDATE `{$wpdb->postmeta}`" ) as $query ) {
			$id     = $this->schema_11_state();
			$before = State::get( $id );
			$this->stored( 11 );
			$break  = static fn( $sql ) => 0 === strpos( ltrim( $sql ), $query ) ? 'SELECT broken FROM no_such_table' : $sql;
			$errors = $wpdb->suppress_errors( true );
			add_filter( 'query', $break );
			Migrations::run();
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $errors );
			$this->assertSame( 11, Migrations::stored(), $query );
			wp_cache_delete( $id, 'post_meta' );
			$this->assertSame( $before, State::get( $id ), $query );

			Migrations::run();
			$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored(), $query );
			$this->assertNotSame( $before, State::get( $id ), $query );
		}
	}

	public function test_step_13_removes_saved_metadata_and_keeps_default_hashes_current(): void {
		$stored             = Settings::defaults();
		$stored['metadata'] = Settings::metadata_defaults();
		update_option( Settings::OPTION, $stored );

		$jpeg_hash = JobService::settings_hash( JobService::worker_options( false ), 'image/jpeg' );
		$webp_hash = JobService::settings_hash( JobService::worker_options( false ), 'image/jpeg', 'webp' );
		$id        = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		update_post_meta(
			$id,
			State::META,
			array(
				'files'    => array( 'a.jpg' => array( 'settings_hash' => $jpeg_hash ) ),
				'versions' => array( 'a.jpg' => array( 'webp' => array( 'settings_hash' => $webp_hash ) ) ),
			)
		);
		$this->stored( 12 );

		Migrations::run();

		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->assertArrayNotHasKey( 'metadata', get_option( Settings::OPTION ) );
		$state = State::get( $id );
		$this->assertSame( $jpeg_hash, $state['files']['a.jpg']['settings_hash'] );
		$this->assertSame( $webp_hash, $state['versions']['a.jpg']['webp']['settings_hash'] );
		$this->assertSame( JobService::settings_hash( JobService::worker_options( false ), 'image/jpeg' ), $state['files']['a.jpg']['settings_hash'] );
		$this->assertSame( JobService::settings_hash( JobService::worker_options( false ), 'image/jpeg', 'webp' ), $state['versions']['a.jpg']['webp']['settings_hash'] );
	}

	public function test_step_13_removes_custom_metadata_keeps_other_settings_and_is_idempotent(): void {
		$stored                    = Settings::defaults();
		$stored['quality']['jpeg'] = 75;
		$stored['metadata']        = array(
			'mode'            => 'all',
			'keep_icc'        => false,
			'embedded'        => array( 'exif:Copyright' ),
			'attachment_meta' => array( 'focal_point' ),
		);
		update_option( Settings::OPTION, $stored );
		$this->stored( 12 );

		Migrations::run();

		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$after = get_option( Settings::OPTION );
		$this->assertArrayNotHasKey( 'metadata', $after );
		$this->assertSame( 75, $after['quality']['jpeg'] );
		$this->assertSame( Settings::metadata_defaults(), Settings::get()['metadata'] );

		// Running again over data without metadata succeeds without writing.
		$this->assertTrue( Migrations::metadata_settings( null ) );
		$this->stored( 12 );
		Migrations::run();
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->assertSame( $after, get_option( Settings::OPTION ) );

		// When the option itself has never been saved.
		delete_option( Settings::OPTION );
		$this->stored( 12 );
		Migrations::run();
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	public function test_step_13_retries_after_a_failed_write(): void {
		global $wpdb;
		$stored             = Settings::defaults();
		$stored['metadata'] = array( 'mode' => 'strip' ) + Settings::metadata_defaults();
		update_option( Settings::OPTION, $stored );
		$this->stored( 12 );

		$fail     = static fn( string $query ): string => 0 === strpos( $query, "UPDATE `{$wpdb->options}`" ) && false !== strpos( $query, "'" . Settings::OPTION . "'" )
			? preg_replace( '/ SET /', ' SET no_such_column = 1, ', $query, 1 )
			: $query;
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );
		Migrations::run();
		remove_filter( 'query', $fail );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 12, Migrations::stored() );
		$this->assertStringContainsString( 'no_such_column', Migrations::last_error() );
		$this->assertArrayHasKey( 'metadata', get_option( Settings::OPTION ) );

		Migrations::run();
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->assertSame( '', Migrations::last_error() );
		$this->assertArrayNotHasKey( 'metadata', get_option( Settings::OPTION ) );
	}

	public function test_step_14_keeps_the_hold_of_a_restore_the_update_interrupted(): void {
		// As 0.9.13 leaves it between two batches.
		set_transient( RestoreAll::RUNNING, 1, 2 * MINUTE_IN_SECONDS );
		$this->stored( 13 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		Installer::maybe_upgrade(); // As the first REST request after the update does (rest_api_init).
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/open-optimizer/v1/originals' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'open_optimizer_restoring', $response->get_data()['code'] );
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->assertFalse( get_transient( RestoreAll::RUNNING ) );
		$until = (int) get_option( RestoreAll::RUNNING );
		$this->assertGreaterThan( time() + 100, $until );
		$this->assertLessThanOrEqual( time() + 2 * MINUTE_IN_SECONDS, $until );

		// Running again changes nothing.
		$this->assertTrue( Migrations::restore_hold( null ) );
		$this->assertSame( $until, (int) get_option( RestoreAll::RUNNING ) );
	}

	public function test_step_14_holds_nothing_without_a_restore(): void {
		$this->stored( 13 );

		Migrations::run();

		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->assertFalse( get_option( RestoreAll::RUNNING ) );
		$this->assertFalse( RestoreAll::running() );
	}

	public function test_step_14_retries_after_a_failed_write(): void {
		global $wpdb;
		set_transient( RestoreAll::RUNNING, 1, 2 * MINUTE_IN_SECONDS );
		$this->stored( 13 );

		$fail     = static fn( string $query ): string => 0 === strpos( $query, "INSERT INTO `{$wpdb->options}`" ) && false !== strpos( $query, "'" . RestoreAll::RUNNING . "'" )
			? preg_replace( '/`option_name`/', '`no_such_column`', $query, 1 )
			: $query;
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );
		Migrations::run();
		remove_filter( 'query', $fail );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 13, Migrations::stored() );
		$this->assertStringContainsString( 'no_such_column', Migrations::last_error() );
		$this->assertNotFalse( get_transient( RestoreAll::RUNNING ), 'Kept for the next try.' );

		Migrations::run();
		$this->assertSame( Installer::SCHEMA_VERSION, Migrations::stored() );
		$this->assertTrue( RestoreAll::running() );
	}

	/**
	 * Step 15 is called directly: RENAME TABLE and SHOW TABLES LIKE operate on
	 * real tables (MySQL omits temporary tables from SHOW TABLES and rejects
	 * RENAME TABLE on them), so the test swaps to real tables and cleans up in
	 * finally.
	 */
	public function test_step_15_renames_the_tables_and_keeps_their_rows(): void {
		global $wpdb;
		$bases = array( 'jobs', 'job_items', 'log', 'bulk_runs', 'bulk_items' );
		foreach ( $bases as $base ) {
			$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS `{$wpdb->prefix}opimop_{$base}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		try {
			Installer::tables();
			foreach ( $bases as $base ) {
				$wpdb->query( "RENAME TABLE `{$wpdb->prefix}opimop_{$base}` TO `{$wpdb->prefix}oo_{$base}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			}
			$now = current_time( 'mysql', true );
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'oo_jobs',
				array(
					'type'       => 'manual',
					'priority'   => 1,
					'owner_id'   => 1,
					'options'    => '{}',
					'created_at' => $now,
					'updated_at' => $now,
				)
			);
			$job = (int) $wpdb->insert_id;

			$this->assertTrue( Migrations::table_prefix( null ) );
			$this->assertTrue( Migrations::table_prefix( null ), 'It can run again.' );

			foreach ( $bases as $base ) {
				$old = $wpdb->prefix . 'oo_' . $base;
				$new = $wpdb->prefix . 'opimop_' . $base;
				$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$this->assertSame( $new, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $new ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			$this->assertSame( 'manual', $this->row( 'opimop_jobs', $job )['type'] );
		} finally {
			foreach ( $bases as $base ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}oo_{$base}`, `{$wpdb->prefix}opimop_{$base}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			}
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
			Installer::tables();
		}
	}

	public function test_step_15_replaces_empty_destination_and_refuses_non_empty(): void {
		global $wpdb;
		$bases = array( 'jobs', 'job_items', 'log', 'bulk_runs', 'bulk_items' );
		foreach ( $bases as $base ) {
			$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS `{$wpdb->prefix}opimop_{$base}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$old = $wpdb->prefix . 'oo_log';
		$new = $wpdb->prefix . 'opimop_log';
		try {
			Installer::tables();
			$now = current_time( 'mysql', true );
			$wpdb->query( "CREATE TABLE `{$old}` LIKE `{$new}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$old,
				array(
					'created_at'    => $now,
					'attachment_id' => 42,
					'user_id'       => 1,
					'outcome'       => 'done',
				)
			);
			$row_id = (int) $wpdb->insert_id;

			// Empty destination table is replaced cleanly by the old table.
			$this->assertTrue( Migrations::table_prefix( null ) );
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->assertSame( 42, (int) $this->row( 'opimop_log', $row_id )['attachment_id'] );

			// If both tables exist and the destination has rows, stop without losing either.
			$wpdb->query( "CREATE TABLE `{$old}` LIKE `{$new}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$error = '';
			try {
				Migrations::table_prefix( null );
			} catch ( \RuntimeException $e ) {
				$error = $e->getMessage();
			}
			$this->assertStringContainsString( $old, $error );
			$this->assertStringContainsString( $new, $error );
			$this->assertSame( $old, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} finally {
			foreach ( $bases as $base ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}oo_{$base}`, `{$wpdb->prefix}opimop_{$base}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			}
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
			Installer::tables();
		}
	}

	public function test_step_15_stops_when_table_lookup_fails(): void {
		global $wpdb;
		$fail     = static fn( string $query ): string => 0 === strpos( $query, 'SHOW TABLES LIKE ' ) ? 'SELECT no_such_column FROM no_such_table' : $query;
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );
		$error = '';
		try {
			Migrations::table_prefix( null );
		} catch ( \RuntimeException $e ) {
			$error = $e->getMessage();
		}
		remove_filter( 'query', $fail );
		$wpdb->suppress_errors( $suppress );

		$this->assertStringContainsString( 'no_such_table', $error );
	}
}
