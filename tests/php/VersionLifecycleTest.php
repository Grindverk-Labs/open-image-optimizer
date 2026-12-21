<?php
/**
 * Versions in other formats go when their file changes or goes.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Install\Uninstaller;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\FileStore;
use OpenOptimizer\Media\SharedFiles;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\Reconciler;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Queue\JobService;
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

	public function test_panel_restores_only_verified_files_and_reports_each_outcome(): void {
		$this->check_mixed_restore( true );
	}

	public function test_batch_counts_a_mixed_restore_as_failed_but_keeps_the_successes(): void {
		$this->check_mixed_restore( false );
	}

	/**
	 * @param bool $panel Use the media REST route rather than the Tools batch.
	 */
	private function check_mixed_restore( bool $panel ): void {
		list( $id, $versions ) = $this->optimized_image();
		$keys                  = array_keys( $versions );
		$failed                = array_pop( $keys );
		$changed               = array_pop( $keys );
		$edited                = $this->edit_in_wordpress( $id );
		wp_delete_file( OriginalStore::path( $failed ) );
		file_put_contents( FileSet::path_for( $changed ), 'later edit' );
		$before = did_action( 'open_optimizer_purge_cache' );
		if ( $panel ) {
			$response = rest_do_request( new \WP_REST_Request( 'POST', "/open-optimizer/v1/media/$id/restore" ) );
			$this->assertSame( 200, $response->get_status() );
			$result = $response->get_data();
			$this->assertEqualsCanonicalizing( $keys, $result['restored'] );
			$this->assertSame( array( $failed ), $result['failed'] );
			$this->assertSame( array( $changed ), $result['skipped'] );
		} else {
			$batch = RestoreAll::batch( 0 );
			$this->assertSame( array( $id ), $batch['failed_ids'] );
			$this->assertSame( 1, $batch['failed'] );
			$this->assertSame( 0, $batch['partly'] );
		}
		$this->assertSame( $before + 1, did_action( 'open_optimizer_purge_cache' ) );
		$this->assertStringEqualsFile( $edited, 'edited full' );
		$this->assertStringEqualsFile( FileSet::path_for( $changed ), 'later edit' );
		$this->assertStringEqualsFile( FileSet::path_for( $failed ), 'optimized ' . $failed );
		$this->assertFileExists( $versions[ $failed ] );
		$this->assertFileDoesNotExist( $versions[ $changed ] );
		$this->assertSame( array( $failed ), array_keys( State::get( $id )['versions'] ) );
		foreach ( $keys as $key ) {
			$this->assertFileEquals( OriginalStore::path( $key ), FileSet::path_for( $key ) );
			$this->assertFileDoesNotExist( $versions[ $key ] );
		}
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		$this->assertSame( filesize( FileSet::path_for( $keys[0] ) ), $backups['full-orig']['filesize'] );
	}

	public function test_restore_deletes_the_versions_except_of_a_file_it_could_not_put_back(): void {
		list( $id, $versions ) = $this->optimized_image();
		$stuck                 = (string) array_key_last( $versions );
		// Its original is gone, so it stays optimized.
		wp_delete_file( OriginalStore::path( $stuck ) );

		$result = OriginalStore::restore( $id, FileSet::with_backups( $id ) );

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

		$result = OriginalStore::restore( $id, FileSet::with_backups( $id ) );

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

		// Deleted as Polylang does: the files another attachment uses stay.
		add_filter( 'wp_delete_file', '__return_empty_string' );
		wp_delete_attachment( $original, true );
		remove_filter( 'wp_delete_file', '__return_empty_string' );

		$this->assertSame( $records, State::get( $other )['versions'] );
		foreach ( $versions as $path ) {
			$this->assertFileExists( $path );
		}
	}

	public function test_restore_reports_leftover_webp_separately_from_the_originals_hook(): void {
		list( $id, $versions ) = $this->optimized_image();
		$key                   = array_key_first( $versions );
		$path                  = $versions[ $key ];
		$hook                  = null;
		add_action(
			'open_optimizer_restored',
			static function ( $attachment_id, $result ) use ( &$hook ) {
				$hook = $result;
			},
			10,
			2
		);
		$veto = static fn( $candidate ) => $candidate === $path ? '' : $candidate;
		add_filter( 'wp_delete_file', $veto );
		try {
			$result = OriginalStore::restore( $id, FileSet::with_backups( $id ) );
			$this->assertContains( $key, $result['restored'] );
			$this->assertFileEquals( OriginalStore::path( $key ), FileSet::path_for( $key ) );
			$this->assertFileExists( $path );
			$this->assertSame( array( $key . '.webp' => 'delete-failed' ), $result['problems'] );
			unset( $result['problems'] );
			$this->assertSame( $result, $hook );
			$this->assertContains( $this->url( $path ), $this->purged );
		} finally {
			remove_filter( 'wp_delete_file', $veto );
			wp_delete_file( $path );
		}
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

	public function test_an_already_restored_file_keeps_its_original_but_loses_the_old_result_and_version(): void {
		list( $id, $versions ) = $this->optimized_image();
		$key                   = (string) array_key_first( $versions );
		$copies                = State::originals( $id );
		copy( OriginalStore::path( $key ), (string) FileSet::path_for( $key ) );

		$job = JobService::start( $id, get_current_user_id() );
		$this->assertIsArray( $job );
		$this->assertContains( $key, array_column( $job['items'], 'fileKey' ) );

		$this->assertSame( $copies, State::originals( $id ) );
		$this->assertSame( $copies[ $key ]['sha1'], sha1_file( OriginalStore::path( $key ) ) );
		$this->assertArrayNotHasKey( $key, State::get( $id )['files'] );
		$this->assertFileDoesNotExist( $versions[ $key ] );
		$this->assertArrayNotHasKey( $key, State::get( $id )['versions'] );
		$this->assertCount( count( $versions ) - 1, State::get( $id )['versions'] );
	}

	public function test_a_failed_webp_withdrawal_skips_the_image_and_leaves_the_mismatch_for_retry(): void {
		list( $id, $versions ) = $this->optimized_image();
		list( $key, $other )   = array_keys( $versions );
		$before                = State::get( $id );
		foreach ( array( $key, $other ) as $restored ) {
			copy( OriginalStore::path( $restored ), FileSet::path_for( $restored ) );
		}

		// Only block withdrawal of the first WebP. Clearing the JPEG record would succeed.
		$veto = static function ( $check, $object_id, $meta, $value ) use ( $id, $key ) {
			return $id === $object_id && State::META === $meta && ! isset( $value['versions'][ $key ] ) ? false : $check;
		};
		add_filter( 'update_post_metadata', $veto, 10, 4 );
		try {
			$run = BulkService::start( get_current_user_id(), 'selected', array( $id ), array() );
			$this->assertIsArray( $run );
			BulkService::advance( get_current_user_id() );
			$this->assertSame( 'done', BulkRepository::run( $run['id'] )['status'] );
			$this->assertSame( 1, BulkRepository::counts( $run['id'] )['skipped'] );
			$log = Logger::for_attachment( $id )[0];
			$this->assertSame( 'version-record-failed', $log['reason'] );
			$this->assertSame( $key . '.webp', $log['files'][0]['key'] );
			$this->assertSame( $before['files'], State::get( $id )['files'] );
			$this->assertSame( $before['versions'][ $key ], State::get( $id )['versions'][ $key ] );
			$this->assertStringEqualsFile( $versions[ $key ], 'webp version of ' . $key );
			$this->assertFileDoesNotExist( $versions[ $other ] );
		} finally {
			remove_filter( 'update_post_metadata', $veto );
		}

		$this->assertIsArray( JobService::start( $id, get_current_user_id() ) );
		$this->assertArrayNotHasKey( $key, State::get( $id )['files'] );
		$this->assertArrayNotHasKey( $key, State::get( $id )['versions'] );
		$this->assertFileDoesNotExist( $versions[ $key ] );
		$this->assertFileEquals( OriginalStore::path( $key ), FileSet::path_for( $key ) );
	}

	public function test_a_conflict_withdraws_all_changed_versions_even_when_a_saved_copy_is_damaged(): void {
		list( $id, $versions )     = $this->optimized_image();
		list( $edited, $restored ) = array_keys( $versions );
		$copies                    = State::originals( $id );
		file_put_contents( FileSet::path_for( $edited ), 'edited elsewhere' );
		copy( OriginalStore::path( $restored ), FileSet::path_for( $restored ) );
		file_put_contents( OriginalStore::path( $restored ), 'damaged copy' );

		$error = JobService::start( $id, get_current_user_id() );
		$this->assertWPError( $error );
		$this->assertSame( array( $edited, $restored ), $error->get_error_data()['files'] );
		$this->assertSame( $copies, State::originals( $id ) );
		$this->assertStringEqualsFile( OriginalStore::path( $restored ), 'damaged copy' );
		$this->assertSame( $copies[ $restored ]['sha1'], sha1_file( FileSet::path_for( $restored ) ) );
		$this->assertFileDoesNotExist( $versions[ $edited ] );
		$this->assertFileDoesNotExist( $versions[ $restored ] );
		unset( $versions[ $edited ], $versions[ $restored ] );
		$this->assertSame( array_keys( $versions ), array_keys( State::get( $id )['versions'] ) );
	}

	public function test_rename_preserves_a_replaced_source_and_an_occupied_target(): void {
		$id    = $this->upload( 'photo.jpg' );
		$from  = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$old   = $this->with_versions( $id, array( $from ) )[ $from ];
		$to    = $from . '-renamed.jpg';
		$new   = (string) FileSet::path_for( $to ) . '.webp';
		$other = str_repeat( 'x', (int) filesize( $old ) );
		file_put_contents( $old, $other );
		file_put_contents( $new, 'occupied' );
		try {
			FileStore::move_version_files( $id, $from, $to );
			$this->assertStringEqualsFile( $old, $other );
			$this->assertStringEqualsFile( $new, 'occupied' );
			$this->assertSame( array(), State::get( $id )['versions'] );
		} finally {
			wp_delete_file( $old );
			wp_delete_file( $new );
		}
	}

	public function test_a_failed_rename_registration_removes_the_new_webp_and_retires_the_old_name(): void {
		$id       = $this->upload( 'photo.jpg' );
		$from     = $this->first_file( $id )['key'];
		$versions = $this->with_versions( $id, array( $from ) );
		$to       = $from . '-renamed.jpg';
		$target   = FileSet::path_for( $to ) . '.webp';
		$copied   = false;
		$veto     = static function ( $check, $object_id, $meta, $value ) use ( $id, $to, $target, &$copied ) {
			if ( $id === $object_id && State::META === $meta && isset( $value['versions'][ $to ] ) ) {
				$copied = file_get_contents( $target );
				return false;
			}
			return $check;
		};
		add_filter( 'update_post_metadata', $veto, 10, 4 );
		try {
			FileStore::move_version_files( $id, $from, $to );
			$this->assertSame( 'webp version of ' . $from, $copied );
			$this->assertFileDoesNotExist( $target );
			$this->assertFileDoesNotExist( $versions[ $from ] );
			$this->assertSame( array(), State::get( $id )['versions'] );
		} finally {
			remove_filter( 'update_post_metadata', $veto );
			wp_delete_file( $target );
		}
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

	public function test_invalidating_a_file_with_only_a_version_deletes_it(): void {
		$id       = $this->upload( 'photo.jpg' );
		$key      = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$versions = $this->with_versions( $id, array( $key ) );

		$this->assertTrue( Reconciler::invalidate_file( $id, $key ) );
		$this->assertFileDoesNotExist( $versions[ $key ] );
		$this->assertSame( array(), State::get( $id )['versions'] );
		$this->assertFalse( Reconciler::invalidate_file( $id, $key ), 'Nothing left to invalidate.' );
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
}
