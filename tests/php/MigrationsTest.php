<?php
/**
 * Migration step tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Install\Migrations;
use OpenOptimizer\Install\Uninstaller;
use OpenOptimizer\Plugin;
use OpenOptimizer\Queue\JobRepository;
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
		$paused_at = time();
		$this->stored( Installer::SCHEMA_VERSION + 1 );

		$id = $this->upload( 'photo.jpg' );
		$this->assertNull( JobRepository::active_job_for( $id ), 'Not queued while paused.' );

		$this->stored( Installer::SCHEMA_VERSION );
		Migrations::queue_uploads( $paused_at );
		$this->assertNotNull( JobRepository::active_job_for( $id ) );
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
