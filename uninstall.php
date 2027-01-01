<?php
/**
 * Uninstall: removes only the data the administrator chose to remove
 * (Settings › Image Optimizer › When the plugin is deleted). Everything is
 * kept by default.
 *
 * @package OpenOptimizer
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The constants and the autoloader; the plugin doesn't boot, as
// plugins_loaded has already run.
require_once __DIR__ . '/open-image-optimizer.php';

OpenOptimizer\Install\Uninstaller::run();
