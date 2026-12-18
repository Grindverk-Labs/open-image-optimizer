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

	public function test_replace_optimized_updates_bytes_meta_and_state(): void {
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
			'written',
			FileStore::write_version(
				$id,
				$file['key'],
				'webp',
				$upload,
				$dest,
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
		$this->assertSame( array( $file['key'] . '.webp' => 'deleted' ), $deleted );
		$this->assertFileDoesNotExist( $dest );
		$this->assertArrayNotHasKey( $file['key'], State::get( $id )['versions'] );
	}

	public function test_a_neighbor_created_during_publication_is_not_overwritten(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$dest   = $file['path'] . '.webp';
		$upload = $this->temp_path( 'version.webp' );
		file_put_contents( $upload, 'candidate' );
		// Disk generates the temporary name after checking the destination.
		$occupy = static function ( $password ) use ( $dest ) {
			file_put_contents( $dest, 'neighbor' );
			return $password;
		};
		add_filter( 'random_password', $occupy );
		try {
			$this->assertSame( 'conflict', FileStore::write_version( $id, $file['key'], 'webp', $upload, $dest, array( 'sha1' => sha1( 'candidate' ) ) ) );
			$this->assertSame( 'neighbor', file_get_contents( $dest ) );
			$this->assertSame( array(), State::get( $id )['versions'] );
			$this->assertSame( array(), glob( $dest . '.oo-*.tmp' ) );
		} finally {
			remove_filter( 'random_password', $occupy );
			wp_delete_file( $dest );
		}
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
}
