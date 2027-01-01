<?php
/**
 * Uninstall: each choice removes its data and nothing else.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Install\Uninstaller;
use OpenOptimizer\Log\Retention;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\FileStore;
use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\Lock;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Install\Uninstaller
 * @covers \OpenOptimizer\Originals\OriginalStore::remove_empty_dirs
 */
class UninstallerTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
		tear_down as uploads_tear_down;
	}

	/**
	 * A directory a test made read-only.
	 *
	 * @var string
	 */
	private string $locked = '';

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
	}

	public function tear_down(): void {
		if ( $this->locked ) {
			chmod( $this->locked, 0755 );
		}
		$this->uploads_tear_down();
	}

	/**
	 * Sets the uninstall choices.
	 *
	 * @param string[] $remove Data to remove.
	 * @param string   $images What happens to the images: keep, delete or restore.
	 */
	private function choose( array $remove, string $images = 'keep' ): void {
		$choices = array( 'images' => $images );
		foreach ( array( 'settings', 'logs', 'queue', 'records' ) as $name ) {
			$choices[ $name ] = in_array( $name, $remove, true );
		}
		Settings::update( array( 'uninstall' => $choices ) );
	}

	/** Every data choice. */
	private const DATA = array( 'settings', 'logs', 'queue', 'records' );

	/**
	 * Uploads an image and backs up and records all its files.
	 *
	 * @return array{0: int, 1: string[]} Attachment ID and copy paths.
	 */
	private function optimized_image(): array {
		$id    = $this->upload( 'photo.jpg' );
		$paths = array();
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			OriginalStore::keep( $id, $file );
			State::record_file( $id, $key, array( 'source_bytes' => 1 ) );
			$paths[] = OriginalStore::path( $key );
		}
		return array( $id, $paths );
	}

	/**
	 * Uploads an image whose files the plugin replaced: each has an original
	 * and a record of what was written.
	 *
	 * @return array{0: int, 1: array<string, string>} Attachment ID, and each file's original SHA-1 by key.
	 */
	private function replaced_image(): array {
		$id       = $this->upload( 'photo.jpg' );
		$original = array();
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$original[ $key ] = sha1_file( $file['path'] );
			OriginalStore::keep( $id, $file );
			file_put_contents( $file['path'], 'optimized ' . $key );
			State::record_file( $id, $key, array( 'optimized_sha1' => sha1_file( $file['path'] ) ) );
		}
		return array( $id, $original );
	}

	/**
	 * Whether a plugin table still exists (tests use temporary tables, which
	 * SHOW TABLES omits).
	 *
	 * @param string $table Table name without the prefix.
	 */
	private function table_exists( string $table ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		$exists   = null !== $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppress );
		return $exists;
	}

	public function test_by_default_everything_is_kept_but_the_event_and_notices(): void {
		list( $id, $paths ) = $this->optimized_image();
		Settings::update( array( 'automatic' => false ) );
		set_transient( 'open_optimizer_cache_notice_1', 1, DAY_IN_SECONDS );
		RestoreAll::hold();
		$this->assertNotFalse( wp_next_scheduled( Retention::HOOK ) );

		Uninstaller::site();

		$this->assertFalse( wp_next_scheduled( Retention::HOOK ) );
		$this->assertFalse( get_transient( 'open_optimizer_cache_notice_1' ) );
		$this->assertFalse( get_option( RestoreAll::RUNNING ) );
		$this->assertFalse( Settings::get()['automatic'] );
		foreach ( Installer::TABLES as $table ) {
			$this->assertTrue( $this->table_exists( $table ), $table );
		}
		$this->assertFileExists( $paths[0] );
		$this->assertNotSame( array(), State::originals( $id ) );
		$this->assertNotSame( array(), State::get( $id )['files'] );
		$this->assertSame( Installer::SCHEMA_VERSION, (int) get_option( Installer::SCHEMA_OPTION ) );
	}

	public function test_each_choice_removes_only_its_data(): void {
		$this->choose( array( 'logs' ) );
		Uninstaller::site();
		$this->assertFalse( $this->table_exists( 'opimop_log' ) );
		$this->assertTrue( $this->table_exists( 'opimop_jobs' ) );
		$this->assertNotFalse( get_option( Settings::OPTION ) );

		Installer::install();
		$this->choose( array( 'queue' ) );
		Uninstaller::site();
		foreach ( array( 'opimop_jobs', 'opimop_job_items', 'opimop_bulk_runs', 'opimop_bulk_items' ) as $table ) {
			$this->assertFalse( $this->table_exists( $table ), $table );
		}
		$this->assertTrue( $this->table_exists( 'opimop_log' ) );
		$this->assertNotFalse( get_option( Installer::SCHEMA_OPTION ), 'The log table still needs its schema version.' );

		Installer::install();
		update_option( Installer::REDIRECT_OPTION, 1 );
		$this->choose( array( 'settings' ) );
		Uninstaller::site();
		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertFalse( get_option( Installer::REDIRECT_OPTION ) );
		$this->assertTrue( $this->table_exists( 'opimop_log' ) );
	}

	public function test_removing_copies_deletes_files_folders_and_manifests_but_not_records(): void {
		list( $id, $paths ) = $this->optimized_image();
		$dir                = OriginalStore::dir();
		$this->choose( array(), 'delete' );

		Uninstaller::site();

		foreach ( $paths as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertDirectoryDoesNotExist( $dir );
		$this->assertSame( array(), State::originals( $id, true ) );
		$this->assertFalse( get_option( OriginalStore::SUFFIX_OPTION ) );
		$this->assertFalse( get_option( OriginalStore::USAGE_OPTION ) );
		$this->assertNotSame( array(), State::get( $id )['files'], 'Optimization records are kept.' );
		$this->assertFileExists( get_attached_file( $id ), 'Media files are kept.' );
	}

	public function test_the_records_go_only_with_their_own_choice(): void {
		list( $id ) = $this->optimized_image();
		$this->choose( array( 'settings', 'logs', 'queue' ), 'delete' );

		Uninstaller::site();

		$this->assertNotSame( array(), State::get( $id )['files'], 'Kept for a reinstall.' );
		$this->assertFalse( get_option( Installer::SCHEMA_OPTION ) );
		$this->assertFalse( get_option( Settings::OPTION ) );

		Installer::install();
		list( $kept ) = $this->optimized_image();
		$this->choose( array( 'records' ) );
		Uninstaller::site();
		$this->assertFalse( metadata_exists( 'post', $kept, State::META ) );
		$this->assertNotSame( array(), State::originals( $kept ), 'The originals are kept.' );
	}

	public function test_a_vetoed_optimization_record_never_costs_the_original_on_uninstall(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		$upload = $this->temp_path( 'optimized.jpg' );
		file_put_contents( $upload, 'replacement' );
		$sha1 = sha1_file( $upload );
		$veto = static fn( $check, $object_id, $key ) => $id === $object_id && State::META === $key ? false : $check;
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		try {
			$ok = FileStore::replace_optimized( $id, $file, $upload, array( 'optimized_sha1' => $sha1 ) );
		} finally {
			remove_filter( 'update_post_metadata', $veto );
		}
		$this->choose( self::DATA, 'restore' );
		Uninstaller::site();
		$this->assertSame( $file['fingerprint'], sha1_file( $file['path'] ) );
		$this->assertFalse( $ok );
		$this->assertFalse( metadata_exists( 'post', $id, State::ORIGINALS_META ) );
	}

	public function test_restore_on_uninstall_preserves_unverified_copies_even_when_other_sizes_restore(): void {
		$single = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $single );
		$this->assertTrue( OriginalStore::keep( $single, $file ) );
		file_put_contents( $file['path'], 'unrecorded replacement' );
		list( $mixed, $originals ) = $this->replaced_image();
		$key                       = array_key_first( $originals );
		$changed                   = FileSet::path_for( $key );
		file_put_contents( $changed, 'later edit' );
		$this->choose( self::DATA, 'restore' );

		Uninstaller::site();

		$this->assertStringEqualsFile( $file['path'], 'unrecorded replacement' );
		$this->assertSame( $file['fingerprint'], sha1_file( OriginalStore::path( $file['key'] ) ) );
		$this->assertArrayHasKey( $file['key'], State::originals( $single ) );
		$this->assertStringEqualsFile( $changed, 'later edit' );
		$this->assertSame( $originals[ $key ], sha1_file( OriginalStore::path( $key ) ) );
		$this->assertArrayHasKey( $key, State::get( $mixed )['files'] );
		unset( $originals[ $key ] );
		$this->assertNotEmpty( $originals );
		foreach ( $originals as $other => $hash ) {
			$this->assertSame( $hash, sha1_file( FileSet::path_for( $other ) ) );
		}
	}

	public function test_matching_bytes_at_a_former_name_do_not_prove_the_image_was_restored(): void {
		list( $id, $originals ) = $this->replaced_image();
		$old                    = get_attached_file( $id );
		$key                    = FileSet::key_for( $old );
		$copy                   = OriginalStore::path( $key );
		$new                    = $old . '-renamed.jpg';
		rename( $old, $new );
		update_attached_file( $id, $new );
		copy( $copy, $old );
		$this->choose( self::DATA, 'restore' );

		Uninstaller::site();

		$this->assertStringEqualsFile( $new, 'optimized ' . $key );
		$this->assertSame( $originals[ $key ], sha1_file( $old ) );
		$this->assertFileEquals( $old, $copy );
		$this->assertArrayHasKey( $key, State::originals( $id ) );
		$this->assertArrayHasKey( $key, State::get( $id )['files'] );
	}

	public function test_uninstall_recognizes_restored_wordpress_edit_backups(): void {
		list( $id, $originals ) = $this->replaced_image();
		$edited                 = $this->edit_in_wordpress( $id );
		$this->choose( self::DATA, 'restore' );

		Uninstaller::site();

		$this->assertStringEqualsFile( $edited, 'edited full' );
		foreach ( $originals as $key => $hash ) {
			$this->assertSame( $hash, sha1_file( FileSet::path_for( $key ) ) );
		}
		$this->assertFalse( metadata_exists( 'post', $id, State::ORIGINALS_META ) );
		$this->assertFalse( get_option( OriginalStore::SUFFIX_OPTION ) );
	}

	public function test_putting_the_originals_back_comes_before_removing_them(): void {
		list( $id, $original ) = $this->replaced_image();
		$purged                = array();
		add_action(
			'open_optimizer_purge_cache',
			static function ( $attachment_id, $urls ) use ( &$purged ): void {
				$purged = array_merge( $purged, $urls );
			},
			10,
			2
		);
		$this->choose( self::DATA, 'restore' );

		Uninstaller::site();

		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$this->assertSame( $original[ $key ], sha1_file( $file['path'] ), $key );
		}
		$this->assertCount( count( $original ), $purged );
		$this->assertFalse( metadata_exists( 'post', $id, State::META ) );
		$this->assertFalse( metadata_exists( 'post', $id, State::ORIGINALS_META ) );
		$this->assertFalse( get_option( OriginalStore::SUFFIX_OPTION ) );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	public function test_putting_the_originals_back_during_uninstall_restores_images_with_unfinished_jobs(): void {
		list( $queued, $queued_originals ) = $this->replaced_image();
		list( $paused, $paused_originals ) = $this->replaced_image();
		$user_id                           = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertGreaterThan( 0, JobRepository::create( 'manual', $user_id, array(), $queued, FileSet::for_attachment( $queued ), 'queued' ) );
		$this->assertGreaterThan( 0, JobRepository::create( 'manual', $user_id, array(), $paused, FileSet::for_attachment( $paused ), 'paused' ) );
		$this->choose( self::DATA, 'restore' );

		Uninstaller::site();

		foreach ( FileSet::for_attachment( $queued ) as $key => $file ) {
			$this->assertSame( $queued_originals[ $key ], sha1_file( $file['path'] ), "Queued image $key restored." );
		}
		foreach ( FileSet::for_attachment( $paused ) as $key => $file ) {
			$this->assertSame( $paused_originals[ $key ], sha1_file( $file['path'] ), "Paused image $key restored." );
		}
		$this->assertFalse( metadata_exists( 'post', $queued, State::META ) );
		$this->assertFalse( metadata_exists( 'post', $queued, State::ORIGINALS_META ) );
		$this->assertFalse( metadata_exists( 'post', $paused, State::META ) );
		$this->assertFalse( metadata_exists( 'post', $paused, State::ORIGINALS_META ) );
		$this->assertFalse( get_option( OriginalStore::SUFFIX_OPTION ) );
	}

	public function test_an_image_that_cannot_be_put_back_keeps_its_originals_and_record(): void {
		list( $held, $original ) = $this->replaced_image();
		list( $done )            = $this->replaced_image();
		$other                   = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', Lock::name( $held ) ) ) );
		add_filter( 'open_optimizer_lock_timeout', '__return_zero' );
		$this->choose( self::DATA, 'restore' );

		Uninstaller::site();

		$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', Lock::name( $held ) ) );
		$other->close();
		$key = array_key_first( $original );
		$this->assertNotSame( $original[ $key ], sha1_file( FileSet::path_for( (string) $key ) ), 'Still optimized.' );
		$this->assertFileExists( OriginalStore::path( (string) $key ) );
		$this->assertNotSame( array(), State::originals( $held ) );
		$this->assertNotSame( array(), State::get( $held )['files'], 'A reinstall can put it back.' );
		$this->assertNotFalse( get_option( OriginalStore::SUFFIX_OPTION ), 'The folder can still be found.' );
		$this->assertFalse( metadata_exists( 'post', $done, State::ORIGINALS_META ) );
		$this->assertFalse( metadata_exists( 'post', $done, State::META ) );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	public function test_a_copy_that_cannot_be_deleted_keeps_its_folder_manifest_and_records(): void {
		list( $id, $paths ) = $this->optimized_image();
		$this->locked       = dirname( $paths[0] );
		chmod( $this->locked, 0555 );
		// Every data choice: the record stays all the same, so a reinstall
		// can still put the copy back.
		$this->choose( self::DATA, 'delete' );

		Uninstaller::site();

		$this->assertFileExists( $paths[0] );
		$this->assertNotSame( array(), State::originals( $id, true ) );
		$this->assertNotFalse( get_option( OriginalStore::SUFFIX_OPTION ), 'The folder can still be found.' );
		$this->assertNotSame( array(), State::get( $id )['files'] );
	}

	public function test_a_folder_set_by_the_filter_keeps_itself_and_other_files(): void {
		$dir = $this->temp_path( 'copies' );
		add_filter( 'open_optimizer_originals_dir', static fn() => $dir );
		list( , $paths ) = $this->optimized_image();
		OriginalStore::ensure_dir();
		file_put_contents( "$dir/README.txt", 'Not the plugin\'s.' );
		$this->choose( array(), 'delete' );

		Uninstaller::site();

		$this->assertFileDoesNotExist( $paths[0] );
		$this->assertFileExists( "$dir/README.txt" );
		$this->assertFileExists( "$dir/.htaccess", 'The guards stay while other files are left.' );
		wp_delete_file( "$dir/README.txt" );

		// Once nothing else is left, a second uninstall removes the guards.
		Uninstaller::site();
		$this->assertSame( array( '.', '..' ), scandir( $dir ) );
		rmdir( $dir );
	}

	public function test_a_copy_no_manifest_lists_keeps_the_guards_and_the_folder_name(): void {
		$this->optimized_image();
		$dir    = OriginalStore::dir();
		$orphan = "$dir/2020/01/orphan.jpg";
		wp_mkdir_p( dirname( $orphan ) );
		file_put_contents( $orphan, 'An original copied before its manifest was saved.' );
		$this->choose( array( 'settings', 'logs', 'queue' ), 'delete' );

		Uninstaller::site();

		$this->assertFileExists( $orphan );
		$this->assertFileExists( "$dir/.htaccess" );
		$this->assertFileExists( "$dir/web.config" );
		$this->assertNotFalse( get_option( OriginalStore::SUFFIX_OPTION ), 'The folder can still be found.' );
		wp_delete_file( $orphan );
		OriginalStore::remove_empty_dirs();
	}

	public function test_a_folder_set_by_the_filter_keeps_empty_folders_that_held_no_copies(): void {
		$dir = $this->temp_path( 'copies' );
		add_filter( 'open_optimizer_originals_dir', static fn() => $dir );
		list( , $paths ) = $this->optimized_image();
		wp_mkdir_p( "$dir/mount/point" );
		$this->choose( array(), 'delete' );

		Uninstaller::site();

		$this->assertDirectoryDoesNotExist( dirname( $paths[0] ), 'The folders copies were in go.' );
		$this->assertDirectoryExists( "$dir/mount/point" );
		$this->assertSame( array( '.', '..', 'mount' ), scandir( $dir ) );
		rmdir( "$dir/mount/point" );
		rmdir( "$dir/mount" );
		rmdir( $dir );
	}

	public function test_an_unreadable_folder_does_not_stop_the_uninstall(): void {
		list( $id )   = $this->optimized_image();
		$dir          = OriginalStore::dir();
		$this->locked = "$dir/unreadable";
		mkdir( $this->locked );
		chmod( $this->locked, 0000 );
		$this->choose( array(), 'delete' );

		Uninstaller::site();

		$this->assertDirectoryExists( $this->locked );
		$this->assertSame( array(), State::originals( $id, true ) );
		chmod( $this->locked, 0755 );
		rmdir( $this->locked );
		$this->locked = '';
		OriginalStore::remove_empty_dirs();
	}

	public function test_each_site_applies_its_own_choices(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		Installer::install();
		$this->choose( array( 'logs' ) );
		restore_current_blog();
		$this->choose( array() );

		Uninstaller::run();

		$this->assertTrue( $this->table_exists( 'opimop_log' ) );
		switch_to_blog( $other );
		$this->assertFalse( $this->table_exists( 'opimop_log' ) );
		$this->assertTrue( $this->table_exists( 'opimop_jobs' ) );
		restore_current_blog();
	}
}
