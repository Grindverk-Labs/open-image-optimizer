<?php
/**
 * Files another plugin renamed or deleted after they were optimized.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\Reconciler;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use WP_REST_Request;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test files on local disk.

/**
 * @covers \OpenOptimizer\Originals\OriginalStore
 * @covers \OpenOptimizer\Queue\JobService
 * @covers \OpenOptimizer\Rest\MediaController
 */
class RenamedFilesTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Optimizes every file of an attachment, with a recompressed copy
	 * standing in for the browser's output.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, string> File key => SHA-1 before optimization.
	 */
	private function optimize( int $id ): array {
		$before = array();
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$before[ $key ] = $file['fingerprint'];
		}
		$job = JobService::start( $id, get_current_user_id() );
		$this->assertIsArray( $job );
		foreach ( $job['items'] as $item ) {
			$item = (array) JobRepository::item( $item['id'] );
			$this->assertIsArray( JobService::claim_item( $item ) );
			$item   = (array) JobRepository::item( $item['id'] );
			$result = JobService::record(
				$item,
				array(
					'outcome'   => 'optimized',
					'elapsedMs' => 5,
				),
				$this->recompressed( (string) FileSet::path_for( $item['file_key'] ) )
			);
			$this->assertSame( 'done', $result['status'] );
		}
		return $before;
	}

	/**
	 * A recompressed temp copy of a file: same format and dimensions, fewer bytes.
	 *
	 * @param string $path File.
	 */
	private function recompressed( string $path ): string {
		$editor = wp_get_image_editor( $path );
		$this->assertNotWPError( $editor );
		$editor->set_quality( 30 );
		$saved = $editor->save( $this->temp_path( 'optimized.jpg' ), 'image/jpeg' );
		$this->assertIsArray( $saved );
		return $saved['path'];
	}

	/**
	 * Renames the attached file and regenerates its sizes under the new
	 * name, the way Phoenix Media Rename does: the main file is moved as it
	 * is, the old sizes are deleted.
	 *
	 * @param int $id Attachment ID.
	 * @return string The new main file's key.
	 */
	private function rename( int $id ): string {
		$old  = (string) get_attached_file( $id );
		$dir  = dirname( $old );
		$meta = (array) wp_get_attachment_metadata( $id );
		$new  = $dir . '/' . wp_unique_filename( $dir, 'renamed-' . wp_basename( $old ) );
		$this->assertTrue( rename( $old, $new ) );
		foreach ( $meta['sizes'] ?? array() as $size ) {
			wp_delete_file( $dir . '/' . $size['file'] );
		}
		update_attached_file( $id, $new );
		wp_update_attachment_metadata( $id, array() );
		wp_create_image_subsizes( $new, $id );
		clearstatcache();
		return (string) FileSet::key_for( $new );
	}

	/**
	 * Deletes one size and drops it from the metadata, the way Regenerate
	 * Thumbnails' "delete old sizes" does.
	 *
	 * @param int  $id          Attachment ID.
	 * @param bool $delete_file Delete the file too.
	 * @return string The size file's key.
	 */
	private function drop_size( int $id, bool $delete_file = true ): string {
		$meta = (array) wp_get_attachment_metadata( $id );
		$name = (string) array_key_first( $meta['sizes'] );
		$path = dirname( (string) get_attached_file( $id ) ) . '/' . $meta['sizes'][ $name ]['file'];
		$key  = (string) FileSet::key_for( $path );
		unset( $meta['sizes'][ $name ] );
		wp_update_attachment_metadata( $id, $meta );
		if ( $delete_file ) {
			wp_delete_file( $path );
		}
		return $key;
	}

	public function test_restore_writes_nothing_under_names_the_attachment_no_longer_uses(): void {
		$id  = $this->upload( 'photo.jpg' );
		$old = array_keys( $this->optimize( $id ) );
		$this->rename( $id );
		$current = FileSet::size_names( $id );

		$result = OriginalStore::restore( $id );

		foreach ( $old as $key ) {
			$this->assertFileDoesNotExist( (string) FileSet::path_for( $key ), "$key is not recreated." );
			$this->assertNotContains( $key, $result['restored'] );
		}
		$this->assertSame( array(), array_diff( $result['restored'], array_keys( $current ) ) );
	}

	public function test_a_deleted_size_is_not_restored_and_the_others_are(): void {
		$id     = $this->upload( 'photo.jpg' );
		$before = $this->optimize( $id );
		$key    = $this->drop_size( $id );

		$result = OriginalStore::restore( $id );

		$this->assertFileDoesNotExist( (string) FileSet::path_for( $key ) );
		$this->assertEqualsCanonicalizing( array_diff( array_keys( $before ), array( $key ) ), $result['restored'] );
		foreach ( FileSet::for_attachment( $id ) as $current => $file ) {
			$this->assertSame( $before[ $current ], $file['fingerprint'], $current );
		}
	}

	public function test_a_job_forgets_names_whose_files_are_gone(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize( $id );
		$key   = $this->drop_size( $id );
		$copy  = OriginalStore::path( $key );
		$bytes = State::originals( $id )[ $key ]['bytes'];
		$usage = OriginalStore::usage();

		$this->assertIsArray( JobService::start( $id, get_current_user_id() ) );

		$this->assertArrayNotHasKey( $key, State::get( $id )['files'] );
		$this->assertArrayNotHasKey( $key, State::originals( $id, true ) );
		$this->assertFileDoesNotExist( $copy );
		$this->assertSame( $usage - $bytes, OriginalStore::usage() );
		$this->assertCount( count( FileSet::size_names( $id ) ), State::originals( $id ), 'The current files keep their originals.' );
	}

	public function test_a_name_whose_file_still_exists_is_kept_but_never_restored(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize( $id );
		$key    = $this->drop_size( $id, false );
		$path   = (string) FileSet::path_for( $key );
		$sha1   = sha1_file( $path );
		$record = State::get( $id )['files'][ $key ];

		Reconciler::reconcile( $id );
		OriginalStore::restore( $id );

		$this->assertSame( $record, State::get( $id )['files'][ $key ], 'The original may be the only one of a file still on disk.' );
		$this->assertFileExists( OriginalStore::path( $key ) );
		$this->assertSame( $sha1, sha1_file( $path ), 'It is no longer the attachment\'s file.' );
	}

	public function test_names_outside_uploads_are_left_alone(): void {
		$id = $this->upload( 'photo.jpg' );
		update_post_meta( $id, State::ORIGINALS_META, array( '../../escape.jpg' => array( 'sha1' => 'x' ) ) );

		Reconciler::reconcile( $id );

		$this->assertArrayHasKey( '../../escape.jpg', State::originals( $id ) );
		$this->assertSame( array(), OriginalStore::restore( $id )['restored'] );
	}

	public function test_purge_never_deletes_outside_the_originals_folder(): void {
		$id      = $this->upload( 'photo.jpg' );
		$name    = 'oo-outside-' . wp_generate_password( 8, false ) . '.txt';
		$outside = wp_get_upload_dir()['basedir'] . '/' . $name;
		file_put_contents( $outside, 'not ours' );
		$key = '../' . $name; // Resolves from the originals folder to the uploads folder.
		update_post_meta( $id, State::ORIGINALS_META, array( $key => array( 'bytes' => 8 ) ) );

		$kept   = OriginalStore::purge( $id )['kept'];
		$exists = file_exists( $outside );
		wp_delete_file( $outside );

		$this->assertTrue( $exists );
		$this->assertSame( array( $key ), $kept, 'Its entry stays tracked.' );
	}

	public function test_restore_has_nothing_to_do_when_every_copy_was_of_a_deleted_file(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize( $id );
		$key = $this->drop_size( $id );
		foreach ( array_keys( FileSet::size_names( $id ) ) as $current ) {
			OriginalStore::forget_file( $id, (string) $current );
		}
		$this->assertSame( array( $key ), array_keys( State::originals( $id ) ) );

		$response = rest_do_request( new WP_REST_Request( 'POST', "/open-optimizer/v1/media/$id/restore" ) );

		$this->assertSame( 'open_optimizer_no_originals', $response->as_error()->get_error_code() );
		$this->assertSame( array(), State::originals( $id, true ) );
	}

	public function test_batch_counts_an_image_as_unchanged_when_reconciliation_removes_its_last_original(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize( $id );
		$key = $this->drop_size( $id );
		foreach ( array_keys( FileSet::size_names( $id ) ) as $current ) {
			OriginalStore::forget_file( $id, (string) $current );
		}
		$this->assertSame( array( $key ), array_keys( State::originals( $id ) ) );
		$this->assertTrue( RestoreAll::restorable( $id ) );

		$batch = RestoreAll::batch( 0 );

		$this->assertSame( 1, $batch['unchanged'] );
		$this->assertSame( 0, $batch['failed'] );
		$this->assertSame( array(), State::originals( $id, true ) );
	}

	public function test_a_renamed_file_takes_its_record_and_copy_along(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$record = State::get( $id )['files'][ $old ];
		// A WebP version it didn't keep, and one of a size that goes away.
		$declined = array(
			'reason'        => 'not-smaller',
			'source_sha1'   => (string) sha1_file( (string) FileSet::path_for( $old ) ),
			'settings_hash' => 'h',
		);
		State::record_declined( $id, $old, 'webp', $declined );
		$gone = (string) array_key_last( $before );
		State::record_declined( $id, $gone, 'webp', $declined );
		$new = $this->rename( $id );

		$this->assertIsArray( JobService::start( $id, get_current_user_id() ) );

		$this->assertSame( $record, State::get( $id )['files'][ $new ], 'It is known as optimized.' );
		$this->assertSame( array( 'webp' ), array_keys( State::get( $id )['declined'][ $new ] ), 'Its declined version follows it.' );
		$this->assertSame( array( $new ), array_keys( State::get( $id )['declined'] ), 'The old name\'s is gone; a size that went is forgotten with its file.' );
		$entry = State::originals( $id )[ $new ];
		$this->assertSame( $new, $entry['file'] );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $new ) ) );
		$this->assertFileDoesNotExist( OriginalStore::path( $old ) );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::source_for( (array) FileSet::file( $id, $new ) ) ), 'Optimized again from the true original, not a second time.' );
		foreach ( array_keys( $before ) as $key ) {
			$this->assertArrayNotHasKey( $key, State::get( $id )['files'], 'Regenerated sizes are new files.' );
			$this->assertArrayNotHasKey( $key, State::originals( $id, true ) );
		}

		$this->assertContains( $new, OriginalStore::restore( $id )['restored'] );
		$this->assertSame( $before[ $old ], sha1_file( (string) FileSet::path_for( $new ) ) );
	}

	public function test_a_renamed_file_without_a_copy_is_not_optimized_again(): void {
		$id  = $this->upload( 'photo.jpg' );
		$old = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$this->optimize( $id );
		OriginalStore::purge( $id );
		$new = $this->rename( $id );

		Reconciler::reconcile( $id );

		$this->assertArrayNotHasKey( $old, State::get( $id )['files'] );
		$this->assertSame( 'no-original', FileSet::file( $id, $new )['reason'] );
	}

	public function test_a_renamed_restored_file_takes_its_copy_along(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		OriginalStore::restore( $id );
		$new = $this->rename( $id );

		Reconciler::reconcile( $id );

		$this->assertSame( $before[ $old ], State::originals( $id )[ $new ]['sha1'] );
		$this->assertArrayNotHasKey( $new, State::get( $id )['files'] );
		$this->assertSame( $before[ $old ], FileSet::file( $id, $new )['fingerprint'] );
	}

	public function test_a_conflicting_copy_is_preserved_and_reported_without_adoption(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$record = State::get( $id )['files'][ $old ];
		$new    = $this->rename( $id );
		file_put_contents( OriginalStore::path( $new ), 'in the way' );

		$job = JobService::start( $id, get_current_user_id() );

		$this->assertSame( $record, State::get( $id )['files'][ $new ], 'It is known as optimized.' );
		$this->assertArrayNotHasKey( $old, State::get( $id )['files'] );
		$this->assertArrayNotHasKey( $old, State::originals( $id, true ) );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $old ) ) );
		$this->assertSame( 'in the way', file_get_contents( OriginalStore::path( $new ) ) );
		$this->assertArrayNotHasKey( $new, State::originals( $id, true ), 'The file in the way is not adopted.' );
		$this->assertSame( 'no-original', FileSet::file( $id, $new )['reason'] );
		$this->assertIsArray( $job );
		$this->assertNotContains( $new, array_column( $job['items'], 'fileKey' ), 'Not optimized a second time.' );
		$this->assertNotSame( $before[ $old ], sha1_file( (string) FileSet::path_for( $new ) ) );
		$log = Logger::for_attachment( $id )[0];
		$this->assertSame( 'original-failed', $log['reason'] );
		$this->assertStringContainsString( $old, $log['files'][0]['detail'] );
		$this->assertStringContainsString( $new, $log['files'][0]['detail'] );
		$this->assertStringNotContainsString( OriginalStore::dir(), $log['files'][0]['detail'] );

		$this->assertNull( Reconciler::reconcile( $id ) );
		$other = $this->upload( 'photo.jpg' );
		$file  = $this->first_file( $other );
		$this->assertSame( $old, $file['key'], 'The old filename is reused.' );
		$other_job = JobService::start( $other, get_current_user_id() );
		$this->assertIsArray( $other_job );
		$items = array_values( array_filter( $other_job['items'], static fn( array $item ): bool => $item['fileKey'] === $old ) );
		$this->assertCount( 1, $items );
		$item = (array) JobRepository::item( $items[0]['id'] );
		$this->assertIsArray( JobService::claim_item( $item ) );
		$item   = (array) JobRepository::item( $items[0]['id'] );
		$result = JobService::record( $item, array( 'outcome' => 'optimized' ), $this->recompressed( $file['path'] ) );
		$this->assertSame( 'failed', $result['status'] );
		$this->assertSame( 'original-failed', $result['reason'] );
		$this->assertSame( $file['fingerprint'], sha1_file( $file['path'] ) );
		$this->assertArrayNotHasKey( $old, State::originals( $other, true ) );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $old ) ) );
		$this->assertSame( 'in the way', file_get_contents( OriginalStore::path( $new ) ) );
	}

	public function test_a_copy_that_cannot_be_moved_is_preserved_and_logged(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$new    = $this->rename( $id );
		$dir    = dirname( OriginalStore::path( $new ) );
		chmod( $dir, 0555 );
		try {
			$job = JobService::start( $id, get_current_user_id() );
		} finally {
			chmod( $dir, 0755 );
		}

		$this->assertIsArray( $job );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $old ) ) );
		$this->assertFileDoesNotExist( OriginalStore::path( $new ) );
		$this->assertSame( 'original-failed', Logger::for_attachment( $id )[0]['reason'] );
	}

	public function test_a_vetoed_source_deletion_preserves_both_copies(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$new    = $this->rename( $id );
		$path   = OriginalStore::path( $old );
		$veto   = static fn( string $file ): string => $file === $path ? '' : $file;
		add_filter( 'wp_delete_file', $veto );
		try {
			$job = JobService::start( $id, get_current_user_id() );
		} finally {
			remove_filter( 'wp_delete_file', $veto );
		}

		$this->assertIsArray( $job );
		$this->assertSame( $before[ $old ], sha1_file( $path ) );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $new ) ) );
		$this->assertArrayNotHasKey( $old, State::originals( $id, true ) );
		$this->assertSame( 'original-failed', Logger::for_attachment( $id )[0]['reason'] );
	}

	public function test_a_failed_manifest_write_after_a_move_is_reported_without_losing_the_copy(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$new    = $this->rename( $id );
		$block  = static function ( $result, $object_id, $key, $value ) use ( $id, $new ) {
			return $id === $object_id && State::ORIGINALS_META === $key && isset( $value[ $new ] ) ? false : $result;
		};
		add_filter( 'update_post_metadata', $block, 10, 4 );
		try {
			$result = JobService::start( $id, get_current_user_id() );
		} finally {
			remove_filter( 'update_post_metadata', $block, 10 );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'open_optimizer_reconcile_failed', $result->get_error_code() );
		$this->assertArrayHasKey( $old, State::originals( $id, true ) );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $new ) ) );
		$this->assertNull( Reconciler::reconcile( $id ) );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $new ) ) );
		$this->assertSame( 'original-failed', Logger::for_attachment( $id )[0]['reason'] );
	}

	public function test_a_failed_manifest_write_after_a_conflict_keeps_the_old_entry(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$new    = $this->rename( $id );
		file_put_contents( OriginalStore::path( $new ), 'in the way' );
		$block = static function ( $result, $object_id, $key ) use ( $id ) {
			return $id === $object_id && State::ORIGINALS_META === $key ? false : $result;
		};
		add_filter( 'update_post_metadata', $block, 10, 3 );
		add_filter( 'delete_post_metadata', $block, 10, 3 );
		try {
			$result = JobService::start( $id, get_current_user_id() );
		} finally {
			remove_filter( 'update_post_metadata', $block, 10 );
			remove_filter( 'delete_post_metadata', $block, 10 );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'open_optimizer_reconcile_failed', $result->get_error_code() );
		$this->assertArrayHasKey( $old, State::originals( $id, true ) );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $old ) ) );
		$this->assertSame( 'in the way', file_get_contents( OriginalStore::path( $new ) ) );
		$this->assertSame( 'original-failed', Logger::for_attachment( $id )[0]['reason'] );
	}

	public function test_a_failed_conflict_log_stops_reconciliation(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$new    = $this->rename( $id );
		file_put_contents( OriginalStore::path( $new ), 'in the way' );
		$table = JobRepository::table( 'oo_log' );
		$block = static function ( $query ) use ( $table ) {
			return str_starts_with( $query, "INSERT INTO `$table`" ) ? 'SELECT 1 WHERE 0' : $query;
		};
		add_filter( 'query', $block );
		try {
			$result = JobService::start( $id, get_current_user_id() );
		} finally {
			remove_filter( 'query', $block );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'open_optimizer_reconcile_failed', $result->get_error_code() );
		$this->assertArrayHasKey( $old, State::originals( $id, true ) );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $old ) ) );
		$this->assertSame( 'in the way', file_get_contents( OriginalStore::path( $new ) ) );
	}
}
