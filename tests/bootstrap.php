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
		require dirname( __DIR__ ) . '/open-image-optimizer.php';
	}
);

// This run's uploads go to their own folder inside the site's (named in
// tests/wp-tests-config.php), so overlapping runs and the dev site's own
// files never meet. Early, so tests' own upload_dir filters apply after it.
tests_add_filter(
	'upload_dir',
	static function ( array $dirs ): array {
		$root = WP_CONTENT_DIR . '/uploads';
		foreach ( array( 'path', 'basedir' ) as $key ) {
			if ( str_starts_with( $dirs[ $key ], $root ) ) {
				$dirs[ $key ] = $root . '/' . OPEN_OPTIMIZER_TESTS_UPLOADS . substr( $dirs[ $key ], strlen( $root ) );
			}
		}
		foreach ( array( 'url', 'baseurl' ) as $key ) {
			$dirs[ $key ] = (string) preg_replace( '#/wp-content/uploads(?=/|$)#', '/wp-content/uploads/' . OPEN_OPTIMIZER_TESTS_UPLOADS, $dirs[ $key ], 1 );
		}
		return $dirs;
	},
	1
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
require __DIR__ . '/php/ProbeFixtures.php';
