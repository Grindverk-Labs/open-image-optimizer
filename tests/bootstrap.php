<?php
/**
 * PHPUnit bootstrap.
 *
 * @package OpenOptimizer
 */

require dirname( __DIR__ ) . '/vendor/autoload.php';

putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );

$tests_dir = getenv( 'WP_PHPUNIT__DIR' );

require_once $tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/open-optimizer.php';
	}
);

require $tests_dir . '/includes/bootstrap.php';

require __DIR__ . '/php/UploadsFixtures.php';
