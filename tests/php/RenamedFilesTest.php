<?php
/**
 * Files another plugin renamed or deleted after they were optimized.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Install\Uninstaller;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\FilePolicy;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\Reconciler;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;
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

		$result = OriginalStore::restore( $id, FileSet::with_backups( $id ) );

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

		$result = OriginalStore::restore( $id, FileSet::with_backups( $id ) );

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
		OriginalStore::restore( $id, FileSet::with_backups( $id ) );

		$this->assertSame( $record, State::get( $id )['files'][ $key ], 'The original may be the only one of a file still on disk.' );
		$this->assertFileExists( OriginalStore::path( $key ) );
		$this->assertSame( $sha1, sha1_file( $path ), 'It is no longer the attachment\'s file.' );
	}

	public function test_names_outside_uploads_are_left_alone(): void {
		$id = $this->upload( 'photo.jpg' );
		update_post_meta( $id, State::ORIGINALS_META, array( '../../escape.jpg' => array( 'sha1' => 'x' ) ) );

		Reconciler::reconcile( $id );

		$this->assertArrayHasKey( '../../escape.jpg', State::originals( $id ) );
		$this->assertSame( array(), OriginalStore::restore( $id, FileSet::with_backups( $id ) )['restored'] );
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
			Reconciler::invalidate_file( $id, (string) $current );
		}
		$this->assertSame( array( $key ), array_keys( State::originals( $id ) ) );

		$response = rest_do_request( new WP_REST_Request( 'POST', "/open-optimizer/v1/media/$id/restore" ) );

		$this->assertSame( 'open_optimizer_no_originals', $response->as_error()->get_error_code() );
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

		$this->assertContains( $new, OriginalStore::restore( $id, FileSet::with_backups( $id ) )['restored'] );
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

	/**
	 * Mirrors a file, the way an image editing plugin changes it in place.
	 *
	 * @param string $path File.
	 */
	private function edit( string $path ): void {
		$editor = wp_get_image_editor( $path );
		$this->assertNotWPError( $editor );
		$editor->flip( true, false );
		$this->assertIsArray( $editor->save( $path, 'image/jpeg' ) );
		clearstatcache();
	}

	/**
	 * The originals set aside for an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, array<string, mixed>>
	 */
	private function set_aside( int $id ): array {
		return array_filter( State::originals( $id ), array( OriginalStore::class, 'is_kept_key' ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * @dataProvider data_ways_to_reconcile
	 * @param string $how Restore or optimize.
	 */
	public function test_a_file_changed_and_then_renamed_keeps_its_original( string $how ): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$this->edit( (string) get_attached_file( $id ) );
		$edited = sha1_file( (string) get_attached_file( $id ) );
		$new    = $this->rename( $id );

		if ( 'restore' === $how ) {
			rest_do_request( new WP_REST_Request( 'POST', "/open-optimizer/v1/media/$id/restore" ) );
			$this->assertSame( $edited, sha1_file( (string) FileSet::path_for( $new ) ), 'Restore leaves the edited picture alone.' );
		}
		$this->optimize( $id );

		$kept = $this->set_aside( $id );
		$this->assertCount( 1, $kept, 'Only the main file: the sizes can be made again.' );
		$key = (string) array_key_first( $kept );
		$this->assertSame( $before[ $old ], $kept[ $key ]['sha1'] );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $key ) ) );
		$this->assertFileDoesNotExist( OriginalStore::path( $old ) );
		$this->assertArrayNotHasKey( $old, State::get( $id )['files'] );
		$this->assertSame( $edited, State::originals( $id )[ $new ]['sha1'], 'The new file starts from what it was.' );
		$this->assertSame( array_sum( array_column( State::originals( $id ), 'bytes' ) ), OriginalStore::recalculate_usage() );

		// It stays as it is, and is logged once.
		$this->assertNull( Reconciler::reconcile( $id ) );
		$this->assertSame( $kept, $this->set_aside( $id ) );
		$logged = array_values( array_filter( Logger::for_attachment( $id ), static fn( array $row ): bool => 'original-kept' === $row['reason'] ) );
		$this->assertCount( 1, $logged );
		$this->assertSame( $key, $logged[0]['files'][0]['key'] );

		$this->assertNotContains( $key, OriginalStore::restore( $id, FileSet::with_backups( $id ) )['restored'] );
		$this->assertFalse( RestoreAll::restorable( $id ), 'Nothing left to put back.' );
		wp_delete_attachment( $id, true );
		$this->assertFileDoesNotExist( OriginalStore::path( $key ) );
	}

	/**
	 * @return array<string, string[]>
	 */
	public function data_ways_to_reconcile(): array {
		return array(
			'restore'  => array( 'restore' ),
			'optimize' => array( 'optimize' ),
		);
	}

	public function test_an_upload_with_the_old_name_does_not_get_the_kept_original(): void {
		$id     = $this->upload( 'photo.jpg' );
		$path   = (string) get_attached_file( $id );
		$before = $this->optimize( $id );
		$this->edit( $path );
		$this->rename( $id );
		$this->assertNull( Reconciler::reconcile( $id ) );

		$other = $this->upload( 'photo.jpg' );
		$this->assertSame( $path, get_attached_file( $other ), 'The name is free again.' );
		$this->edit( $path );
		$own = sha1_file( $path );
		$this->optimize( $other );
		$key = (string) FileSet::key_for( $path );
		$this->assertSame( $own, State::originals( $other )[ $key ]['sha1'] );
		$this->assertSame( array( $before[ $key ] ), array_column( $this->set_aside( $id ), 'sha1' ) );
	}

	/**
	 * @dataProvider data_kept_like_uploads
	 * @param string $name Name of the uploaded file.
	 */
	public function test_an_upload_named_like_a_kept_original_is_a_normal_file( string $name ): void {
		$tmp = get_temp_dir() . $name;
		copy( dirname( __DIR__ ) . '/fixtures/photo.jpg', $tmp );
		$id = (int) self::factory()->attachment->create_upload_object( $tmp );
		wp_delete_file( $tmp );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$this->assertFalse( OriginalStore::is_kept_key( $old ) );
		$new = $this->rename( $id );
		$this->optimize( $id );

		$this->assertSame( $before[ $old ], State::originals( $id )[ $new ]['sha1'], 'The original follows the new name.' );
		$this->assertFileDoesNotExist( OriginalStore::path( $old ) );
		rest_do_request( new WP_REST_Request( 'POST', "/open-optimizer/v1/media/$id/restore" ) );
		$this->assertSame( $before[ $old ], sha1_file( (string) FileSet::path_for( $new ) ) );
	}

	/**
	 * @return array<string, string[]>
	 */
	public function data_kept_like_uploads(): array {
		return array(
			'a kept original, downloaded and uploaded again' => array( wp_basename( OriginalStore::kept_key( 'photo.jpg' ) ) ),
			'the same with a dot' => array( 'photo.oo-kept-abcdefgh.jpg' ),
		);
	}

	public function test_a_main_file_deleted_without_a_new_one_loses_its_original(): void {
		add_filter( 'big_image_size_threshold', static fn(): int => 1000 );
		$id = $this->upload( 'photo.jpg' );
		$this->optimize( $id );
		$path = (string) wp_get_original_image_path( $id );
		$key  = (string) FileSet::key_for( $path );
		$this->assertArrayHasKey( $key, State::originals( $id ) );

		// What plugins that save space do: only the scaled file stays.
		wp_delete_file( $path );
		$meta = (array) wp_get_attachment_metadata( $id );
		unset( $meta['original_image'] );
		wp_update_attachment_metadata( $id, $meta );

		$this->assertNull( Reconciler::reconcile( $id ) );
		$this->assertArrayNotHasKey( $key, State::originals( $id, true ) );
		$this->assertSame( array(), $this->set_aside( $id ) );
		$this->assertFileDoesNotExist( OriginalStore::path( $key ) );
	}

	public function test_a_failed_save_leaves_the_original_where_it_was(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$this->edit( (string) get_attached_file( $id ) );
		$this->rename( $id );
		$veto = static fn( $check, $post_id, $key ) => $id === $post_id && State::ORIGINALS_META === $key ? false : $check;
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		$this->assertWPError( Reconciler::reconcile( $id ) );
		remove_filter( 'update_post_metadata', $veto );
		$this->assertSame( $before[ $old ], State::originals( $id )[ $old ]['sha1'] );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $old ) ) );

		$this->assertNull( Reconciler::reconcile( $id ) );
		$this->assertCount( 1, $this->set_aside( $id ) );
	}

	/**
	 * @dataProvider data_generated_names
	 * @param bool     $expected Whether WordPress made it from another file.
	 * @param string   $key      File key.
	 * @param string[] $others   The attachment's other files.
	 */
	public function test_is_generated( bool $expected, string $key, array $others ): void {
		$this->assertSame( $expected, FilePolicy::is_generated( $key, array_merge( array( $key ), $others ) ) );
	}

	/**
	 * @return array<string, array{0: bool, 1: string, 2: string[]}>
	 */
	public function data_generated_names(): array {
		return array(
			'main file'               => array( false, '2026/12/photo.jpg', array( '2026/12/photo-300x200.jpg' ) ),
			'size'                    => array( true, '2026/12/photo-300x200.jpg', array( '2026/12/photo.jpg' ) ),
			'size in another format'  => array( true, '2026/12/photo-300x200.webp', array( '2026/12/photo.jpg' ) ),
			'size of a scaled image'  => array( true, '2026/12/photo-300x200.jpg', array( '2026/12/photo-scaled.jpg' ) ),
			'scaled'                  => array( true, '2026/12/photo-scaled.jpg', array( '2026/12/photo.jpg' ) ),
			'scaled is the main file' => array( false, '2026/12/photo-scaled.jpg', array( '2026/12/photo-300x200.jpg' ) ),
			'named like a size'       => array( false, '2026/12/map-10x10.jpg', array( '2026/12/map-10x10-300x200.jpg' ) ),
			'another folder'          => array( false, '2026/12/photo-300x200.jpg', array( '2026/11/photo.jpg' ) ),
		);
	}

	public function test_a_renamed_restored_file_takes_its_copy_along(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		OriginalStore::restore( $id, FileSet::with_backups( $id ) );
		$new = $this->rename( $id );

		Reconciler::reconcile( $id );

		$this->assertSame( $before[ $old ], State::originals( $id )[ $new ]['sha1'] );
		$this->assertArrayNotHasKey( $new, State::get( $id )['files'] );
		$this->assertSame( $before[ $old ], FileSet::file( $id, $new )['fingerprint'] );
	}

	public function test_a_rename_conflict_protects_both_copies_until_resolved(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$record = State::get( $id )['files'][ $old ];
		$new    = $this->rename( $id );
		file_put_contents( OriginalStore::path( $new ), 'in the way' );

		$job = JobService::start( $id, get_current_user_id() );
		$this->assertWPError( $job );
		$this->assertSame( 'open_optimizer_rename_conflict', $job->get_error_code() );
		$request = new WP_REST_Request( 'POST', "/open-optimizer/v1/media/$id/restore" );
		$this->assertSame( 409, rest_do_request( $request )->get_status() );
		$this->assertContains( $id, RestoreAll::all()['failed_ids'] );
		$this->assertSame( $record, State::get( $id )['files'][ $old ] );
		$this->assertSame( $before[ $old ], State::originals( $id )[ $old ]['sha1'] );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $old ) ) );
		$this->assertSame( 'in the way', file_get_contents( OriginalStore::path( $new ) ) );
		$this->assertSame( $record['optimized_sha1'], sha1_file( (string) FileSet::path_for( $new ) ) );

		wp_delete_file( OriginalStore::path( $new ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( $before[ $old ], sha1_file( (string) FileSet::path_for( $new ) ) );
	}

	public function test_bulk_skips_an_ambiguous_rename_without_guessing(): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$new    = $this->rename( $id );
		$meta   = wp_get_attachment_metadata( $id );
		$size   = reset( $meta['sizes'] );
		$path   = (string) FileSet::path_for( $new );
		$this->assertTrue( copy( $path, dirname( $path ) . '/' . $size['file'] ) );

		$run = BulkService::start( get_current_user_id(), 'selected', array( $id ), array() );
		$this->assertIsArray( $run );
		BulkService::advance( get_current_user_id() );
		$this->assertSame( 1, BulkRepository::counts( $run['id'] )['skipped'] );
		$this->assertSame( 'done', BulkRepository::run( $run['id'] )['status'] );
		$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $old ) ) );
		$this->assertFileDoesNotExist( OriginalStore::path( $new ) );
		$this->assertArrayHasKey( $old, State::get( $id )['files'] );
	}

	/**
	 * @dataProvider failed_save_keys
	 * @param string $meta_key Post meta whose write fails.
	 */
	public function test_a_failed_record_move_can_be_retried( string $meta_key ): void {
		$id     = $this->upload( 'photo.jpg' );
		$old    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$before = $this->optimize( $id );
		$new    = $this->rename( $id );
		$veto   = static fn( $check, $post_id, $key ) => $id === $post_id && $meta_key === $key ? false : $check;
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		try {
			$this->assertWPError( Reconciler::reconcile( $id ) );
			$this->assertSame( $before[ $old ], sha1_file( OriginalStore::path( $old ) ) );
			$this->assertArrayHasKey( $old, State::originals( $id ) );
			$this->assertArrayHasKey( $old, State::get( $id )['files'] );
		} finally {
			remove_filter( 'update_post_metadata', $veto );
		}
		$this->assertNull( Reconciler::reconcile( $id ) );
		$this->assertContains( $new, OriginalStore::restore( $id, FileSet::with_backups( $id ) )['restored'] );
		$this->assertSame( $before[ $old ], sha1_file( (string) FileSet::path_for( $new ) ) );
	}

	/**
	 * @return array<string, string[]>
	 */
	public static function failed_save_keys(): array {
		return array(
			'manifest' => array( State::ORIGINALS_META ),
			'records'  => array( State::META ),
		);
	}

	/**
	 * Leave only the manifest and copy at the new name, with no other
	 * optimized sizes to qualify the attachment for a site-wide restore.
	 *
	 * @return array{int, string, string, string}
	 */
	private function interrupted_rename(): array {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$old  = $file['key'];
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		copy( $this->recompressed( $file['path'] ), $file['path'] );
		State::record_file( $id, $old, array( 'optimized_sha1' => sha1_file( $file['path'] ) ) );
		$new    = $this->rename( $id );
		$writes = array();
		$veto   = static function ( $check, $post_id, $key ) use ( $id, &$writes ) {
			if ( $id === $post_id && in_array( $key, array( State::META, State::ORIGINALS_META ), true ) ) {
				$writes[] = $key;
				if ( count( $writes ) > 1 ) {
					return false;
				}
			}
			return $check;
		};
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		try {
			$this->assertWPError( Reconciler::reconcile( $id ) );
		} finally {
			remove_filter( 'update_post_metadata', $veto );
		}
		$this->assertSame( array( State::ORIGINALS_META, State::META, State::ORIGINALS_META ), $writes );
		$this->assertSame( array( $old ), array_keys( State::get( $id )['files'] ) );
		$this->assertSame( array( $new ), array_keys( State::originals( $id ) ) );
		return array( $id, $old, $new, $file['fingerprint'] );
	}

	public function test_job_retry_rejoins_the_original_after_failed_rollback(): void {
		list( $id, $old, $new, $sha1 ) = $this->interrupted_rename();
		$record                        = State::get( $id )['files'][ $old ];
		$this->assertIsArray( JobService::start( $id, get_current_user_id() ) );
		$this->assertSame( array( $new => $record ), State::get( $id )['files'] );
		$this->assertSame( $sha1, sha1_file( OriginalStore::path( $new ) ) );
	}

	public function test_uninstall_restores_the_only_original_after_failed_rollback(): void {
		list( $id, , $new, $sha1 ) = $this->interrupted_rename();
		$this->uninstall_with_restore();
		$this->assertSame( $sha1, sha1_file( (string) FileSet::path_for( $new ) ) );
		$this->assertSame( array(), State::originals( $id ) );
	}

	private function uninstall_with_restore(): void {
		$choices = array(
			'images'  => 'restore',
			'records' => true,
		);
		Settings::update( array( 'uninstall' => $choices ) );
		Uninstaller::site();
	}

	public function test_unverified_split_keeps_the_original_on_retry_and_uninstall(): void {
		list( $id, $old, $new, $sha1 ) = $this->interrupted_rename();
		$path                          = (string) FileSet::path_for( $new );
		file_put_contents( $path, 'another edit' );
		$this->assertWPError( JobService::start( $id, get_current_user_id() ) );
		$this->uninstall_with_restore();
		$this->assertSame( 'another edit', file_get_contents( $path ) );
		$this->assertSame( $sha1, sha1_file( OriginalStore::path( $new ) ) );
		$this->assertArrayHasKey( $new, State::originals( $id ) );
		$this->assertArrayHasKey( $old, State::get( $id )['files'] );
	}

	public function test_split_with_changed_backup_does_not_claim_the_new_name(): void {
		list( $id, $old, $new ) = $this->interrupted_rename();
		file_put_contents( OriginalStore::path( $new ), 'different backup' );
		$this->assertWPError( JobService::start( $id, get_current_user_id() ) );
		$this->assertArrayHasKey( $old, State::get( $id )['files'] );
		$this->assertSame( 'different backup', file_get_contents( OriginalStore::path( $new ) ) );
	}
}
