<?php
/**
 * Site Health info section and the browser report.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\Diagnostics;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Install\Uninstaller;
use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Settings\Settings;
use WP_REST_Request;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test rows in the plugin's tables.
// phpcs:disable WordPress.WP.AlternativeFunctions -- A test file in the originals folder.

/**
 * @covers \OpenOptimizer\Admin\Diagnostics
 * @covers \OpenOptimizer\Rest\DiagnosticsController
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Installer::install();
	}

	private function report( array $body, string $agent = 'TestBrowser/1.0' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/open-optimizer/v1/diagnostics/browser' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'User-Agent', $agent );
		$request->set_body( wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}

	public function test_the_section_is_added_to_site_health_info(): void {
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.

		$this->assertArrayHasKey( Diagnostics::SECTION, $info );
		$fields = $info[ Diagnostics::SECTION ]['fields'];
		foreach ( array( 'version', 'setup_complete', 'automatic', 'quality', 'metadata', 'capabilities', 'originals_location', 'originals_usage', 'originals_exposure', 'queue', 'bulk', 'log_recent', 'browser' ) as $key ) {
			$this->assertArrayHasKey( $key, $fields, $key );
		}
		$this->assertStringStartsWith( OPEN_OPTIMIZER_VERSION . ' (schema ' . Installer::SCHEMA_VERSION . ')', $fields['version']['value'] );
		$this->assertStringContainsString( 'default keep-list', $fields['metadata']['value'] );
		$this->assertSame( 'manage: manage_options, optimize: upload_files, view_all_logs: manage_options', $fields['capabilities']['value'] );
		$this->assertSame( 'uploads (default)', $fields['originals_location']['value'] );
		$this->assertSame( 'not checked yet', $fields['originals_exposure']['value'] );
		$this->assertSame( 'none', $fields['queue']['debug'] );
	}

	public function test_the_originals_path_is_not_copied(): void {
		$fields = Diagnostics::fields();

		// Its random name keeps the folder's address unguessable.
		$this->assertTrue( $fields['originals_dir']['private'] );
		foreach ( $fields as $key => $field ) {
			if ( 'originals_dir' !== $key ) {
				$this->assertStringNotContainsString( OriginalStore::suffix(), (string) $field['value'], $key );
			}
		}
	}

	public function test_settings_are_shown_with_their_filter(): void {
		add_filter(
			'open_optimizer_settings',
			static function ( array $settings ): array {
				$settings['metadata']['embedded'][] = 'xmp:photoshop:Headline';
				return $settings;
			}
		);
		Settings::update( array( 'uninstall' => array( 'logs' => true ) ) );

		$fields = Diagnostics::fields();

		$this->assertStringContainsString( 'custom keep-list', $fields['metadata']['value'] );
		$this->assertSame( 'logs', $fields['uninstall']['value'] );

		Settings::update( array( 'uninstall' => array( 'images' => 'restore' ) ) );
		$this->assertSame( 'restore, originals, logs', Diagnostics::fields()['uninstall']['value'] );
	}

	public function test_the_largest_image_setting_is_listed(): void {
		$this->assertSame( 'WordPress default, full-size upload kept', Diagnostics::fields()['max_size']['value'] );
		Settings::update(
			array(
				'max_size' => array(
					'mode'           => 'custom',
					'px'             => 1800,
					'keep_full_size' => false,
				),
			)
		);
		$this->assertSame( '1800 px, full-size upload deleted', Diagnostics::fields()['max_size']['value'] );
	}

	public function test_log_retention_names_an_age_of_0_as_no_limit(): void {
		Settings::update(
			array(
				'log_retention' => array(
					'max_records' => 500,
					'max_days'    => 30,
				),
			)
		);
		$this->assertSame( '500 records, 30 days', Diagnostics::fields()['log_retention']['value'] );

		Settings::update(
			array(
				'log_retention' => array(
					'max_records' => 500,
					'max_days'    => 0,
				),
			)
		);
		$this->assertSame( '500 records, no age limit', Diagnostics::fields()['log_retention']['value'] );
	}

	public function test_queue_and_recent_outcomes_are_counted(): void {
		global $wpdb;
		$owner = self::factory()->user->create();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert(
			JobRepository::table( 'oo_jobs' ),
			array(
				'type'       => 'manual',
				'priority'   => 2,
				'status'     => 'queued',
				'owner_id'   => $owner,
				'options'    => '{}',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		foreach ( array( array( 'optimized', '' ), array( 'skipped', 'not-smaller' ), array( 'skipped', 'not-smaller' ) ) as $i => $row ) {
			$wpdb->insert(
				JobRepository::table( 'oo_log' ),
				array(
					'created_at'    => gmdate( 'Y-m-d H:i:s' ),
					'attachment_id' => $i + 1,
					'user_id'       => $owner,
					'outcome'       => $row[0],
					'reason'        => $row[1],
					'settings'      => '{}',
					'files'         => '[]',
				)
			);
		}
		// Older than the window.
		$wpdb->insert(
			JobRepository::table( 'oo_log' ),
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ),
				'attachment_id' => 9,
				'user_id'       => $owner,
				'outcome'       => 'failed',
				'settings'      => '{}',
				'files'         => '[]',
			)
		);

		$fields = Diagnostics::fields();

		$this->assertStringContainsString( 'queued: 1', $fields['queue']['value'] );
		$this->assertSame( 'optimized: 1, skipped (not-smaller): 2', $fields['log_recent']['value'] );
	}

	public function test_the_last_privacy_check_is_shown(): void {
		update_option(
			OriginalStore::EXPOSURE_OPTION,
			array(
				'status'     => 'exposed',
				'checked_at' => gmmktime( 9, 30, 0, 11, 6, 2026 ),
			)
		);

		$this->assertSame( 'exposed, 2026-11-06 09:30 UTC', Diagnostics::fields()['originals_exposure']['value'] );
	}

	public function test_the_runner_reports_the_browser_per_user(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );

		$response = $this->report(
			array(
				'supported' => false,
				'missing'   => array( 'WebAssembly' ),
				'cores'     => 4,
			),
			'Mozilla/5.0 Firefox/140.0'
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Mozilla/5.0 Firefox/140.0', $response->get_data()['user_agent'] );
		$this->assertStringStartsWith( 'Mozilla/5.0 Firefox/140.0; not supported, missing WebAssembly; 4 cores; ', Diagnostics::browser( $author ) );
		$this->assertStringStartsWith( 'Mozilla/5.0 Firefox/140.0', Diagnostics::fields()['browser']['value'] );

		// Another user's section shows their own browser.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringStartsWith( 'no report yet', Diagnostics::fields()['browser']['value'] );
	}

	public function test_only_users_who_optimize_can_report(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->report( array( 'supported' => true ) )->get_status() );
	}

	public function test_a_malformed_report_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 400, $this->report( array( 'cores' => 4 ) )->get_status() );
		$this->assertSame(
			400,
			$this->report(
				array(
					'supported' => true,
					'cores'     => -1,
				)
			)->get_status()
		);
	}

	public function test_uninstall_removes_reports_with_the_settings(): void {
		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		Diagnostics::save_browser(
			$user,
			array(
				'supported'  => true,
				'missing'    => array(),
				'cores'      => 8,
				'user_agent' => 'TestBrowser/1.0',
			)
		);
		update_option(
			OriginalStore::EXPOSURE_OPTION,
			array(
				'status'     => 'protected',
				'checked_at' => time(),
			)
		);

		Uninstaller::site();
		$this->assertIsArray( get_user_option( Diagnostics::BROWSER_OPTION, $user ) );
		$this->assertNotNull( OriginalStore::last_exposure() );

		Settings::update( array( 'uninstall' => array( 'settings' => true ) ) );
		Uninstaller::site();
		$this->assertFalse( get_user_option( Diagnostics::BROWSER_OPTION, $user ) );
		$this->assertNull( OriginalStore::last_exposure() );
	}

	public function test_copies_no_image_refers_to_are_counted_not_deleted(): void {
		$existed = is_dir( OriginalStore::dir() );
		$before  = OriginalStore::unreferenced();
		$this->assertTrue( OriginalStore::ensure_dir() );
		$key  = 'oo-unlisted-' . wp_generate_password( 8, false ) . '/photo.jpg';
		$path = OriginalStore::path( $key );
		try {
			wp_mkdir_p( dirname( $path ) );
			file_put_contents( $path, str_repeat( 'x', 10 ) );

			$this->assertSame(
				array(
					'files' => $before['files'] + 1,
					'bytes' => $before['bytes'] + 10,
				),
				OriginalStore::unreferenced()
			);
			$this->assertSame( sprintf( '%d files, %d bytes', $before['files'] + 1, $before['bytes'] + 10 ), Diagnostics::fields()['originals_unlisted']['debug'] );
			$this->assertFileExists( $path );

			// Listed in an attachment's manifest: it is someone's copy.
			$id = self::factory()->attachment->create();
			update_post_meta( $id, State::ORIGINALS_META, array( $key => array( 'bytes' => 10 ) ) );
			$this->assertSame( $before, OriginalStore::unreferenced() );
		} finally {
			wp_delete_file( $path );
			rmdir( dirname( $path ) );
			if ( ! $existed ) {
				OriginalStore::remove_empty_dirs();
			}
		}
	}

	public function test_an_unreadable_originals_folder_is_reported_as_unknown(): void {
		$root = get_temp_dir() . 'oo-unreadable-' . wp_generate_password( 8, false );
		wp_mkdir_p( "$root/2026/11" );
		file_put_contents( "$root/2026/11/photo.jpg", 'x' );
		$filter = static fn(): string => $root;
		add_filter( 'open_optimizer_originals_dir', $filter );
		try {
			// A subfolder, then the folder itself.
			foreach ( array( "$root/2026", $root ) as $locked ) {
				chmod( $locked, 0 );
				$this->assertNull( OriginalStore::unreferenced(), $locked );
				$this->assertSame( 'unknown (unreadable)', Diagnostics::fields()['originals_unlisted']['debug'] );
				chmod( $locked, 0755 );
			}
			$this->assertSame(
				array(
					'files' => 1,
					'bytes' => 1,
				),
				OriginalStore::unreferenced()
			);
		} finally {
			remove_filter( 'open_optimizer_originals_dir', $filter );
			chmod( $root, 0755 );
			chmod( "$root/2026", 0755 );
			wp_delete_file( "$root/2026/11/photo.jpg" );
			rmdir( "$root/2026/11" );
			rmdir( "$root/2026" );
			rmdir( $root );
		}
	}
}
