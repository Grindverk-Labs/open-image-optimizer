<?php
/**
 * Log retention: the daily cron event and its limits.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Log\LogRepository;
use OpenOptimizer\Log\Retention;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Log\Retention
 */
class RetentionTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Retention::unschedule();
		Installer::install();
	}

	public function tear_down(): void {
		Retention::unschedule();
		parent::tear_down();
	}

	public function test_install_schedules_one_daily_event_and_deactivation_removes_it(): void {
		$event = wp_get_scheduled_event( Retention::HOOK );
		$this->assertNotFalse( $event );
		$this->assertSame( 'daily', $event->schedule );

		$first = wp_next_scheduled( Retention::HOOK );
		Retention::schedule();
		Installer::install();
		$this->assertSame( $first, wp_next_scheduled( Retention::HOOK ), 'Scheduling again keeps the one event.' );

		Retention::deactivate();
		$this->assertFalse( wp_next_scheduled( Retention::HOOK ) );
		Retention::schedule(); // On admin_init.
		$this->assertSame( 10, has_action( 'admin_init', array( Retention::class, 'schedule' ) ) );
		$this->assertNotFalse( wp_next_scheduled( Retention::HOOK ), 'An admin page restores a missing event.' );
	}

	public function test_the_event_applies_the_retention_settings(): void {
		global $wpdb;
		$table = JobRepository::table( 'opimop_log' );
		$old   = gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS );
		$now   = gmdate( 'Y-m-d H:i:s' );
		$rows  = array( $wpdb->prepare( "(%s, 1, 1, 'optimized', '{}', '[]')", $old ) );
		for ( $i = 0; $i < 150; $i++ ) {
			$rows[] = $wpdb->prepare( "(%s, 1, 1, 'optimized', '{}', '[]')", $now );
		}
		$wpdb->query( "INSERT INTO {$table} (created_at, attachment_id, user_id, outcome, settings, files) VALUES " . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Rows prepared above.
		Settings::update(
			array_merge(
				Settings::get(),
				array(
					'log_retention' => array(
						'max_records' => 100,
						'max_days'    => 2,
					),
				)
			)
		);

		do_action( 'open_optimizer_prune_logs' );
		$this->assertSame( 100, LogRepository::query( 1, true, array(), 1, 1 )['total'] );
	}

	public function test_an_age_of_0_leaves_only_the_count_limit(): void {
		global $wpdb;
		$table = JobRepository::table( 'opimop_log' );
		$rows  = array();
		foreach ( array( 400, 3, 0 ) as $days ) {
			$rows[] = $wpdb->prepare( "(%s, 1, 1, 'optimized', '{}', '[]')", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );
		}
		$wpdb->query( "INSERT INTO {$table} (created_at, attachment_id, user_id, outcome, settings, files) VALUES " . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Rows prepared above.

		$this->assertSame( 0, LogRepository::prune( 0, 100 ) );
		$this->assertSame( 3, LogRepository::query( 1, true, array(), 1, 1 )['total'] );
		$this->assertSame( 2, LogRepository::prune( 0, 1 ), 'The count limit still applies.' );
	}
}
