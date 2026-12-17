<?php
/**
 * Versions in other formats go when their file changes or goes.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Install\Uninstaller;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\SharedFiles;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\Reconciler;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\Lock;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Media\Versions
 * @covers \OpenOptimizer\Originals\OriginalStore
 * @covers \OpenOptimizer\Install\Uninstaller
 */
class VersionLifecycleTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * URLs passed to the purge hook.
	 *
	 * @var string[]
	 */
	private array $purged = array();

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->purged = array();
		add_action(
			'open_optimizer_purge_cache',
			function ( $attachment_id, $urls ): void {
				$this->purged = array_merge( $this->purged, $urls );
			},
			10,
			2
		);
	}

	/**
	 * Gives files a WebP version on disk and its record.
	 *
	 * @param int           $id   Attachment ID.
	 * @param string[]|null $keys File keys, or null for every file.
	 * @return array<string, string> File key => version path.
	 */
	private function with_versions( int $id, ?array $keys = null ): array {
		$paths = array();
		foreach ( FileSet::for_attachment( $id, false ) as $key => $file ) {
			if ( null !== $keys && ! in_array( $key, $keys, true ) ) {
				continue;
			}
			$path = Versions::path( $file['path'], 'webp' );
			file_put_contents( $path, 'webp version of ' . $key );
			State::record_version(
				$id,
				(string) $key,
				'webp',
				array(
					'bytes'       => (int) filesize( $path ),
					'sha1'        => sha1_file( $path ),
					'source_sha1' => sha1_file( $file['path'] ),
				)
			);
			$paths[ (string) $key ] = $path;
		}
		return $paths;
	}

	/**
	 * Uploads an image whose files the plugin replaced, each with its
	 * original kept, its record, and a WebP version.
	 *
	 * @return array{0: int, 1: array<string, string>} Attachment ID, version paths by file key.
	 */
	private function optimized_image(): array {
		$id = $this->upload( 'photo.jpg' );
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$this->assertTrue( OriginalStore::keep( $id, $file ) );
			file_put_contents( $file['path'], 'optimized ' . $key );
			State::record_file( $id, (string) $key, array( 'optimized_sha1' => sha1_file( $file['path'] ) ) );
		}
		return array( $id, $this->with_versions( $id ) );
	}

	/**
	 * The public URL of a version.
	 *
	 * @param string $path Version path.
	 */
	private function url( string $path ): string {
		return wp_get_upload_dir()['baseurl'] . '/' . FileSet::key_for( $path );
	}

	public function test_restore_deletes_the_versions_except_of_a_file_it_could_not_put_back(): void {
		list( $id, $versions ) = $this->optimized_image();
		$stuck                 = (string) array_key_last( $versions );
		// Its original is gone, so it stays optimized.
		wp_delete_file( OriginalStore::path( $stuck ) );

		$result = OriginalStore::restore( $id );

		$this->assertSame( array( $stuck ), $result['failed'] );
		foreach ( $versions as $key => $path ) {
			if ( $stuck === $key ) {
				$this->assertFileExists( $path );
				$this->assertNotContains( $this->url( $path ), $this->purged );
			} else {
				$this->assertFileDoesNotExist( $path, $key );
				$this->assertContains( $this->url( $path ), $this->purged, $key );
			}
		}
		$this->assertSame( array( $stuck ), array_keys( State::get( $id )['versions'] ) );
	}

	public function test_restore_deletes_the_versions_of_files_it_skipped_or_found_original(): void {
		list( $id, $versions ) = $this->optimized_image();
		$keys                  = array_keys( $versions );
		// Rewritten by another plugin since: restore leaves it alone.
		$changed = (string) $keys[0];
		file_put_contents( (string) FileSet::path_for( $changed ), 'rewritten elsewhere' );
		// Already the original again.
		$original = (string) $keys[1];
		copy( OriginalStore::path( $original ), (string) FileSet::path_for( $original ) );

		$result = OriginalStore::restore( $id );

		$this->assertSame( array( $changed ), $result['skipped'] );
		$this->assertNotContains( $original, array_merge( $result['restored'], $result['failed'], $result['skipped'] ) );
		foreach ( array( $changed, $original ) as $key ) {
			$this->assertFileDoesNotExist( $versions[ $key ], $key );
			$this->assertContains( $this->url( $versions[ $key ] ), $this->purged, $key );
		}
		$this->assertSame( array(), State::get( $id )['versions'] );
	}

	public function test_restoring_every_image_deletes_their_versions(): void {
		list( $id, $versions ) = $this->optimized_image();

		RestoreAll::all();

		foreach ( $versions as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertSame( array(), State::get( $id )['versions'] );
	}

	public function test_restore_reports_a_version_that_cannot_be_removed(): void {
		list( $id, $versions ) = $this->optimized_image();
		$key                   = (string) array_key_first( $versions );
		$stuck                 = $versions[ $key ];
		$veto                  = static fn( $path ) => $path === $stuck ? '' : $path;
		add_filter( 'wp_delete_file', $veto );

		$result = OriginalStore::restore( $id );

		remove_filter( 'wp_delete_file', $veto );
		$this->assertContains( $key, $result['restored'] );
		$this->assertSame( array( $key . '.webp' ), $result['version_failed'] );
		$this->assertFalse( State::get( $id )['versions'][ $key ]['webp']['deliverable'] );
		$this->assertContains( $this->url( $stuck ), $this->purged );
		$this->assertFileExists( $stuck );
	}

	public function test_deleting_the_attachment_deletes_its_versions(): void {
		$id       = $this->upload( 'photo.jpg' );
		$versions = $this->with_versions( $id );

		wp_delete_attachment( $id, true );

		foreach ( $versions as $path ) {
			$this->assertFileDoesNotExist( $path );
			$this->assertContains( $this->url( $path ), $this->purged );
		}
	}

	public function test_an_attachment_that_keeps_the_shared_files_takes_their_versions(): void {
		$original = $this->upload( 'photo.jpg' );
		$other    = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			),
			(string) get_attached_file( $original )
		);
		wp_update_attachment_metadata( $other, wp_get_attachment_metadata( $original ) );
		$this->assertSame( $original, SharedFiles::owner( $other ) );
		$versions = $this->with_versions( $original );
		$records  = State::get( $original )['versions'];

		// Deleted as Polylang does: source files stay, but a mistaken version deletion would proceed.
		$attempted = array();
		$filter    = static function ( $path ) use ( &$attempted, $versions ) {
			$attempted[] = $path;
			return in_array( $path, $versions, true ) ? $path : '';
		};
		add_filter( 'wp_delete_file', $filter );
		wp_delete_attachment( $original, true );
		remove_filter( 'wp_delete_file', $filter );

		$this->assertSame( $records, State::get( $other )['versions'] );
		foreach ( $versions as $path ) {
			$this->assertNotContains( $path, $attempted );
			$this->assertFileExists( $path );
		}
	}

	public function test_attachment_deletion_logs_a_version_that_cannot_be_removed(): void {
		$id   = $this->upload( 'photo.jpg' );
		$key  = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$path = $this->with_versions( $id, array( $key ) )[ $key ];
		$veto = static fn( $file ) => $file === $path ? '' : $file;
		add_filter( 'wp_delete_file', $veto );

		wp_delete_attachment( $id, true );

		remove_filter( 'wp_delete_file', $veto );
		$this->assertFileExists( $path );
		$log = Logger::for_attachment( $id );
		$this->assertSame( 'version-delete-failed', $log[0]['reason'] );
		$this->assertSame( $key . '.webp', $log[0]['files'][0]['key'] );
	}

	public function test_a_shared_attachment_inherits_pending_rewrite_markers(): void {
		$original = $this->upload( 'photo.jpg' );
		$other    = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			),
			(string) get_attached_file( $original )
		);
		wp_update_attachment_metadata( $other, wp_get_attachment_metadata( $original ) );
		$key = (string) FileSet::key_for( (string) get_attached_file( $original ) );
		$this->with_versions( $original, array( $key ) );
		add_post_meta(
			$original,
			StaleGuard::META,
			array(
				'key'   => $key,
				'token' => 'rewrite',
			)
		);
		add_filter( 'wp_delete_file', '__return_empty_string' );
		try {
			wp_delete_attachment( $original, true );
		} finally {
			remove_filter( 'wp_delete_file', '__return_empty_string' );
		}

		$this->assertArrayHasKey( $key, StaleGuard::marked( $other ) );
		$this->assertArrayHasKey( $key, State::get( $other )['versions'] );
		$this->assertSame( array(), FileSet::file( $other, $key, false )['versions'] );
	}

	public function test_rename_does_not_overwrite_an_unknown_destination(): void {
		$id   = $this->upload( 'photo.jpg' );
		$from = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$old  = (string) FileSet::path_for( $from );
		$this->with_versions( $id, array( $from ) );
		$new = dirname( $old ) . '/renamed-' . wp_basename( $old );
		rename( $old, $new );
		update_attached_file( $id, $new );
		file_put_contents( $new . '.webp', 'not ours' );

		$result = Reconciler::reconcile( $id );

		$this->assertWPError( $result );
		$this->assertSame( 'not ours', file_get_contents( $new . '.webp' ) );
		$this->assertSame( 'webp version of ' . $from, file_get_contents( $old . '.webp' ) );
		$this->assertFalse( State::get( $id )['versions'][ $from ]['webp']['deliverable'] );
	}

	public function test_a_size_wordpress_makes_again_loses_its_version(): void {
		$id       = $this->upload( 'photo.jpg' );
		$meta     = wp_get_attachment_metadata( $id );
		$name     = (string) array_key_first( $meta['sizes'] );
		$key      = (string) FileSet::key_for( dirname( (string) get_attached_file( $id ) ) . '/' . $meta['sizes'][ $name ]['file'] );
		$versions = $this->with_versions( $id );

		unset( $meta['sizes'][ $name ] );
		wp_update_attachment_metadata( $id, $meta );
		StaleGuard::clear( null );
		wp_update_image_subsizes( $id );

		$this->assertFileDoesNotExist( $versions[ $key ] );
		$this->assertArrayNotHasKey( $key, State::get( $id )['versions'] );
		$this->assertContains( $this->url( $versions[ $key ] ), $this->purged );
		unset( $versions[ $key ] );
		foreach ( $versions as $path ) {
			$this->assertFileExists( $path, 'Files WordPress left alone keep their versions.' );
		}
	}

	public function test_a_rewritten_size_stays_marked_while_its_attachment_is_locked(): void {
		list( $id, $versions ) = $this->optimized_image();
		$meta                  = wp_get_attachment_metadata( $id );
		$name                  = (string) array_key_first( $meta['sizes'] );
		$key                   = (string) FileSet::key_for( dirname( (string) get_attached_file( $id ) ) . '/' . $meta['sizes'][ $name ]['file'] );
		$original              = OriginalStore::path( $key );
		$old_original          = file_get_contents( $original );
		$old_version           = file_get_contents( $versions[ $key ] );
		$other_key             = (string) array_key_first( array_diff_key( $versions, array( $key => true ) ) );
		$other_record          = State::get( $id )['files'][ $other_key ];
		copy( dirname( __DIR__ ) . '/fixtures/photo.jpg', (string) get_attached_file( $id ) );
		unset( $meta['sizes'][ $name ] );
		wp_update_attachment_metadata( $id, $meta );
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', Lock::name( $id ) ) ) );
		add_filter( 'open_optimizer_lock_timeout', '__return_zero' );
		$this->purged = array();

		try {
			StaleGuard::clear( null );
			wp_update_image_subsizes( $id );

			$this->assertArrayHasKey( $key, StaleGuard::marked( $id ) );
			$this->assertSame( $old_original, file_get_contents( $original ) );
			$this->assertSame( $old_version, file_get_contents( $versions[ $key ] ) );
			$this->assertSame( $other_record, State::get( $id )['files'][ $other_key ] );
			$this->assertNull( FileSet::file( $id, $key, false )['original'] );
			$this->assertSame( array(), FileSet::file( $id, $key, false )['versions'] );
			$this->assertSame( 1, Versions::usage()['pending'] );
			$this->assertContains( $this->url( $versions[ $key ] ), $this->purged );
			$this->assertSame( 'rewrite-pending', Logger::for_attachment( $id )[0]['reason'] );
		} finally {
			remove_filter( 'open_optimizer_lock_timeout', '__return_zero' );
			$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', Lock::name( $id ) ) );
			$other->close();
		}

		$this->assertTrue( Lock::with( $id, static fn(): bool => StaleGuard::reconcile( $id ) ) );
		$this->assertSame( array(), StaleGuard::marked( $id ) );
		$this->assertFileDoesNotExist( $original );
		$this->assertFileDoesNotExist( $versions[ $key ] );
		$this->assertSame( $other_record, State::get( $id )['files'][ $other_key ] );
	}

	public function test_a_newer_rewrite_marker_is_not_cleared_by_an_older_reconciliation(): void {
		$id     = $this->upload( 'photo.jpg' );
		$key    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$first  = array(
			'key'   => $key,
			'token' => 'first',
		);
		$second = array(
			'key'   => $key,
			'token' => 'second',
		);
		add_post_meta( $id, StaleGuard::META, $first );
		$insert   = static function ( $check, $object_id, $meta_key ) use ( $id, $second, &$inserted ) {
			if ( ! $inserted && $object_id === $id && StaleGuard::META === $meta_key ) {
				$inserted = true;
				add_post_meta( $id, StaleGuard::META, $second );
			}
			return $check;
		};
		$inserted = false;
		add_filter( 'delete_post_metadata', $insert, 10, 3 );
		try {
			$this->assertFalse( Lock::with( $id, static fn(): bool => StaleGuard::reconcile( $id ) ) );
		} finally {
			remove_filter( 'delete_post_metadata', $insert );
		}
		$this->assertSame( array( $second ), get_post_meta( $id, StaleGuard::META, false ) );
		$this->assertTrue( Lock::with( $id, static fn(): bool => StaleGuard::reconcile( $id ) ) );
	}

	public function test_a_marker_save_failure_is_logged_without_deleting_old_files(): void {
		list( $id, $versions ) = $this->optimized_image();
		$key                   = (string) array_key_first( $versions );
		$original              = OriginalStore::path( $key );
		$original_bytes        = file_get_contents( $original );
		$version_bytes         = file_get_contents( $versions[ $key ] );
		$fail                  = static fn( $check, $object_id, $meta_key ) => $object_id === $id && StaleGuard::META === $meta_key ? false : $check;
		add_filter( 'add_post_metadata', $fail, 10, 3 );
		try {
			StaleGuard::during( $id, static fn() => StaleGuard::on_size_written( FileSet::path_for( $key ) ) );
		} finally {
			remove_filter( 'add_post_metadata', $fail );
		}
		$this->assertSame( array(), StaleGuard::marked( $id ) );
		$this->assertSame( $original_bytes, file_get_contents( $original ) );
		$this->assertSame( $version_bytes, file_get_contents( $versions[ $key ] ) );
		$log = Logger::for_attachment( $id )[0];
		$this->assertSame( 'rewrite-unmarked', $log['reason'] );
		$this->assertSame( $key, $log['files'][0]['key'] );
	}

	public function test_a_failed_reconciliation_keeps_its_marker(): void {
		list( $id, $versions ) = $this->optimized_image();
		$key                   = (string) array_key_first( $versions );
		$usage                 = OriginalStore::usage();
		$bytes                 = State::originals( $id )[ $key ]['bytes'];
		add_post_meta(
			$id,
			StaleGuard::META,
			array(
				'key'   => $key,
				'token' => 'rewrite',
			)
		);
		$fail = static fn( $check, $object_id, $meta_key ) => $object_id === $id && State::ORIGINALS_META === $meta_key ? false : $check;
		add_filter( 'update_post_metadata', $fail, 10, 3 );
		try {
			$this->assertFalse( Lock::with( $id, static fn(): bool => StaleGuard::reconcile( $id ) ) );
		} finally {
			remove_filter( 'update_post_metadata', $fail );
		}
		$this->assertArrayHasKey( $key, StaleGuard::marked( $id ) );
		$this->assertNull( FileSet::file( $id, $key, false )['original'] );
		$this->assertSame( $usage, OriginalStore::usage() );
		$this->assertTrue( Lock::with( $id, static fn(): bool => StaleGuard::reconcile( $id ) ) );
		$this->assertArrayNotHasKey( $key, State::originals( $id ) );
		$this->assertSame( $usage - $bytes, OriginalStore::usage() );
	}

	public function test_a_file_rewritten_behind_our_back_loses_its_version_when_a_job_starts(): void {
		list( $id, $versions ) = $this->optimized_image();
		$key                   = (string) array_key_first( $versions );
		// Another plugin writes the file again under the same name.
		copy( dirname( __DIR__ ) . '/fixtures/photo.jpg', (string) FileSet::path_for( $key ) );

		$this->assertIsArray( JobService::start( $id, get_current_user_id() ) );

		$this->assertFileDoesNotExist( $versions[ $key ] );
		$this->assertArrayNotHasKey( $key, State::get( $id )['versions'] );
		$this->assertCount( count( $versions ) - 1, State::get( $id )['versions'] );
	}

	public function test_a_renamed_file_takes_its_version_along(): void {
		list( $id, $versions ) = $this->optimized_image();
		$from                  = (string) array_key_first( $versions );
		$old                   = (string) FileSet::path_for( $from );
		$new                   = dirname( $old ) . '/renamed-' . wp_basename( $old );
		// Another plugin renames the main file and updates the attachment.
		rename( $old, $new );
		update_attached_file( $id, $new );
		$to = (string) FileSet::key_for( $new );

		Reconciler::reconcile( $id );

		$this->assertFileDoesNotExist( $versions[ $from ] );
		$this->assertSame( 'webp version of ' . $from, file_get_contents( Versions::path( $new, 'webp' ) ) );
		$state = State::get( $id )['versions'];
		$this->assertArrayNotHasKey( $from, $state );
		$this->assertSame( (int) filesize( Versions::path( $new, 'webp' ) ), $state[ $to ]['webp']['bytes'] );
		$this->assertArrayHasKey( 'webp', FileSet::file( $id, $to )['versions'] );
		wp_delete_file( Versions::path( $new, 'webp' ) );
		wp_delete_file( $new );
	}

	public function test_a_kept_file_rewritten_behind_our_back_loses_its_version_when_a_job_starts(): void {
		// Files the plugin left as they were, each with a version.
		$id       = $this->upload( 'photo.jpg' );
		$versions = $this->with_versions( $id );
		$key      = (string) array_key_first( $versions );
		$path     = (string) FileSet::path_for( $key );
		// Another plugin writes the file again under the same name.
		$editor = wp_get_image_editor( $path );
		$editor->set_quality( 40 );
		$this->assertIsArray( $editor->save( $path ) );

		$this->assertIsArray( JobService::start( $id, get_current_user_id() ) );

		$this->assertFileDoesNotExist( $versions[ $key ] );
		$this->assertArrayNotHasKey( $key, State::get( $id )['versions'] );
		$this->assertCount( count( $versions ) - 1, State::get( $id )['versions'], 'Unchanged files keep theirs.' );
	}

	public function test_a_renamed_kept_file_takes_its_version_along(): void {
		$id   = $this->upload( 'photo.jpg' );
		$from = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$this->with_versions( $id, array( $from ) );
		$old = (string) FileSet::path_for( $from );
		$new = dirname( $old ) . '/renamed-' . wp_basename( $old );
		rename( $old, $new );
		update_attached_file( $id, $new );
		$to = (string) FileSet::key_for( $new );

		Reconciler::reconcile( $id );

		$this->assertFileDoesNotExist( Versions::path( $old, 'webp' ) );
		$this->assertSame( 'webp version of ' . $from, file_get_contents( Versions::path( $new, 'webp' ) ) );
		$this->assertSame( array( $to ), array_keys( State::get( $id )['versions'] ) );
		wp_delete_file( Versions::path( $new, 'webp' ) );
		wp_delete_file( $new );
	}

	public function test_forgetting_a_file_with_only_a_version_deletes_it(): void {
		$id       = $this->upload( 'photo.jpg' );
		$key      = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$versions = $this->with_versions( $id, array( $key ) );

		$this->assertTrue( OriginalStore::forget_file( $id, $key ) );
		$this->assertFileDoesNotExist( $versions[ $key ] );
		$this->assertSame( array(), State::get( $id )['versions'] );
		$this->assertTrue( OriginalStore::forget_file( $id, $key ), 'Nothing left to forget.' );
	}

	/**
	 * Uninstall keeps versions only when both the images and the records stay.
	 */
	public function test_uninstall_deletes_versions_with_the_originals_or_the_records(): void {
		$cases = array(
			array( 'keep', false, true ),
			array( 'keep', true, false ),
			array( 'delete', false, false ),
			array( 'restore', false, false ),
		);
		foreach ( $cases as list( $images, $records, $kept ) ) {
			list( $id, $versions ) = $this->optimized_image();
			Settings::update(
				array(
					'uninstall' => array(
						'images'  => $images,
						'records' => $records,
					),
				)
			);

			$this->purged = array();

			Uninstaller::site();

			$label = "$images, records " . ( $records ? 'removed' : 'kept' );
			foreach ( $versions as $path ) {
				$this->assertSame( $kept, file_exists( $path ), $label );
				// Cached pages that name a deleted version are purged.
				$this->assertSame( ! $kept, in_array( $this->url( $path ), $this->purged, true ), $label );
			}
			$this->assertSame( $kept, (bool) State::get( $id )['versions'], $label );
			Installer::install();
		}
	}

	public function test_uninstall_keeps_the_record_of_a_version_it_cannot_delete(): void {
		$id   = $this->upload( 'photo.jpg' );
		$key  = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$path = $this->with_versions( $id, array( $key ) )[ $key ];
		$veto = static fn( $file ) => $file === $path ? '' : $file;
		Settings::update(
			array(
				'uninstall' => array(
					'images'  => 'keep',
					'records' => true,
				),
			)
		);
		add_filter( 'wp_delete_file', $veto );
		try {
			Uninstaller::site();
		} finally {
			remove_filter( 'wp_delete_file', $veto );
		}

		$this->assertFileExists( $path );
		$this->assertFalse( State::get( $id )['versions'][ $key ]['webp']['deliverable'] );
		Installer::install();
		$result = Versions::delete_everywhere();
		$this->assertSame( 0, $result['failed'] );
		$this->assertFileDoesNotExist( $path );
	}
}
