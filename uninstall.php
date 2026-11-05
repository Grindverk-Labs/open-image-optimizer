<?php
/**
 * Uninstall: removes only the data the administrator chose to remove
 * (Settings › uninstall options). Everything is kept by default.
 *
 * @package OpenOptimizer
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes the chosen data for the current site.
 */
function open_optimizer_uninstall_site(): void {
	global $wpdb;

	wp_clear_scheduled_hook( 'open_optimizer_prune_logs' );

	$settings = get_option( 'open_optimizer_settings', array() );
	$remove   = is_array( $settings ) && isset( $settings['uninstall'] ) && is_array( $settings['uninstall'] )
		? $settings['uninstall']
		: array();

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dropping this plugin's own tables.
	if ( ! empty( $remove['queue'] ) ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}oo_job_items, {$wpdb->prefix}oo_jobs, {$wpdb->prefix}oo_bulk_items, {$wpdb->prefix}oo_bulk_runs" );
	}
	if ( ! empty( $remove['logs'] ) ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}oo_log" );
	}
	// phpcs:enable

	// Backup removal is added with the backup store.

	if ( ! empty( $remove['settings'] ) ) {
		delete_option( 'open_optimizer_settings' );
		delete_option( 'open_optimizer_activation_redirect' );
		if ( ! empty( $remove['queue'] ) && ! empty( $remove['logs'] ) ) {
			delete_option( 'open_optimizer_schema_version' );
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $open_optimizer_site_id ) {
		switch_to_blog( (int) $open_optimizer_site_id );
		open_optimizer_uninstall_site();
		restore_current_blog();
	}
} else {
	open_optimizer_uninstall_site();
}
