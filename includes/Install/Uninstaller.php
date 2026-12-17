<?php
/**
 * Removing the plugin's data on uninstall.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Install;

use OpenOptimizer\Admin\Diagnostics;
use OpenOptimizer\Originals\ExposureProbe;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Log\Retention;
use OpenOptimizer\Media\Caches;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Removing this plugin's own tables and rows.

/**
 * Does what each site's administrator chose in Settings › Image Optimizer
 * (`uninstall`): the images keep their originals, lose them, or are put back
 * to them first (`images`); then the settings, logs, queue and per-image
 * records go if chosen. Everything is kept by default. The cron event and
 * cache notices always go. An image that couldn't be put back keeps its
 * originals, and when the originals are deleted, any image whose originals
 * are still there (that one, or an original that couldn't be deleted) keeps its
 * record, so a reinstall can still put it back.
 *
 * Versions in other formats (WebP) are only served by the plugin, so they are
 * deleted with the originals or the records; they are kept only when both
 * stay, for a reinstall to serve them again.
 */
final class Uninstaller {

	/**
	 * Uninstalls on the site, or on every site of a network.
	 */
	public static function run(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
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

		Retention::unschedule();
		// What follows knows only the current shape of the data: finish an
		// update first, and keep everything when the data can't be brought up
		// to date (a failing step, or data from another release).
		Migrations::run( null, 600.0 );
		wp_clear_scheduled_hook( Migrations::HOOK );
		// Uploads from a pause aren't queued once the plugin is gone.
		wp_clear_scheduled_hook( Migrations::CATCH_UP_HOOK );
		delete_option( Migrations::CATCH_UP );
		if ( Migrations::paused() ) {
			return;
		}

		$remove = Settings::get()['uninstall'];
		$failed = 'restore' === $remove['images'] ? self::restore_images() : array();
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

		$version_failed = array();
		if ( 'keep' !== $remove['images'] || ! empty( $remove['records'] ) ) {
			// Cached pages name the versions; a browser doesn't fall back from a missing one.
			Caches::register();
			$cleanup        = Versions::delete_everywhere();
			$version_failed = is_wp_error( $cleanup ) ? null : $cleanup['failed_ids'];
			if ( null === $version_failed ) {
				error_log( 'Open Image Optimizer could not read WebP records during uninstall; attachment records were kept.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The plugin log may already have been deleted.
			} elseif ( $version_failed ) {
				error_log( 'Open Image Optimizer could not remove WebP versions for attachments: ' . implode( ', ', $version_failed ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The plugin log may already have been deleted.
			}
		}

		$left = array();
		if ( 'keep' !== $remove['images'] ) {
			self::remove_originals( $failed );
			$left = self::with_originals();
		}

		if ( ! empty( $remove['settings'] ) ) {
			delete_option( Settings::OPTION );
			delete_option( Installer::REDIRECT_OPTION );
			delete_option( ExposureProbe::OPTION );
			Diagnostics::delete_browser_reports();
		}
		if ( ! empty( $remove['queue'] ) && ! empty( $remove['logs'] ) ) {
			delete_option( Installer::SCHEMA_OPTION );
		}
		if ( ! empty( $remove['records'] ) && null !== $version_failed ) {
			// A record says which file the plugin wrote: without it, an original
			// left behind could never be put back.
			self::remove_records( array_merge( $left, $version_failed ) );
			self::remove_rewrite_markers();
		}
	}

	/**
	 * Removes markers only where no original or optimization record remains.
	 */
	private static function remove_rewrite_markers(): void {
		global $wpdb;
		$after = 0;
		do {
			$ids = array_map(
				'intval',
				$wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id LIMIT 500",
						StaleGuard::META,
						$after
					)
				)
			);
			foreach ( $ids as $id ) {
				$after = $id;
				if ( ! get_post_meta( $id, State::META, true ) && ! State::originals( $id, true ) ) {
					delete_post_meta( $id, StaleGuard::META );
				}
			}
		} while ( $ids );
	}

	/**
	 * Deletes every image's optimization record.
	 *
	 * @param int[] $except Attachments whose record stays.
	 */
	private static function remove_records( array $except ): void {
		global $wpdb;
		if ( ! $except ) {
			delete_post_meta_by_key( State::META );
			return;
		}
		$skip  = array_fill_keys( array_map( 'intval', $except ), true );
		$after = 0;
		do {
			$ids = array_map(
				'intval',
				$wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id LIMIT 500",
						State::META,
						$after
					)
				)
			);
			foreach ( $ids as $id ) {
				$after = $id;
				if ( ! isset( $skip[ $id ] ) ) {
					delete_post_meta( $id, State::META );
				}
			}
		} while ( $ids );
	}

	/**
	 * Puts every image's originals back, as "Put the original images back
	 * now" does, with as much time as the host allows. The plugin is
	 * deactivated, so no job runs meanwhile; the cache purges are hooked, as
	 * the plugin isn't booted. If the request still runs out of time, the
	 * plugin stays installed and deleting it again carries on.
	 *
	 * @return int[] Images that couldn't be put back.
	 */
	private static function restore_images(): array {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		Caches::register();
		return RestoreAll::all()['failed_ids'];
	}

	/**
	 * Deletes every original and what the store left on disk.
	 *
	 * @param int[] $except Attachments whose originals stay.
	 * @return bool Whether all are gone; a file that can't be deleted keeps
	 *              its manifest entry, the directory and the options, and a
	 *              file no manifest lists keeps the directory, its guards
	 *              and the folder name.
	 */
	private static function remove_originals( array $except ): bool {
		OriginalStore::purge_all( $except );
		if ( self::with_originals() ) {
			return false;
		}
		delete_option( OriginalStore::USAGE_OPTION );
		if ( ! OriginalStore::remove_empty_dirs() ) {
			// Files no manifest lists are left: keep the name, so the folder
			// can still be found.
			return false;
		}
		delete_option( OriginalStore::SUFFIX_OPTION );
		return true;
	}

	/**
	 * Images that still have originals.
	 *
	 * @return int[] Attachment IDs.
	 */
	private static function with_originals(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", State::ORIGINALS_META ) ) );
	}
}
