<?php
/**
 * Originals exposure probe tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Originals\ExposureProbe;
use OpenOptimizer\Originals\OriginalStore;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Originals\ExposureProbe
 */
class ExposureProbeTest extends WP_UnitTestCase {

	use UploadsFixtures;
	use ProbeFixtures;

	public function test_outside_every_served_directory_is_protected(): void {
		add_filter( 'open_optimizer_originals_dir', static fn() => get_temp_dir() . 'oo-private' );
		$this->with_document_root( ABSPATH, fn() => $this->assertSame( 'protected', ExposureProbe::exposure()['status'] ) );
		$this->with_document_root( '', fn() => $this->assertSame( 'unknown', ExposureProbe::exposure()['status'], 'Without a document root it cannot be known.' ) );
	}

	public function test_a_directory_under_the_document_root_is_probed(): void {
		$root = realpath( get_temp_dir() );
		add_filter( 'open_optimizer_originals_dir', static fn() => $root . '/oo-private-' . getmypid() );
		$this->fake_server( true );
		try {
			$this->with_document_root(
				(string) $root,
				function () {
					$exposure = ExposureProbe::exposure();
					$this->assertSame( 'exposed', $exposure['status'] );
					$this->assertStringStartsWith( home_url( '/oo-private-' ), (string) $exposure['url'] );
				}
			);
		} finally {
			// The guard files, then the directory.
			foreach ( array_diff( (array) scandir( OriginalStore::dir() ), array( '.', '..' ) ) as $file ) {
				wp_delete_file( OriginalStore::dir() . '/' . $file );
			}
			rmdir( OriginalStore::dir() );
		}
	}

	public function test_an_uploads_cdn_is_never_probed(): void {
		add_filter(
			'upload_dir',
			static function ( array $dirs ): array {
				$dirs['baseurl'] = 'https://cdn.example.com/uploads';
				return $dirs;
			}
		);
		$urls = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$urls ) {
				$urls[] = $url;
				return new \WP_Error( 'blocked', 'blocked' );
			},
			10,
			3
		);
		ExposureProbe::exposure();
		$this->assertCount( 1, $urls );
		$this->assertStringStartsWith( site_url( '/' ), $urls[0], 'The probe goes to the site itself.' );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>|\WP_Error|array<int, array<string, mixed>>, 1: string}>
	 */
	public function probe_answers(): array {
		$answer = static fn( int $code, string $body = '', string $location = '' ): array => array(
			'headers'  => $location ? array( 'location' => $location ) : array(),
			'body'     => $body,
			'response' => array( 'code' => $code ),
			'cookies'  => array(),
		);
		$host   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return array(
			'forbidden'       => array( $answer( 403 ), 'protected' ),
			'not found'       => array( $answer( 404 ), 'protected' ),
			'server error'    => array( $answer( 500 ), 'unknown' ),
			'login page'      => array( $answer( 200, '<html>Log in</html>' ), 'unknown' ),
			'redirect'        => array( $answer( 302 ), 'unknown' ),
			'to this site'    => array( array( $answer( 301, '', home_url( '/elsewhere' ) ), $answer( 403 ) ), 'protected' ),
			'to https'        => array( array( $answer( 301, '', 'https://' . $host . '/elsewhere' ), $answer( 403 ) ), 'protected' ),
			'to other port'   => array( array( $answer( 302, '', 'http://' . $host . ':6379/' ), $answer( 403 ) ), 'unknown' ),
			'with userinfo'   => array( array( $answer( 302, '', 'http://user:pass@' . $host . '/probe.jpg' ), $answer( 403 ) ), 'unknown' ),
			'non-http scheme' => array( array( $answer( 302, '', 'file://' . $host . '/etc/passwd' ), $answer( 403 ) ), 'unknown' ),
			'with backslash'  => array( array( $answer( 302, '', 'http://' . $host . '\\evil.example/' ), $answer( 403 ) ), 'unknown' ),
			'to elsewhere'    => array( array( $answer( 302, '', 'https://example.com/probe.jpg' ), $answer( 403 ) ), 'unknown' ),
			'no answer'       => array( new \WP_Error( 'http_request_failed', 'timeout' ), 'unknown' ),
		);
	}

	/**
	 * @dataProvider probe_answers
	 *
	 * @param array<string, mixed>|\WP_Error|array<int, array<string, mixed>> $answer Loopback response, or one per request.
	 * @param string                                                          $status Expected exposure status.
	 */
	public function test_only_a_denial_counts_as_protected( $answer, string $status ): void {
		$answers = is_array( $answer ) && isset( $answer[0] ) ? $answer : array( $answer );
		$urls    = array();
		$limits  = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $request, $url ) use ( &$answers, &$urls, &$limits ) {
				$urls[]   = $url;
				$limits[] = $request['limit_response_size'] ?? null;
				return 0 === $request['redirection'] ? array_shift( $answers ) : new \WP_Error( 'unexpected', 'Redirects are followed by hand.' );
			},
			10,
			3
		);
		$this->assertSame( $status, ExposureProbe::exposure()['status'] );
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		foreach ( $urls as $url ) {
			$this->assertSame( $host, strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), 'Only this site is requested.' );
			$this->assertNull( wp_parse_url( $url, PHP_URL_PORT ), 'Only default ports are requested.' );
		}
		$this->assertSame( array_fill( 0, count( $limits ), 65536 ), $limits, 'Response body size is capped.' );
	}

	public function test_exposure_url_resolves_symlinks_in_originals_dir(): void {
		$uploads  = wp_get_upload_dir()['basedir'];
		$real_dir = $uploads . '/oo-real-orig-' . wp_generate_password( 8, false );
		$link_dir = $this->temp_path( 'symlink-to-webroot-orig' );
		wp_mkdir_p( $real_dir );
		$this->assertTrue( symlink( $real_dir, $link_dir ) );
		$filter = static fn(): string => $link_dir;
		add_filter( 'open_optimizer_originals_dir', $filter );
		try {
			$url = ExposureProbe::url();
			$this->assertNotNull( $url, 'Symlinked originals dir inside webroot must still be detected as web-reachable.' );
			$this->assertStringEndsWith( '/' . wp_basename( $real_dir ), $url );
		} finally {
			remove_filter( 'open_optimizer_originals_dir', $filter );
			if ( is_link( $link_dir ) ) {
				unlink( $link_dir );
			}
			if ( is_dir( $real_dir ) ) {
				rmdir( $real_dir );
			}
		}
	}

	public function test_nginx_rule_matches_the_configured_directory(): void {
		$this->assertStringContainsString( 'location ~ /open-optimizer-originals- {', ExposureProbe::nginx_rule() );

		add_filter( 'open_optimizer_originals_dir', static fn() => wp_get_upload_dir()['basedir'] . '/private-originals' );
		$path = (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
		$this->assertSame( "location ^~ {$path}/private-originals/ {\n\tdeny all;\n}", ExposureProbe::nginx_rule() );
	}
}
