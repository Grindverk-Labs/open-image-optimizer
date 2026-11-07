<?php
/**
 * Backup store tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\SiteHealth;
use OpenOptimizer\Backup\BackupStore;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Backup\BackupStore
 * @covers \OpenOptimizer\Admin\SiteHealth
 * @covers \OpenOptimizer\Media\Disk
 */
class BackupStoreTest extends WP_UnitTestCase {

	use UploadsFixtures;

	public function test_directory_has_a_stable_random_name_and_guards(): void {
		$dir = BackupStore::dir();
		$this->assertMatchesRegularExpression( '#/open-optimizer-backups-[a-z0-9]{24}$#', $dir );
		$this->assertStringStartsWith( wp_normalize_path( wp_get_upload_dir()['basedir'] ), $dir );
		$this->assertSame( $dir, BackupStore::dir() );

		$this->assertTrue( BackupStore::ensure_dir() );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( "$dir/.htaccess" ) );
		$this->assertStringContainsString( 'accessType="Deny"', (string) file_get_contents( "$dir/web.config" ) );
		$this->assertFileExists( "$dir/index.php" );

		add_filter( 'open_optimizer_backup_dir', static fn() => '/srv/private/backups/' );
		$this->assertSame( '/srv/private/backups', BackupStore::dir() );
	}

	public function test_backup_is_byte_identical_and_never_overwritten(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$sha1 = sha1_file( $file['path'] );

		$this->assertTrue( BackupStore::backup( $id, $file ) );
		$backup = BackupStore::path( $file['key'] );
		$this->assertSame( $sha1, sha1_file( $backup ) );
		$this->assertSame( BackupStore::dir() . '/' . $file['key'], $backup );

		$entry = State::backups( $id )[ $file['key'] ];
		$this->assertSame( $sha1, $entry['sha1'] );
		$this->assertSame( filesize( $backup ), $entry['bytes'] );
		$this->assertSame( $entry['bytes'], BackupStore::usage() );

		file_put_contents( $file['path'], 'changed' );
		$this->assertTrue( BackupStore::backup( $id, $file ) );
		$this->assertSame( $sha1, sha1_file( $backup ), 'An existing backup is kept.' );
		$this->assertSame( $entry['bytes'], BackupStore::usage() );

		$file = $this->first_file( $id );
		$this->assertSame( $backup, BackupStore::source_for( $file ) );
	}

	public function test_restore_puts_originals_back_and_keeps_backups(): void {
		$id       = $this->upload( 'photo.jpg' );
		$original = array();
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$original[ $key ] = sha1_file( $file['path'] );
			BackupStore::backup( $id, $file );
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

		$result = BackupStore::restore( $id );

		$this->assertEqualsCanonicalizing( array_keys( $original ), $result['restored'] );
		$this->assertSame( array(), $result['failed'] );
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$this->assertSame( $original[ $key ], sha1_file( $file['path'] ), $key );
			$this->assertNull( $file['optimized'] );
			$this->assertNotNull( $file['backup'], 'Backups are kept after restore (S8).' );
		}
		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( filesize( get_attached_file( $id ) ), $meta['filesize'] );
		$this->assertContains( wp_get_attachment_url( $id ), $purged );
		$this->assertSame( 1, did_action( 'open_optimizer_restored' ) );
	}

	public function test_restore_refuses_keys_outside_uploads(): void {
		$id = $this->upload( 'photo.jpg' );
		update_post_meta( $id, State::BACKUPS_META, array( '../../escape.jpg' => array( 'sha1' => 'x' ) ) );
		$this->assertSame( array( '../../escape.jpg' ), BackupStore::restore( $id )['failed'] );
	}

	public function test_purge_keeps_files_and_frees_usage(): void {
		$a = $this->upload( 'photo.jpg' );
		$b = $this->upload( 'photo.png' );
		foreach ( array( $a, $b ) as $id ) {
			foreach ( FileSet::for_attachment( $id ) as $file ) {
				BackupStore::backup( $id, $file );
			}
		}
		$file  = $this->first_file( $a );
		$total = BackupStore::usage();

		$freed = BackupStore::purge( $a )['freed'];
		$this->assertGreaterThan( 0, $freed );
		$this->assertSame( $total - $freed, BackupStore::usage() );
		$this->assertFileDoesNotExist( BackupStore::path( $file['key'] ) );
		$this->assertFileExists( $file['path'] );
		$this->assertSame( array(), State::backups( $a ) );

		$this->assertSame( 1, BackupStore::purge_all() );
		$this->assertSame( 0, BackupStore::usage() );
		$this->assertSame( array(), State::backups( $b ) );
	}

	public function test_deleting_the_attachment_removes_its_backups(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		BackupStore::backup( $id, $file );

		wp_delete_attachment( $id, true );
		$this->assertFileDoesNotExist( BackupStore::path( $file['key'] ) );
		$this->assertSame( 0, BackupStore::usage() );
	}

	public function test_each_site_has_its_own_directory(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$main = BackupStore::dir();
		switch_to_blog( self::factory()->blog->create() );
		$other = BackupStore::dir();
		restore_current_blog();
		$this->assertNotSame( dirname( $main ), dirname( $other ) );
		$this->assertNotSame( wp_basename( $main ), wp_basename( $other ) );
	}

	/**
	 * Answers loopback requests as a server that serves (or refuses) files.
	 *
	 * @param bool $serves Whether files in the backup directory are served.
	 */
	private function fake_server( bool $serves ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $serves ) {
				$path = BackupStore::dir() . '/' . wp_basename( $url );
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

	public function test_site_health_flags_exposed_backups(): void {
		$this->fake_server( true );
		$result = SiteHealth::run();
		// Kept for Site Health › Info, which doesn't run the check itself.
		$this->assertSame( 'exposed', BackupStore::last_exposure()['status'] );
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'deny all;', $result['description'] );
		$this->assertStringContainsString( 'OPEN_OPTIMIZER_BACKUP_DIR', $result['description'] );
		$this->assertSame( array( '.htaccess', 'index.php', 'web.config' ), $this->listing(), 'The probe is removed.' );
	}

	public function test_site_health_passes_when_refused(): void {
		$this->fake_server( false );
		$this->assertSame( 'good', SiteHealth::run()['status'] );
		$this->assertStringStartsWith( wp_get_upload_dir()['baseurl'] . '/open-optimizer-backups-', (string) BackupStore::exposure()['url'] );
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
		add_filter( 'open_optimizer_backup_dir', static fn() => get_temp_dir() . 'oo-private' );
		$this->with_document_root( ABSPATH, fn() => $this->assertSame( 'protected', BackupStore::exposure()['status'] ) );
		$this->with_document_root( '', fn() => $this->assertSame( 'unknown', BackupStore::exposure()['status'], 'Without a document root it cannot be known.' ) );
	}

	public function test_a_directory_under_the_document_root_is_probed(): void {
		$root = realpath( get_temp_dir() );
		add_filter( 'open_optimizer_backup_dir', static fn() => $root . '/oo-private-' . getmypid() );
		$this->fake_server( true );
		try {
			$this->with_document_root(
				(string) $root,
				function () {
					$exposure = BackupStore::exposure();
					$this->assertSame( 'exposed', $exposure['status'] );
					$this->assertStringStartsWith( home_url( '/oo-private-' ), (string) $exposure['url'] );
				}
			);
		} finally {
			// The guard files, then the directory.
			foreach ( array_diff( (array) scandir( BackupStore::dir() ), array( '.', '..' ) ) as $file ) {
				wp_delete_file( BackupStore::dir() . '/' . $file );
			}
			rmdir( BackupStore::dir() );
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
		BackupStore::exposure();
		$this->assertCount( 1, $urls );
		$this->assertStringStartsWith( site_url( '/' ), $urls[0], 'The probe goes to the site itself.' );
	}

	/**
	 * Files in the backup directory.
	 *
	 * @return string[]
	 */
	private function listing(): array {
		$names = array_values( array_diff( (array) scandir( BackupStore::dir() ), array( '.', '..' ) ) );
		sort( $names );
		return $names;
	}

	public function test_an_unrecorded_backup_file_is_adopted_not_overwritten(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$target = BackupStore::path( $file['key'] );
		wp_mkdir_p( dirname( $target ) );
		file_put_contents( $target, 'earlier copy' );

		$this->assertTrue( BackupStore::backup( $id, $file ) );
		$this->assertSame( 'earlier copy', file_get_contents( $target ) );
		$this->assertSame( sha1( 'earlier copy' ), State::backups( $id )[ $file['key'] ]['sha1'] );
	}

	public function test_restore_leaves_files_changed_since_optimization(): void {
		$id    = $this->upload( 'photo.jpg' );
		$files = FileSet::for_attachment( $id );
		foreach ( $files as $key => $file ) {
			BackupStore::backup( $id, $file );
			file_put_contents( $file['path'], 'optimized' );
			State::record_file( $id, $key, array( 'optimized_sha1' => sha1( 'optimized' ) ) );
		}
		$keys = array_keys( $files );
		// WordPress regenerated one size after optimization.
		$regenerated = $files[ $keys[1] ]['path'];
		file_put_contents( $regenerated, 'regenerated thumbnail' );

		$result = BackupStore::restore( $id );

		$this->assertSame( array( $keys[1] ), $result['skipped'] );
		$this->assertSame( 'regenerated thumbnail', file_get_contents( $regenerated ) );
		$this->assertSame( $files[ $keys[0] ]['fingerprint'], sha1_file( $files[ $keys[0] ]['path'] ) );
		$this->assertSame( array(), BackupStore::restore( $id )['restored'], 'Restored files are not rewritten.' );
	}

	public function test_purge_counts_backups_whose_file_is_gone(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		BackupStore::backup( $id, $file );
		wp_delete_file( BackupStore::path( $file['key'] ) );

		BackupStore::purge( $id );
		$this->assertSame( 0, BackupStore::usage() );
	}

	public function test_concurrent_first_requests_agree_on_the_directory_name(): void {
		global $wpdb;
		delete_option( BackupStore::SUFFIX_OPTION );
		$this->assertFalse( get_option( BackupStore::SUFFIX_OPTION ) ); // Cached as missing.

		// Another request saved its name after this one looked.
		$winner = str_repeat( 'a', 24 );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulates another request.
			$wpdb->options,
			array(
				'option_name'  => BackupStore::SUFFIX_OPTION,
				'option_value' => $winner,
				'autoload'     => 'off',
			)
		);

		$this->assertSame( $winner, BackupStore::suffix() );
		$this->assertStringEndsWith( '-' . $winner, BackupStore::dir() );
	}

	public function test_restore_leaves_a_same_size_edit_alone(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		BackupStore::backup( $id, $file );
		file_put_contents( $file['path'], 'optimized-A' );
		State::record_file( $id, $file['key'], array( 'optimized_sha1' => sha1( 'optimized-A' ) ) );
		file_put_contents( $file['path'], 'optimized-B' ); // Edited later, same size.

		$this->assertSame( array( $file['key'] ), BackupStore::restore( $id )['skipped'] );
		$this->assertSame( 'optimized-B', file_get_contents( $file['path'] ) );
	}

	public function test_a_damaged_or_missing_backup_blocks_replacement(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$this->assertTrue( BackupStore::backup( $id, $file ) );

		file_put_contents( BackupStore::path( $file['key'] ), 'damaged' );
		$this->assertFalse( BackupStore::backup( $id, $file ) );
		wp_delete_file( BackupStore::path( $file['key'] ) );
		$this->assertFalse( BackupStore::backup( $id, $file ) );
	}

	public function test_backups_that_cannot_be_deleted_stay_tracked(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		BackupStore::backup( $id, $file );
		$dir   = dirname( BackupStore::path( $file['key'] ) );
		$usage = BackupStore::usage();
		chmod( $dir, 0555 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Simulates a file that can't be deleted.
		try {
			$result = BackupStore::purge( $id );
			$this->assertSame( array( $file['key'] ), $result['kept'] );
			$this->assertSame( 0, $result['freed'] );
			$this->assertArrayHasKey( $file['key'], State::backups( $id ) );
			$this->assertSame( $usage, BackupStore::usage() );

			$this->assertSame( 1, BackupStore::purge_all(), 'Each attachment is visited once.' );
			$this->assertSame( $usage, BackupStore::usage(), 'Usage is recalculated from what remains.' );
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
		return array(
			'forbidden'    => array( $answer( 403 ), 'protected' ),
			'not found'    => array( $answer( 404 ), 'protected' ),
			'server error' => array( $answer( 500 ), 'unknown' ),
			'login page'   => array( $answer( 200, '<html>Log in</html>' ), 'unknown' ),
			'redirect'     => array( $answer( 302 ), 'unknown' ),
			'to this site' => array( array( $answer( 301, '', home_url( '/elsewhere' ) ), $answer( 403 ) ), 'protected' ),
			'to elsewhere' => array( array( $answer( 302, '', 'https://example.com/probe.jpg' ), $answer( 403 ) ), 'unknown' ),
			'no answer'    => array( new \WP_Error( 'http_request_failed', 'timeout' ), 'unknown' ),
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
		add_filter(
			'pre_http_request',
			static function ( $pre, $request, $url ) use ( &$answers, &$urls ) {
				$urls[] = $url;
				return 0 === $request['redirection'] ? array_shift( $answers ) : new \WP_Error( 'unexpected', 'Redirects are followed by hand.' );
			},
			10,
			3
		);
		$this->assertSame( $status, BackupStore::exposure()['status'] );
		foreach ( $urls as $url ) {
			$this->assertStringStartsWith( home_url( '/' ), $url, 'Only this site is requested.' );
		}
	}

	public function test_nginx_rule_matches_the_configured_directory(): void {
		$this->assertStringContainsString( 'location ~ /open-optimizer-backups- {', BackupStore::nginx_rule() );

		add_filter( 'open_optimizer_backup_dir', static fn() => wp_get_upload_dir()['basedir'] . '/private-originals' );
		$path = (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
		$this->assertSame( "location ^~ {$path}/private-originals/ {\n\tdeny all;\n}", BackupStore::nginx_rule() );
	}
}
