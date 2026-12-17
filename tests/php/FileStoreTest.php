<?php
/**
 * Unit tests for Media\FileStore.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\FileStore;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Media\FileStore
 */
class FileStoreTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
	}

	public function test_replace_optimized_writes_atomically_and_updates_meta_and_state(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$upload = $this->temp_path( 'small.jpg' );
		file_put_contents( $upload, 'smaller-bytes' );
		$sha1 = (string) sha1_file( $upload );

		$ok = FileStore::replace_optimized(
			$id,
			$file,
			$upload,
			$sha1,
			array(
				'source_bytes'    => (int) $file['bytes'],
				'optimized_bytes' => strlen( 'smaller-bytes' ),
				'optimized_sha1'  => $sha1,
				'settings_hash'   => 'abc',
			)
		);

		$this->assertTrue( $ok );
		$this->assertSame( 'smaller-bytes', file_get_contents( $file['path'] ) );
		$this->assertSame( strlen( 'smaller-bytes' ), wp_get_attachment_metadata( $id )['filesize'] );
		$this->assertSame( $sha1, State::get( $id )['files'][ $file['key'] ]['optimized_sha1'] );
	}

	public function test_write_and_delete_version_files_keep_disk_and_state_in_sync(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$upload = $this->temp_path( 'version.webp' );
		file_put_contents( $upload, 'webp-bytes' );
		$dest = Versions::path( $file['path'], 'webp' );
		$sha1 = (string) sha1_file( $upload );

		$this->assertSame(
			'done',
			FileStore::write_version(
				$id,
				$file['key'],
				'webp',
				$upload,
				$dest,
				$sha1,
				array(
					'bytes'        => strlen( 'webp-bytes' ),
					'sha1'         => $sha1,
					'source_sha1'  => $file['fingerprint'],
					'source_bytes' => (int) $file['bytes'],
				)
			)
		);
		$this->assertFileExists( $dest );
		$this->assertArrayHasKey( 'webp', State::get( $id )['versions'][ $file['key'] ] );

		$deleted = FileStore::delete_version_files( $id, $file['key'], 'webp', false );
		$this->assertSame( array( $file['key'] . '.webp' ), $deleted['deleted'] );
		$this->assertSame( array(), $deleted['failed'] );
		$this->assertSame( array(), $deleted['conflicts'] );
		$this->assertFileDoesNotExist( $dest );
		$this->assertArrayNotHasKey( $file['key'], State::get( $id )['versions'] );
	}

	public function test_a_source_is_not_replaced_if_version_invalidation_cannot_be_saved(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$upload = $this->temp_path( 'smaller.jpg' );
		$webp   = Versions::path( $file['path'], 'webp' );
		file_put_contents( $upload, 'replacement' );
		file_put_contents( $webp, 'version' );
		State::record_version(
			$id,
			$file['key'],
			'webp',
			array(
				'bytes' => 7,
				'sha1'  => sha1_file( $webp ),
			)
		);
		$before = sha1_file( $file['path'] );
		$deny   = static fn( $check, $object_id, $meta_key ) => State::META === $meta_key ? false : $check;
		add_filter( 'update_post_metadata', $deny, 10, 3 );

		$written = FileStore::replace_optimized( $id, $file, $upload, (string) sha1_file( $upload ), array() );

		remove_filter( 'update_post_metadata', $deny, 10 );
		$this->assertFalse( $written );
		$this->assertSame( $before, sha1_file( $file['path'] ) );
		$this->assertSame( 'version', file_get_contents( $webp ) );
		$this->assertTrue( State::get( $id )['versions'][ $file['key'] ]['webp']['deliverable'] );
	}

	public function test_original_file_operations_reject_unsafe_keys_and_paths(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );

		$this->assertFalse( FileStore::write_original( $file['path'], ABSPATH . 'escape.jpg', $file['fingerprint'] ) );
		$this->assertFalse( FileStore::restore_original( ABSPATH . 'wp-config.php', $file['path'], 'bad' ) );
		$this->assertFalse( FileStore::restore_original( OriginalStore::path( $file['key'] ), ABSPATH . 'escape.jpg', 'bad' ) );
		$this->assertFalse( FileStore::move_original_file( '../escape.jpg', $file['key'], $file['fingerprint'] ) );
		$this->assertFalse( FileStore::delete_original_file( '../escape.jpg' ) );
		$this->assertFalse( FileStore::delete_original_file( '' ) );
	}

	public function test_creating_an_original_never_overwrites_an_existing_file(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$target = OriginalStore::path( $file['key'] );
		wp_mkdir_p( dirname( $target ) );
		file_put_contents( $target, 'existing original' );

		$this->assertFalse( FileStore::write_original( $file['path'], $target, $file['fingerprint'] ) );
		$this->assertSame( 'existing original', file_get_contents( $target ) );
	}

	public function test_a_copy_that_fails_verification_is_left_unreferenced(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$target = OriginalStore::path( $file['key'] );
		wp_mkdir_p( dirname( $target ) );

		$this->assertFalse( FileStore::write_original( $file['path'], $target, str_repeat( '0', 40 ) ) );
		$this->assertSame( $file['fingerprint'], sha1_file( $target ) );
		$this->assertFalse( OriginalStore::keep( $id, $file ) );
		$this->assertSame( $file['fingerprint'], sha1_file( $target ) );
		$this->assertSame( array(), State::originals( $id, true ) );
	}
}
