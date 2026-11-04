<?php
/**
 * Installer tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Install\Installer
 */
class InstallerTest extends WP_UnitTestCase {

	public function test_install_creates_tables_and_records_schema_version(): void {
		global $wpdb;

		Installer::install();

		// The test suite creates temporary tables, which SHOW TABLES omits.
		$expected = array(
			'oo_jobs'      => 'taken_over_from',
			'oo_job_items' => 'width',
			'oo_log'       => 'taken_over_from',
		);
		foreach ( $expected as $table => $column ) {
			$columns = $wpdb->get_col( "DESCRIBE {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$this->assertContains( $column, $columns, "{$table} has {$column}" );
		}
		$this->assertSame( Installer::SCHEMA_VERSION, (int) get_option( Installer::SCHEMA_OPTION ) );
	}

	public function test_install_is_idempotent(): void {
		Installer::install();
		Installer::install();
		$this->assertSame( Installer::SCHEMA_VERSION, (int) get_option( Installer::SCHEMA_OPTION ) );
	}

	public function test_activation_queues_redirect_for_activating_user(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );

		Installer::activate();

		$this->assertSame( $user, (int) get_option( Installer::REDIRECT_OPTION ) );
	}

	public function test_site_deletion_drops_plugin_tables(): void {
		global $wpdb;
		$tables = Installer::drop_tables_for_site( array(), get_current_blog_id() );
		$this->assertContains( $wpdb->prefix . 'oo_jobs', $tables );
		$this->assertCount( count( Installer::TABLES ), $tables );
	}
}
