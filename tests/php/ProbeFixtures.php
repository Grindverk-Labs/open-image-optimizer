<?php
/**
 * Helpers for tests of the originals exposure probe.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Originals\OriginalStore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * A fake web server for the loopback request, and a document root to test with.
 */
trait ProbeFixtures {

	/**
	 * Answers loopback requests as a server that serves (or refuses) files.
	 *
	 * @param bool $serves Whether files in the originals directory are served.
	 */
	protected function fake_server( bool $serves ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $serves ) {
				$path = OriginalStore::dir() . '/' . wp_basename( $url );
				return array(
					'headers'  => array(),
					'body'     => $serves ? (string) file_get_contents( $path ) : 'Forbidden',
					'response' => array( 'code' => $serves ? 200 : 403 ),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
	}

	/**
	 * Runs `$test` with the given document root.
	 *
	 * @param string   $root Document root ('' for none).
	 * @param callable $test Test.
	 */
	protected function with_document_root( string $root, callable $test ): void {
		$saved                    = $_SERVER['DOCUMENT_ROOT'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved and put back as is.
		$_SERVER['DOCUMENT_ROOT'] = $root; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Test setup.
		try {
			$test();
		} finally {
			$_SERVER['DOCUMENT_ROOT'] = $saved;
		}
	}
}
