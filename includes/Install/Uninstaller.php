<?php
/**
 * Removing the plugin's data on uninstall.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Install;

use OpenOptimizer\Admin\Diagnostics;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Log\Retention;
use OpenOptimizer\Media\State;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Removing this plugin's own tables and rows.

/**
 * Removes what each site's administrator chose in Settings › Image Optimizer
 * (`uninstall`: settings, logs, queue, originals); everything is kept by
 * default. The cron event and cache notices always go. The optimization
 * records go only with everything else, so a reinstall that kept anything
 * still knows which files are optimized.
 */
final class Uninstaller {

	/**
	 * Uninstalls on the site, or on every site of a network.
	 */
	public static function run(): void {
		if ( ! is_multisite() ) {
			self::site();
			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::site();
			restore_current_blog();
		}
	}

	/**
	 * Removes the chosen data for the current site.
	 */
	public static function site(): void {
		global $wpdb;

		$remove = Settings::get()['uninstall'];
		Retention::unschedule();
		// Cache notices; with a persistent object cache they aren't in the
		// options table, and expire within a day.
		$transients = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_open_optimizer_' ) . '%' ) );
		foreach ( $transients as $name ) {
			delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
		}

		if ( ! empty( $remove['queue'] ) ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}oo_job_items, {$wpdb->prefix}oo_jobs, {$wpdb->prefix}oo_bulk_items, {$wpdb->prefix}oo_bulk_runs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- This plugin's tables.
		}
		if ( ! empty( $remove['logs'] ) ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}oo_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- This plugin's table.
		}

		$originals_gone = empty( $remove['originals'] ) ? false : self::remove_originals();

		if ( ! empty( $remove['settings'] ) ) {
			delete_option( Settings::OPTION );
			delete_option( Installer::REDIRECT_OPTION );
			delete_option( OriginalStore::EXPOSURE_OPTION );
			Diagnostics::delete_browser_reports();
		}
		if ( ! empty( $remove['queue'] ) && ! empty( $remove['logs'] ) ) {
			delete_option( Installer::SCHEMA_OPTION );
		}
		if ( $originals_gone && ! empty( $remove['settings'] ) && ! empty( $remove['queue'] ) && ! empty( $remove['logs'] ) ) {
			delete_post_meta_by_key( State::META );
		}
	}

	/**
	 * Deletes every original copy and what the store left on disk.
	 *
	 * @return bool Whether all are gone; a file that can't be deleted keeps
	 *              its manifest entry, the directory and the options, and a
	 *              file no manifest lists keeps the directory, its guards
	 *              and the folder name.
	 */
	private static function remove_originals(): bool {
		global $wpdb;
		OriginalStore::purge_all();
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", State::ORIGINALS_META ) );
		if ( $left ) {
			return false;
		}
		delete_option( OriginalStore::USAGE_OPTION );
		if ( ! OriginalStore::remove_empty_dirs() ) {
			// Files no manifest lists are left: keep the name, so the folder
			// can still be found.
			return false;
		}
		delete_option( OriginalStore::SUFFIX_OPTION );
		delete_option( OriginalStore::LEGACY_FOLDER_OPTION );
		return true;
	}
}
