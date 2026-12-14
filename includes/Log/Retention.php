<?php
/**
 * Log retention.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Log;

use OpenOptimizer\Install\Migrations;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Prunes log records once a day by age and by count (settings
 * `log_retention`: `max_days`, `max_records`), through a WP-Cron event per
 * site. The event is scheduled on install and whenever an admin page finds
 * it missing, and removed on deactivation and uninstall.
 */
final class Retention {

	public const HOOK = 'open_optimizer_prune_logs';

	/**
	 * Hooks the cron event and its scheduling.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'prune' ) );
		add_action( 'admin_init', array( self::class, 'schedule' ) );
	}

	/**
	 * Schedules the daily prune for the current site unless it is.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Removes the event for the current site.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Deactivation callback: removes the event on the site, or on every site
	 * of a network deactivation.
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			self::unschedule();
			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::unschedule();
			restore_current_blog();
		}
	}

	/**
	 * The cron callback: applies both limits. Skipped while an update is
	 * pending (the next day's run catches up).
	 */
	public static function prune(): void {
		if ( Migrations::paused() ) {
			return;
		}
		$limits = Settings::get()['log_retention'];
		LogRepository::prune( (int) $limits['max_days'], (int) $limits['max_records'] );
	}
}
