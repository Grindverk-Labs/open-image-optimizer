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

// No outbound requests: one that no test answers (as the Site Health tests
// answer the loopback probe) fails the test that made it.
tests_add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre;
		}
		throw new RuntimeException( "Unanswered HTTP request to {$url}" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test failure message.
	},
	PHP_INT_MAX,
	3
);

require $tests_dir . '/includes/bootstrap.php';

require __DIR__ . '/php/UploadsFixtures.php';
