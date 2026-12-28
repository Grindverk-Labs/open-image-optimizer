<?php
/**
 * Originals store tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\SiteHealth;
use OpenOptimizer\Originals\ExposureProbe;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\Versions;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Originals\OriginalStore
 * @covers \OpenOptimizer\Admin\SiteHealth
 * @covers \OpenOptimizer\Media\Disk
 */
class OriginalStoreTest extends WP_UnitTestCase {

	use UploadsFixtures;
	use ProbeFixtures;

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

		$result = OriginalStore::restore( $id, FileSet::with_backups( $id ) );

		$this->assertEqualsCanonicalizing( array_keys( $original ), $result['restored'] );
		$this->assertSame( array(), $result['failed'] );
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$this->assertSame( $original[ $key ], sha1_file( $file['path'] ), $key );
			$this->assertNull( $file['optimized'] );
			$this->assertNotNull( $file['original'], 'Copies are kept after restore.' );
		}
		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( filesize( get_attached_file( $id ) ), $meta['filesize'] );
		$this->assertContains( wp_get_attachment_url( $id ), $purged );
		$this->assertSame( 1, did_action( 'open_optimizer_restored' ) );
	}

	public function test_restore_puts_back_the_files_kept_from_before_an_edit(): void {
		$id       = $this->upload( 'photo.jpg' );
		$original = array();
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$original[ $key ] = sha1_file( $file['path'] );
			OriginalStore::keep( $id, $file );
			file_put_contents( $file['path'], 'optimized ' . $key );
			State::record_file( $id, $key, array( 'optimized_sha1' => sha1_file( $file['path'] ) ) );
			file_put_contents( Versions::path( $file['path'], 'webp' ), 'webp' );
			State::record_version(
				$id,
				$key,
				'webp',
				array(
					'bytes' => 4,
					'sha1'  => sha1( 'webp' ),
				)
			);
		}

		$edited = $this->edit_in_wordpress( $id );
		$dir    = dirname( $edited );

		$kept = array_keys( FileSet::backups( $id ) );
		$this->assertEqualsCanonicalizing( array_keys( $original ), $kept );
		foreach ( FileSet::backups( $id ) as $key => $file ) {
			$this->assertSame( 4, $file['versions']['webp']['bytes'] ?? null, "The WebP version of $key is still known." );
		}
		$this->assertSame( array(), array_intersect( $kept, array_keys( FileSet::for_attachment( $id ) ) ), 'They are never optimized.' );
		$this->assertTrue( RestoreAll::restorable( $id ) );

		$this->assertSame( 1, RestoreAll::all()['restored'] );

		foreach ( $original as $key => $sha1 ) {
			$this->assertSame( $sha1, sha1_file( FileSet::path_for( $key ) ), $key );
			$this->assertFileDoesNotExist( Versions::path( FileSet::path_for( $key ), 'webp' ), 'Its version went with the optimization.' );
		}
		$this->assertFalse( RestoreAll::restorable( $id ) );
		$this->assertSame( 0, RestoreAll::remaining() );
		$this->assertSame( 'edited full', file_get_contents( $edited ), 'The edited image stays.' );
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		$this->assertSame( filesize( "$dir/{$backups['full-orig']['file']}" ), $backups['full-orig']['filesize'] );
		$this->assertSame( filesize( "$dir/{$backups['thumbnail-orig']['file']}" ), $backups['thumbnail-orig']['filesize'] );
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

	public function test_site_health_flags_exposed_copies(): void {
		$this->fake_server( true );
		$result = SiteHealth::run();
		// Kept for Site Health › Info, which doesn't run the check itself.
		$this->assertSame( 'exposed', ExposureProbe::last()['status'] );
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
		$this->assertStringStartsWith( wp_get_upload_dir()['baseurl'] . '/open-optimizer-originals-', (string) ExposureProbe::check()['url'] );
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

		$result = OriginalStore::restore( $id, FileSet::with_backups( $id ) );

		$this->assertSame( array( $keys[1] ), $result['skipped'] );
		$this->assertSame( 'regenerated thumbnail', file_get_contents( $regenerated ) );
		$this->assertSame( $files[ $keys[0] ]['fingerprint'], sha1_file( $files[ $keys[0] ]['path'] ) );
		$this->assertSame( array(), OriginalStore::restore( $id, FileSet::with_backups( $id ) )['restored'], 'Restored files are not rewritten.' );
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

		$this->assertSame( array( $file['key'] ), OriginalStore::restore( $id, FileSet::with_backups( $id ) )['skipped'] );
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
		$path  = OriginalStore::path( $file['key'] );
		$usage = OriginalStore::usage();
		$veto  = static fn( $candidate ) => $path === $candidate ? '' : $candidate;
		add_filter( 'wp_delete_file', $veto );
		try {
			$result = OriginalStore::purge( $id );
			$this->assertSame( array( $file['key'] ), $result['kept'] );
			$this->assertSame( 0, $result['freed'] );
			$this->assertArrayHasKey( $file['key'], State::originals( $id ) );
			$this->assertFileEquals( $file['path'], $path );
			$this->assertSame( $usage, OriginalStore::usage() );

			$this->assertSame( 1, OriginalStore::purge_all(), 'Each attachment is visited once.' );
			$this->assertSame( $usage, OriginalStore::usage(), 'Usage is recalculated from what remains.' );
		} finally {
			remove_filter( 'wp_delete_file', $veto );
		}
		$this->assertSame( array(), OriginalStore::purge( $id )['kept'] );
		$this->assertFileDoesNotExist( $path );
	}

	public function test_failed_manifest_removal_does_not_credit_space_twice(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		$usage = OriginalStore::usage();
		$veto  = static fn( $check, $post_id, $key ) => $id === $post_id && State::ORIGINALS_META === $key ? false : $check;
		add_filter( 'delete_post_metadata', $veto, 10, 3 );
		try {
			$result = OriginalStore::purge( $id );
			$this->assertSame( 0, $result['freed'] );
			$this->assertSame( array( $file['key'] ), $result['kept'] );
			$this->assertFileDoesNotExist( OriginalStore::path( $file['key'] ) );
			$this->assertSame( $usage, OriginalStore::usage() );
		} finally {
			remove_filter( 'delete_post_metadata', $veto );
		}
		$this->assertSame( $file['bytes'], OriginalStore::purge( $id )['freed'] );
		$this->assertSame( $usage - $file['bytes'], OriginalStore::usage() );
	}

	public function test_stale_removal_survives_a_failed_replacement_copy(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$key  = $file['key'];
		$path = OriginalStore::path( $key );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		$usage = OriginalStore::usage();
		$veto  = static fn( $candidate ) => $path === $candidate ? '' : $candidate;
		add_filter( 'wp_delete_file', $veto );
		try {
			$this->assertTrue( OriginalStore::discard_obsolete( $id, $key ) );
			$this->assertArrayNotHasKey( $key, State::originals( $id ) );
			$this->assertTrue( State::originals( $id, true )[ $key ]['stale'] );
			$this->assertFalse( OriginalStore::keep( $id, $file ) );
		} finally {
			remove_filter( 'wp_delete_file', $veto );
		}

		// Disk refuses a symlink source after the stale copy has gone.
		$link = $this->temp_path( 'source.jpg' );
		$this->assertTrue( symlink( $file['path'], $link ) );
		$this->assertFalse( OriginalStore::keep( $id, array( 'path' => $link ) + $file ) );
		$this->assertFileDoesNotExist( $path );
		$this->assertArrayNotHasKey( $key, State::originals( $id, true ) );
		$this->assertSame( $usage - $file['bytes'], OriginalStore::usage() );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		$this->assertSame( $usage, OriginalStore::usage() );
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

	/**
	 * Deletes a folder a test made, with its files (delete_folders() leaves them).
	 *
	 * @param string $dir Folder.
	 */
	private function remove_tree( string $dir ): void {
		$this->assertStringStartsWith( get_temp_dir(), $dir );
		$entries = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $entries as $entry ) {
			$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
		}
		rmdir( $dir );
	}

	/**
	 * Creates a site with one image whose originals are kept.
	 *
	 * @return array{0: int, 1: string[]} Site ID and the originals' paths.
	 */
	private function site_with_originals(): array {
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$id    = $this->upload( 'photo.jpg' );
		$paths = array();
		foreach ( FileSet::for_attachment( $id ) as $file ) {
			$this->assertTrue( OriginalStore::keep( $id, $file ) );
			$paths[] = OriginalStore::path( $file['key'] );
		}
		restore_current_blog();
		foreach ( $paths as $path ) {
			$this->assertFileExists( $path );
		}
		return array( $site, $paths );
	}

	public function test_deleting_a_site_deletes_its_originals_outside_uploads(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$root = $this->temp_path( 'originals' );
		// As OPEN_OPTIMIZER_ORIGINALS_DIR does: a folder per site.
		add_filter( 'open_optimizer_originals_dir', static fn(): string => $root . '/' . OriginalStore::site_subfolder() );
		list( $deleted, $gone ) = $this->site_with_originals();
		list( $other, $kept )   = $this->site_with_originals();
		file_put_contents( "$root/site-$deleted/README.txt", 'Not the plugin\'s.' );
		$current = get_current_blog_id();

		wp_delete_site( $deleted );

		$this->assertSame( $current, get_current_blog_id() );
		foreach ( $gone as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertFileExists( "$root/site-$deleted/README.txt", 'Files the plugin did not write stay.' );
		foreach ( $kept as $path ) {
			$this->assertFileExists( $path, 'Another site keeps its originals.' );
		}
		wp_delete_site( $other );
		$this->remove_tree( $root );
	}

	public function test_deleting_a_site_leaves_a_folder_shared_with_other_sites(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$root = $this->temp_path( 'originals' );
		$main = get_main_site_id();
		wp_mkdir_p( "$root/shared" );
		symlink( "$root/shared", "$root/link" );
		// The main site has its own folder; the others share one, by two paths.
		add_filter(
			'open_optimizer_originals_dir',
			static function () use ( $root, $main ): string {
				if ( get_current_blog_id() === $main ) {
					return "$root/main";
				}
				return get_current_blog_id() % 2 ? "$root/shared" : "$root/link";
			}
		);
		OriginalStore::suffix(); // The main site has the plugin.
		$unused                    = self::factory()->blog->create();
		list( $deleted, $paths )   = $this->site_with_originals();
		list( $other, $the_other ) = $this->site_with_originals();
		$this->assertSame( array_map( 'realpath', $paths ), array_map( 'realpath', $the_other ), 'One file for both sites.' );

		wp_delete_site( $deleted );

		foreach ( $the_other as $path ) {
			$this->assertFileExists( $path, 'The other site still uses it.' );
		}
		$this->assertFalse( get_blog_option( $unused, OriginalStore::SUFFIX_OPTION ), 'Nothing is stored on a site without the plugin.' );

		// The last site that uses the folder takes its originals with it.
		wp_delete_site( $other );

		foreach ( $the_other as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		wp_delete_site( $unused );
		unlink( "$root/link" );
		$this->remove_tree( $root );
	}
}
