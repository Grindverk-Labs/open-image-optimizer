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
			'opimop_jobs'      => 'taken_over_from',
			'opimop_job_items' => 'width',
			'opimop_log'       => 'taken_over_from',
		);
		foreach ( $expected as $table => $column ) {
			$columns = $wpdb->get_col( "DESCRIBE {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$this->assertContains( $column, $columns, "{$table} has {$column}" );
		}
		$this->assertSame( Installer::SCHEMA_VERSION, (int) get_option( Installer::SCHEMA_OPTION ) );

		// Queue progress sums a batch's log records on every claim.
		$keys = $wpdb->get_col( "SHOW INDEX FROM {$wpdb->prefix}opimop_log WHERE Key_name = 'job_id'", 4 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array( 'job_id' ), $keys, 'opimop_log is indexed by job' );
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
		Installer::install();
		$tables = Installer::drop_tables_for_site( array(), get_current_blog_id() );
		$this->assertContains( $wpdb->prefix . 'opimop_jobs', $tables );
		$this->assertNotContains( $wpdb->prefix . 'oo_jobs', $tables );
		$this->assertCount( count( Installer::TABLES ), $tables );
	}

	public function test_site_deletion_drops_legacy_tables_when_schema_is_below_15(): void {
		global $wpdb;
		$site_id = is_multisite() ? self::factory()->blog->create() : get_current_blog_id();
		$prefix  = $wpdb->get_blog_prefix( $site_id );
		if ( is_multisite() ) {
			update_blog_option( $site_id, Installer::SCHEMA_OPTION, 14 );
		} else {
			update_option( Installer::SCHEMA_OPTION, 14, true );
		}

		$tables = Installer::drop_tables_for_site( array(), $site_id );

		$this->assertContains( $prefix . 'opimop_jobs', $tables );
		$this->assertContains( $prefix . 'oo_jobs', $tables );
		$this->assertContains( $prefix . 'oo_log', $tables );
		$this->assertCount( count( Installer::TABLES ) * 2, $tables );
	}

	/**
	 * Whether a plugin table exists on the current site (tests use temporary
	 * tables, which SHOW TABLES omits).
	 *
	 * @param string $table Table name without the prefix.
	 */
	private function has_table( string $table ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		$exists   = null !== $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppress );
		return $exists;
	}

	public function test_network_activation_installs_every_site_and_new_sites(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$existing = self::factory()->blog->create();

		Installer::activate( true );

		switch_to_blog( $existing );
		$this->assertTrue( $this->has_table( 'opimop_log' ) );
		$this->assertSame( Installer::SCHEMA_VERSION, (int) get_option( Installer::SCHEMA_OPTION ) );
		restore_current_blog();
		$this->assertFalse( get_option( Installer::REDIRECT_OPTION ), 'No setup redirect from the network admin.' );

		// A site created later, while the plugin is network-active.
		$plugin = plugin_basename( OPEN_OPTIMIZER_FILE );
		update_site_option( 'active_sitewide_plugins', array( $plugin => time() ) + (array) get_site_option( 'active_sitewide_plugins', array() ) );
		$later = self::factory()->blog->create();
		switch_to_blog( $later );
		$this->assertTrue( $this->has_table( 'opimop_jobs' ) );
		$this->assertSame( Installer::SCHEMA_VERSION, (int) get_option( Installer::SCHEMA_OPTION ) );
		restore_current_blog();
	}
}
