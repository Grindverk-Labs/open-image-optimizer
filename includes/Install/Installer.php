<?php
/**
 * Database schema and activation.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Install;

use OpenOptimizer\Log\Retention;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades per-site tables. On multisite every site gets its own
 * tables and settings.
 */
final class Installer {

	public const SCHEMA_VERSION = 6;

	public const SCHEMA_OPTION = 'open_optimizer_schema_version';

	public const REDIRECT_OPTION = 'open_optimizer_activation_redirect';

	/**
	 * Table names without the site prefix.
	 */
	public const TABLES = array( 'oo_jobs', 'oo_job_items', 'oo_log', 'oo_bulk_runs', 'oo_bulk_items' );

	/**
	 * Hooks schema upgrades and multisite site lifecycle events.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		// The runner's requests too: a tab left open across an update works
		// through REST without loading an admin page.
		add_action( 'rest_api_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'wp_initialize_site', array( self::class, 'on_initialize_site' ), 200 );
		add_filter( 'wpmu_drop_tables', array( self::class, 'drop_tables_for_site' ), 10, 2 );
	}

	/**
	 * Activation callback.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( bool $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install();
				restore_current_blog();
			}
			return;
		}

		self::install();
		update_option( self::REDIRECT_OPTION, get_current_user_id(), false );
	}

	/**
	 * Installs tables on a new site when the plugin is network-active.
	 *
	 * @param \WP_Site $site New site.
	 */
	public static function on_initialize_site( \WP_Site $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( OPEN_OPTIMIZER_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * Adds this plugin's tables to the list WordPress drops with a site.
	 *
	 * @param string[] $tables  Tables to drop.
	 * @param int      $site_id Site being deleted.
	 * @return string[]
	 */
	public static function drop_tables_for_site( array $tables, int $site_id ): array {
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix( $site_id );
		foreach ( self::TABLES as $table ) {
			$tables[] = $prefix . $table;
		}
		return $tables;
	}

	/**
	 * Installs or upgrades when the stored schema version is behind. Also
	 * covers sites that existed before a network activation.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::SCHEMA_OPTION, 0 ) < self::SCHEMA_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates or updates tables for the current site.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$from    = (int) get_option( self::SCHEMA_OPTION, 0 );
		$charset = $wpdb->get_charset_collate();
		$jobs    = $wpdb->prefix . 'oo_jobs';
		$items   = $wpdb->prefix . 'oo_job_items';
		$log     = $wpdb->prefix . 'oo_log';
		$runs    = $wpdb->prefix . 'oo_bulk_runs';
		$bulk    = $wpdb->prefix . 'oo_bulk_items';

		// dbDelta requires two spaces before PRIMARY KEY and one field per line.
		dbDelta(
			"CREATE TABLE {$jobs} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				type varchar(20) NOT NULL,
				priority tinyint(3) unsigned NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'queued',
				owner_id bigint(20) unsigned NOT NULL,
				attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
				taken_over_from bigint(20) unsigned NOT NULL DEFAULT 0,
				run_id bigint(20) unsigned NOT NULL DEFAULT 0,
				options longtext NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY status_priority (status,priority),
				KEY run_id (run_id),
				KEY owner_id (owner_id),
				KEY owner_status (owner_id,status,priority)
			) {$charset};
			CREATE TABLE {$items} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				job_id bigint(20) unsigned NOT NULL,
				attachment_id bigint(20) unsigned NOT NULL,
				file_key text NOT NULL,
				file_path text NOT NULL,
				fingerprint varchar(64) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'queued',
				attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				lease_owner bigint(20) unsigned NOT NULL DEFAULT 0,
				lease_token char(32) NOT NULL DEFAULT '',
				lease_expires datetime DEFAULT NULL,
				width int(10) unsigned NOT NULL DEFAULT 0,
				height int(10) unsigned NOT NULL DEFAULT 0,
				result longtext DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY job_status (job_id,status),
				KEY attachment_id (attachment_id),
				KEY lease_expires (lease_expires),
				KEY status_lease (status,lease_expires)
			) {$charset};
			CREATE TABLE {$log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				job_id bigint(20) unsigned NOT NULL DEFAULT 0,
				run_id bigint(20) unsigned NOT NULL DEFAULT 0,
				attachment_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				taken_over_from bigint(20) unsigned NOT NULL DEFAULT 0,
				outcome varchar(20) NOT NULL,
				reason varchar(191) NOT NULL DEFAULT '',
				source_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
				optimized_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
				settings longtext DEFAULT NULL,
				elapsed_ms int(10) unsigned NOT NULL DEFAULT 0,
				files longtext DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY user_id (user_id),
				KEY attachment_id (attachment_id),
				KEY run_id (run_id),
				KEY outcome (outcome)
			) {$charset};
			CREATE TABLE {$runs} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				owner_id bigint(20) unsigned NOT NULL,
				taken_over_from bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'running',
				scope varchar(20) NOT NULL,
				options longtext NOT NULL,
				total int(10) unsigned NOT NULL DEFAULT 0,
				files_done int(10) unsigned NOT NULL DEFAULT 0,
				files_skipped int(10) unsigned NOT NULL DEFAULT 0,
				files_failed int(10) unsigned NOT NULL DEFAULT 0,
				bytes_saved bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				finished_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY status (status)
			) {$charset};
			CREATE TABLE {$bulk} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				run_id bigint(20) unsigned NOT NULL,
				attachment_id bigint(20) unsigned NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'waiting',
				job_id bigint(20) unsigned NOT NULL DEFAULT 0,
				reason varchar(191) NOT NULL DEFAULT '',
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY run_attachment (run_id,attachment_id),
				KEY run_status (run_id,status),
				KEY job_id (job_id),
				KEY attachment_id (attachment_id)
			) {$charset};"
		);

		if ( $from && $from < 6 ) {
			self::rename_backups();
		}
		OriginalStore::suffix(); // Settle the originals folder name before any request needs it.
		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
		Retention::schedule();
	}

	/**
	 * Schema 6: "backups" became "original copies". Moves the options, the
	 * manifests, the settings and recorded reasons to the new names. The
	 * folder keeps its old name, since server rules written for it (the
	 * nginx deny rule Site Health suggests) name it. Safe to run again.
	 */
	private static function rename_backups(): void {
		global $wpdb;

		OriginalStore::suffix(); // Adopts the old folder name.
		delete_option( OriginalStore::LEGACY_SUFFIX_OPTION );
		$options = array(
			'open_optimizer_backup_bytes'    => OriginalStore::USAGE_OPTION,
			'open_optimizer_backup_exposure' => OriginalStore::EXPOSURE_OPTION,
		);
		foreach ( $options as $old => $new ) {
			$value = get_option( $old );
			if ( false !== $value ) {
				update_option( $new, $value, false );
				delete_option( $old );
			}
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-time renames; the meta cache is cleared below.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", '_open_optimizer_backups' ) );
		$wpdb->update( $wpdb->postmeta, array( 'meta_key' => State::ORIGINALS_META ), array( 'meta_key' => '_open_optimizer_backups' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-time rename.
		foreach ( $ids as $id ) {
			wp_cache_delete( (int) $id, 'post_meta' );
		}

		$reasons = array(
			'backup-missing' => 'original-missing',
			'backup-failed'  => 'original-failed',
			'no-backup'      => 'no-original',
		);
		$log     = $wpdb->prefix . 'oo_log';
		$items   = $wpdb->prefix . 'oo_job_items';
		foreach ( $reasons as $old => $new ) {
			$wpdb->update( $log, array( 'reason' => $new ), array( 'reason' => $old ) );
			$wpdb->update( $wpdb->prefix . 'oo_bulk_items', array( 'reason' => $new ), array( 'reason' => $old ) );
			// Per-file reasons inside the JSON columns.
			$like = '%' . $wpdb->esc_like( '"' . $old . '"' ) . '%';
			$wpdb->query( $wpdb->prepare( "UPDATE {$log} SET files = REPLACE(files, %s, %s) WHERE files LIKE %s", '"' . $old . '"', '"' . $new . '"', $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
			$wpdb->query( $wpdb->prepare( "UPDATE {$items} SET result = REPLACE(result, %s, %s) WHERE result LIKE %s", '"' . $old . '"', '"' . $new . '"', $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		}
		// phpcs:enable

		$settings = get_option( Settings::OPTION );
		if ( is_array( $settings ) ) {
			if ( array_key_exists( 'backups', $settings ) ) {
				$settings['keep_originals'] = $settings['backups'];
				unset( $settings['backups'] );
			}
			if ( isset( $settings['uninstall'] ) && is_array( $settings['uninstall'] ) && array_key_exists( 'backups', $settings['uninstall'] ) ) {
				$settings['uninstall']['originals'] = $settings['uninstall']['backups'];
				unset( $settings['uninstall']['backups'] );
			}
			update_option( Settings::OPTION, $settings );
		}
	}
}
