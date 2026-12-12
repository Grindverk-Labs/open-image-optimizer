<?php
/**
 * Original copies store tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\SiteHealth;
use OpenOptimizer\Originals\ExposureProbe;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Originals\OriginalStore
 * @covers \OpenOptimizer\Admin\SiteHealth
 * @covers \OpenOptimizer\Media\Disk
 */
class OriginalStoreTest extends WP_UnitTestCase {

	use UploadsFixtures;

	public function test_directory_has_a_stable_random_name_and_guards(): void {
		$dir = OriginalStore::dir();
		$this->assertMatchesRegularExpression( '#/open-optimizer-originals-[a-z0-9]{24}$#', $dir );
		$this->assertStringStartsWith( wp_normalize_path( wp_get_upload_dir()['basedir'] ), $dir );
		$this->assertSame( $dir, OriginalStore::dir() );

		$this->assertTrue( OriginalStore::ensure_dir() );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( "$dir/.htaccess" ) );
		$this->assertStringContainsString( 'accessType="Deny"', (string) file_get_contents( "$dir/web.config" ) );
		$this->assertFileExists( "$dir/index.php" );

		add_filter( 'open_optimizer_originals_dir', static fn() => '/srv/private/copies/' );
		$this->assertSame( '/srv/private/copies', OriginalStore::dir() );
	}

	public function test_copy_is_byte_identical_and_never_overwritten(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$sha1 = sha1_file( $file['path'] );

		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		$copy = OriginalStore::path( $file['key'] );
		$this->assertSame( $sha1, sha1_file( $copy ) );
		$this->assertSame( OriginalStore::dir() . '/' . $file['key'], $copy );

		$entry = State::originals( $id )[ $file['key'] ];
		$this->assertSame( $sha1, $entry['sha1'] );
		$this->assertSame( filesize( $copy ), $entry['bytes'] );
		$this->assertSame( $entry['bytes'], OriginalStore::usage() );

		file_put_contents( $file['path'], 'changed' );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		$this->assertSame( $sha1, sha1_file( $copy ), 'An existing copy is kept.' );
		$this->assertSame( $entry['bytes'], OriginalStore::usage() );

		$file = $this->first_file( $id );
		$this->assertSame( $copy, OriginalStore::source_for( $file ) );
	}

	public function test_restore_puts_originals_back_and_keeps_copies(): void {
		$id       = $this->upload( 'photo.jpg' );
		$original = array();
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$original[ $key ] = sha1_file( $file['path'] );
			OriginalStore::keep( $id, $file );
			file_put_contents( $file['path'], 'optimized ' . $key );
			State::record_file( $id, $key, array( 'optimized_sha1' => sha1_file( $file['path'] ) ) );
		}
		$purged = array();
		add_action(
			'open_optimizer_purge_cache',
			static function ( $attachment_id, $urls ) use ( &$purged ): void {
				$purged = $urls;
			},
			10,
			2
		);

		$result = OriginalStore::restore( $id );

		$this->assertEqualsCanonicalizing( array_keys( $original ), $result['restored'] );
		$this->assertSame( array(), $result['failed'] );
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$this->assertSame( $original[ $key ], sha1_file( $file['path'] ), $key );
			$this->assertNull( $file['optimized'] );
			$this->assertNotNull( $file['original'], 'Copies are kept after restore (S8).' );
		}
		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( filesize( get_attached_file( $id ) ), $meta['filesize'] );
		$this->assertContains( wp_get_attachment_url( $id ), $purged );
		$this->assertSame( 1, did_action( 'open_optimizer_restored' ) );
	}

	public function test_purge_keeps_files_and_frees_usage(): void {
		$a = $this->upload( 'photo.jpg' );
		$b = $this->upload( 'graphic-alpha.png' );
		foreach ( array( $a, $b ) as $id ) {
			foreach ( FileSet::for_attachment( $id ) as $file ) {
				OriginalStore::keep( $id, $file );
			}
		}
		$file  = $this->first_file( $a );
		$total = OriginalStore::usage();

		$freed = OriginalStore::purge( $a )['freed'];
		$this->assertGreaterThan( 0, $freed );
		$this->assertSame( $total - $freed, OriginalStore::usage() );
		$this->assertFileDoesNotExist( OriginalStore::path( $file['key'] ) );
		$this->assertFileExists( $file['path'] );
		$this->assertSame( array(), State::originals( $a ) );

		$this->assertSame( 1, OriginalStore::purge_all() );
		$this->assertSame( 0, OriginalStore::usage() );
		$this->assertSame( array(), State::originals( $b ) );
	}

	public function test_deleting_the_attachment_removes_its_copies(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		OriginalStore::keep( $id, $file );

		wp_delete_attachment( $id, true );
		$this->assertFileDoesNotExist( OriginalStore::path( $file['key'] ) );
		$this->assertSame( 0, OriginalStore::usage() );
	}

	public function test_each_site_has_its_own_directory(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$main = OriginalStore::dir();
		switch_to_blog( self::factory()->blog->create() );
		$other = OriginalStore::dir();
		restore_current_blog();
		$this->assertNotSame( dirname( $main ), dirname( $other ) );
		$this->assertNotSame( wp_basename( $main ), wp_basename( $other ) );
	}

	/**
	 * Answers loopback requests as a server that serves (or refuses) files.
	 *
	 * @param bool $serves Whether files in the copy directory are served.
	 */
	private function fake_server( bool $serves ): void {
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

	public function test_site_health_flags_exposed_copies(): void {
		$this->fake_server( true );
		$result = SiteHealth::run();
		// Kept for Site Health › Info, which doesn't run the check itself.
		$this->assertSame( 'exposed', ExposureProbe::last_exposure()['status'] );
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'deny all;', $result['description'] );
		$this->assertStringContainsString( 'OPEN_OPTIMIZER_ORIGINALS_DIR', $result['description'] );
		// Setting the constant alone leaves the copies behind: say what to move, and where on multisite.
		$this->assertStringContainsString( 'move everything in <code>' . OriginalStore::display_dir() . '</code>', $result['description'] );
		$this->assertStringStartsWith( 'wp-content/uploads/', OriginalStore::display_dir() );
		if ( is_multisite() ) {
			$this->assertStringContainsString( '<code>site-' . get_current_blog_id() . '</code>', $result['description'] );
		} else {
			$this->assertSame( '', OriginalStore::site_subfolder() );
		}
		$this->assertSame( array( '.htaccess', 'index.php', 'web.config' ), $this->listing(), 'The probe is removed.' );
	}

	public function test_site_health_says_to_change_the_filter_that_sets_the_folder(): void {
		$root = realpath( get_temp_dir() );
		add_filter( 'open_optimizer_originals_dir', static fn() => $root . '/oo-private-' . getmypid() );
		$this->fake_server( true );
		try {
			$this->with_document_root(
				(string) $root,
				function () {
					$result = SiteHealth::run();
					$this->assertSame( 'critical', $result['status'] );
					// The filter overrides the constant: setting the constant would change nothing.
					$this->assertStringContainsString( 'move everything in <code>' . OriginalStore::display_dir() . '</code>', $result['description'] );
					$this->assertStringContainsString( 'change the <code>open_optimizer_originals_dir</code> filter', $result['description'] );
					$this->assertStringNotContainsString( 'OPEN_OPTIMIZER_ORIGINALS_DIR', $result['description'] );
				}
			);
		} finally {
			foreach ( array_diff( (array) scandir( OriginalStore::dir() ), array( '.', '..' ) ) as $file ) {
				wp_delete_file( OriginalStore::dir() . '/' . $file );
			}
			rmdir( OriginalStore::dir() );
		}
	}

	public function test_copies_left_in_the_default_folder_are_reported(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		$default = OriginalStore::display_dir();
		$this->assertSame( '', OriginalStore::leftover_dir(), 'The folder in use is not left over.' );
		$this->assertArrayNotHasKey( SiteHealth::LEFTOVER_TEST, SiteHealth::add_test( array() )['direct'] ?? array() );

		$moved = static fn() => get_temp_dir() . 'oo-moved-' . getmypid();
		add_filter( 'open_optimizer_originals_dir', $moved );
		try {
			$this->assertSame( $default, OriginalStore::leftover_dir() );
			$this->assertArrayHasKey( SiteHealth::LEFTOVER_TEST, SiteHealth::add_test( array() )['direct'] );
			$result = SiteHealth::run_leftover();
			$this->assertSame( 'recommended', $result['status'] );
			$this->assertStringContainsString( "still in <code>$default</code>", $result['description'] );
			$this->assertStringContainsString( 'Move everything in it to <code>' . OriginalStore::display_dir() . '</code>', $result['description'] );

			// Once only the guard files are left, nothing is reported.
			remove_filter( 'open_optimizer_originals_dir', $moved );
			OriginalStore::purge( $id );
			OriginalStore::ensure_dir();
			add_filter( 'open_optimizer_originals_dir', $moved );
			$this->assertSame( '', OriginalStore::leftover_dir() );
		} finally {
			remove_filter( 'open_optimizer_originals_dir', $moved );
		}
	}

	public function test_site_health_passes_when_refused(): void {
		$this->fake_server( false );
		$this->assertSame( 'good', SiteHealth::run()['status'] );
		$this->assertStringStartsWith( wp_get_upload_dir()['baseurl'] . '/open-optimizer-originals-', (string) ExposureProbe::exposure()['url'] );
	}

	/**
	 * Runs `$test` with the given document root.
	 *
	 * @param string   $root Document root ('' for none).
	 * @param callable $test Test.
	 */
	private function with_document_root( string $root, callable $test ): void {
		$saved                    = $_SERVER['DOCUMENT_ROOT'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved and put back as is.
		$_SERVER['DOCUMENT_ROOT'] = $root; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Test setup.
		try {
			$test();
		} finally {
			$_SERVER['DOCUMENT_ROOT'] = $saved;
		}
	}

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
	 * Files in the copy directory.
	 *
	 * @return string[]
	 */
	private function listing(): array {
		$names = array_values( array_diff( (array) scandir( OriginalStore::dir() ), array( '.', '..' ) ) );
		sort( $names );
		return $names;
	}

	public function test_an_unrecorded_copy_file_is_adopted_not_overwritten(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$target = OriginalStore::path( $file['key'] );
		wp_mkdir_p( dirname( $target ) );
		file_put_contents( $target, 'earlier copy' );

		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		$this->assertSame( 'earlier copy', file_get_contents( $target ) );
		$this->assertSame( sha1( 'earlier copy' ), State::originals( $id )[ $file['key'] ]['sha1'] );
	}

	public function test_restore_leaves_files_changed_since_optimization(): void {
		$id    = $this->upload( 'photo.jpg' );
		$files = FileSet::for_attachment( $id );
		foreach ( $files as $key => $file ) {
			OriginalStore::keep( $id, $file );
			file_put_contents( $file['path'], 'optimized' );
			State::record_file( $id, $key, array( 'optimized_sha1' => sha1( 'optimized' ) ) );
		}
		$keys = array_keys( $files );
		// WordPress regenerated one size after optimization.
		$regenerated = $files[ $keys[1] ]['path'];
		file_put_contents( $regenerated, 'regenerated thumbnail' );

		$result = OriginalStore::restore( $id );

		$this->assertSame( array( $keys[1] ), $result['skipped'] );
		$this->assertSame( 'regenerated thumbnail', file_get_contents( $regenerated ) );
		$this->assertSame( $files[ $keys[0] ]['fingerprint'], sha1_file( $files[ $keys[0] ]['path'] ) );
		$this->assertSame( array(), OriginalStore::restore( $id )['restored'], 'Restored files are not rewritten.' );
	}

	public function test_purge_counts_copies_whose_file_is_gone(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		OriginalStore::keep( $id, $file );
		wp_delete_file( OriginalStore::path( $file['key'] ) );

		OriginalStore::purge( $id );
		$this->assertSame( 0, OriginalStore::usage() );
	}

	public function test_concurrent_first_requests_agree_on_the_directory_name(): void {
		global $wpdb;
		delete_option( OriginalStore::SUFFIX_OPTION );
		$this->assertFalse( get_option( OriginalStore::SUFFIX_OPTION ) ); // Cached as missing.

		// Another request saved its name after this one looked.
		$winner = str_repeat( 'a', 24 );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulates another request.
			$wpdb->options,
			array(
				'option_name'  => OriginalStore::SUFFIX_OPTION,
				'option_value' => $winner,
				'autoload'     => 'off',
			)
		);

		$this->assertSame( $winner, OriginalStore::suffix() );
		$this->assertStringEndsWith( '-' . $winner, OriginalStore::dir() );
	}

	public function test_restore_leaves_a_same_size_edit_alone(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		OriginalStore::keep( $id, $file );
		file_put_contents( $file['path'], 'optimized-A' );
		State::record_file( $id, $file['key'], array( 'optimized_sha1' => sha1( 'optimized-A' ) ) );
		file_put_contents( $file['path'], 'optimized-B' ); // Edited later, same size.

		$this->assertSame( array( $file['key'] ), OriginalStore::restore( $id )['skipped'] );
		$this->assertSame( 'optimized-B', file_get_contents( $file['path'] ) );
	}

	public function test_a_damaged_or_missing_copy_blocks_replacement(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );

		file_put_contents( OriginalStore::path( $file['key'] ), 'damaged' );
		$this->assertFalse( OriginalStore::keep( $id, $file ) );
		wp_delete_file( OriginalStore::path( $file['key'] ) );
		$this->assertFalse( OriginalStore::keep( $id, $file ) );
	}

	public function test_copies_that_cannot_be_deleted_stay_tracked(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		OriginalStore::keep( $id, $file );
		$dir   = dirname( OriginalStore::path( $file['key'] ) );
		$usage = OriginalStore::usage();
		chmod( $dir, 0555 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Simulates a file that can't be deleted.
		try {
			$result = OriginalStore::purge( $id );
			$this->assertSame( array( $file['key'] ), $result['kept'] );
			$this->assertSame( 0, $result['freed'] );
			$this->assertArrayHasKey( $file['key'], State::originals( $id ) );
			$this->assertSame( $usage, OriginalStore::usage() );

			$this->assertSame( 1, OriginalStore::purge_all(), 'Each attachment is visited once.' );
			$this->assertSame( $usage, OriginalStore::usage(), 'Usage is recalculated from what remains.' );
		} finally {
			chmod( $dir, 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions.
		}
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

	public function test_exposure_probe_blocks_metadata_and_ipv4_mapped_ipv6_addresses(): void {
		$blocked_hosts = array(
			'http://169.254.169.254',
			'http://[::ffff:169.254.169.254]',
			'http://[::ffff:100.100.100.200]',
			'http://[fd00:ec2::254]',
		);
		foreach ( $blocked_hosts as $origin ) {
			$replace = static fn( string $url ): string => preg_replace( '#^https?://[^/]+#', $origin, $url );
			$upload  = static function ( array $dirs ) use ( $replace ): array {
				$dirs['baseurl'] = $replace( (string) $dirs['baseurl'] );
				return $dirs;
			};
			add_filter( 'home_url', $replace );
			add_filter( 'site_url', $replace );
			add_filter( 'upload_dir', $upload );
			try {
				$this->assertNull( ExposureProbe::url(), "Blocked metadata origin {$origin} must not be probed." );
			} finally {
				remove_filter( 'home_url', $replace );
				remove_filter( 'site_url', $replace );
				remove_filter( 'upload_dir', $upload );
			}
		}
	}

	public function test_nginx_rule_matches_the_configured_directory(): void {
		$this->assertStringContainsString( 'location ~ /open-optimizer-originals- {', ExposureProbe::nginx_rule() );

		add_filter( 'open_optimizer_originals_dir', static fn() => wp_get_upload_dir()['basedir'] . '/private-originals' );
		$path = (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
		$this->assertSame( "location ^~ {$path}/private-originals/ {\n\tdeny all;\n}", ExposureProbe::nginx_rule() );
	}

	public function test_remove_empty_parents_refuses_traversal_keys(): void {
		$outside = wp_get_upload_dir()['basedir'] . '/oo-outside-' . wp_generate_password( 8, false );
		wp_mkdir_p( $outside );
		OriginalStore::ensure_dir();
		try {
			OriginalStore::remove_empty_parents( array( '../' . wp_basename( $outside ) . '/photo.jpg' ) );
			$this->assertDirectoryExists( $outside, 'Traversal key must not remove directories outside originals.' );
		} finally {
			if ( is_dir( $outside ) ) {
				rmdir( $outside );
			}
		}
	}

	public function test_ensure_dir_fails_when_guards_cannot_be_written(): void {
		$ro = $this->temp_path( 'ro-originals' );
		mkdir( $ro, 0555 );
		$filter = static fn(): string => $ro;
		add_filter( 'open_optimizer_originals_dir', $filter );
		try {
			$this->assertFalse( OriginalStore::ensure_dir() );
		} finally {
			remove_filter( 'open_optimizer_originals_dir', $filter );
			chmod( $ro, 0755 );
			rmdir( $ro );
		}

		// A directory occupying a guard path must also cause ensure_dir() to fail.
		$dir_guard = $this->temp_path( 'dir-guard-originals' );
		mkdir( $dir_guard . '/.htaccess', 0755, true );
		$guard_filter = static fn(): string => $dir_guard;
		add_filter( 'open_optimizer_originals_dir', $guard_filter );
		try {
			$this->assertFalse( OriginalStore::ensure_dir() );
		} finally {
			remove_filter( 'open_optimizer_originals_dir', $guard_filter );
			rmdir( $dir_guard . '/.htaccess' );
			rmdir( $dir_guard );
		}
	}

	public function test_keep_refuses_unsafe_keys_and_symlink_targets(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$this->assertFalse( OriginalStore::keep( $id, array( 'key' => '../escape.jpg' ) + $file ) );

		$outside = $this->temp_path( 'target.jpg' );
		file_put_contents( $outside, 'outside' );
		OriginalStore::ensure_dir();
		$target = OriginalStore::path( $file['key'] );
		wp_mkdir_p( dirname( $target ) );
		$this->assertTrue( symlink( $outside, $target ) );
		try {
			$this->assertFalse( OriginalStore::keep( $id, $file ) );
			$this->assertSame( array(), State::originals( $id, true ) );
		} finally {
			if ( is_link( $target ) ) {
				unlink( $target );
			}
		}
	}

	public function test_disk_replace_refuses_symlink_source_and_dest(): void {
		$real = $this->temp_path( 'real.jpg' );
		$dest = $this->temp_path( 'dest.jpg' );
		file_put_contents( $real, 'real-bytes' );
		file_put_contents( $dest, 'dest-bytes' );

		$src_link  = $this->temp_path( 'src-link.jpg' );
		$dest_link = $this->temp_path( 'dest-link.jpg' );
		$this->assertTrue( symlink( $real, $src_link ) );
		$this->assertTrue( symlink( $dest, $dest_link ) );
		try {
			$this->assertFalse( \OpenOptimizer\Media\Disk::replace( $src_link, $dest ) );
			$this->assertFalse( \OpenOptimizer\Media\Disk::replace( $real, $dest_link ) );
			$this->assertSame( 'dest-bytes', file_get_contents( $dest ) );
			$this->assertTrue( \OpenOptimizer\Media\Disk::replace( $real, $dest, sha1( 'real-bytes' ) ) );
			$this->assertSame( 'real-bytes', file_get_contents( $dest ) );
		} finally {
			foreach ( array( $src_link, $dest_link ) as $link ) {
				if ( is_link( $link ) ) {
					unlink( $link );
				}
			}
		}
	}
}
