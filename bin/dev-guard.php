<?php
/**
 * Plugin Name: Open Image Optimizer dev guard
 * Description: Dev site only. Stops deleting Open Image Optimizer from the Plugins screen or WP-CLI: its folder is the git checkout. Deactivating still works. Remove this file to allow deletion.
 *
 * Copy bin/dev-guard.php to wp-content/mu-plugins/oo-dev-guard.php. Don't link
 * it: on a branch without the file, the guard would be off.
 *
 * @package OpenOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stops the deletion before anything is removed.
 *
 * @param string $plugin_file Plugin basename.
 */
function open_optimizer_dev_guard( $plugin_file ) {
	// By folder, so renaming the main file can't turn the guard off.
	if ( ! in_array( dirname( $plugin_file ), array( 'open-image-optimizer', 'open-optimizer' ), true ) ) {
		return;
	}
	wp_die(
		esc_html( 'Open Image Optimizer is the git checkout on this dev site, so it cannot be deleted here. Deactivate it instead, or remove wp-content/mu-plugins/oo-dev-guard.php first.' ),
		esc_html( 'Deletion blocked' ),
		array( 'response' => 403 )
	);
}

// Before its uninstall.php runs (which deletes data), then before its files go.
add_action( 'pre_uninstall_plugin', 'open_optimizer_dev_guard', 1 );
add_action( 'delete_plugin', 'open_optimizer_dev_guard', 1 );
