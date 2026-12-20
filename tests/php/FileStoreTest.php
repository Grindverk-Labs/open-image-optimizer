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
use OpenOptimizer\Media\FileSet;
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

	public function test_a_vetoed_second_optimization_keeps_the_first_replacement_restorable(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$upload = $this->temp_path( 'small.jpg' );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		file_put_contents( $upload, 'first' );
		$this->assertTrue( FileStore::replace_optimized( $id, $file, $upload, array( 'optimized_sha1' => sha1( 'first' ) ) ) );
		$previous = $this->first_file( $id );
		$veto     = static fn( $check, $object_id, $key ) => $id === $object_id && State::META === $key ? false : $check;
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		file_put_contents( $upload, 'second' );
		try {
			$this->assertFalse( FileStore::replace_optimized( $id, $previous, $upload, array( 'optimized_sha1' => sha1( 'second' ) ) ) );
		} finally {
			remove_filter( 'update_post_metadata', $veto );
		}
		$this->assertStringEqualsFile( $file['path'], 'first' );
		$this->assertSame( $previous['optimized'], $this->first_file( $id )['optimized'] );
		$this->assertContains( $file['key'], OriginalStore::restore( $id, FileSet::with_backups( $id ) )['restored'] );
		$this->assertSame( $file['fingerprint'], sha1_file( $file['path'] ) );
	}

	public function test_a_job_update_during_reoptimization_keeps_the_new_file_restorable(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$upload = $this->temp_path( 'small.jpg' );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		file_put_contents( $upload, 'first' );
		$this->assertTrue( FileStore::replace_optimized( $id, $file, $upload, array( 'optimized_sha1' => sha1( 'first' ) ) ) );
		$update = static function ( $meta_id, $object_id, $key, $value ) use ( $id ) {
			if ( $id === $object_id && State::META === $key && 42 !== $value['last_job_id'] ) {
				State::set_last_job( $id, 42 );
			}
		};
		file_put_contents( $upload, 'second' );
		add_action( 'updated_post_meta', $update, 10, 4 );
		try {
			$ok = FileStore::replace_optimized( $id, $this->first_file( $id ), $upload, array( 'optimized_sha1' => sha1( 'second' ) ) );
		} finally {
			remove_action( 'updated_post_meta', $update );
		}
		$this->assertSame( 42, State::get( $id )['last_job_id'] );
		$this->assertStringEqualsFile( $file['path'], 'second' );
		$this->assertTrue( $ok );
		$this->assertContains( $file['key'], OriginalStore::restore( $id, FileSet::with_backups( $id ) )['restored'] );
		$this->assertSame( $file['fingerprint'], sha1_file( $file['path'] ) );
	}

	public function test_a_competing_record_stops_publication_without_being_undone(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$upload = $this->temp_path( 'small.jpg' );
		file_put_contents( $upload, 'candidate' );
		State::set_last_job( $id, 1 );
		$change = static function ( $meta_id, $object_id, $key, $value ) use ( $id, $file ) {
			if ( $id === $object_id && State::META === $key && sha1( 'candidate' ) === ( $value['files'][ $file['key'] ]['optimized_sha1'] ?? null ) ) {
				State::record_file( $id, $file['key'], array( 'optimized_sha1' => $file['fingerprint'] ) );
			}
		};
		add_action( 'updated_post_meta', $change, 10, 4 );
		try {
			$this->assertFalse( FileStore::replace_optimized( $id, $file, $upload, array( 'optimized_sha1' => sha1( 'candidate' ) ) ) );
		} finally {
			remove_action( 'updated_post_meta', $change );
		}
		$this->assertSame( $file['fingerprint'], sha1_file( $file['path'] ) );
		$this->assertSame( $file['fingerprint'], $this->first_file( $id )['optimized']['optimized_sha1'] );
	}

	public function test_rollback_does_not_remove_a_later_record_for_the_same_file(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$key    = $file['key'];
		$before = State::get( $id );
		$entry  = State::record_file( $id, $key, array( 'optimized_sha1' => sha1( 'candidate' ) ) );
		$this->assertNotNull( $entry );
		State::record_file( $id, $key, array( 'optimized_sha1' => $file['fingerprint'] ) );

		$this->assertFalse( State::undo_file_record( $id, $key, $before, $entry ) );
		$this->assertSame( $file['fingerprint'], $this->first_file( $id )['optimized']['optimized_sha1'] );
	}

	public function test_an_edit_during_registration_is_not_overwritten_or_claimed(): void {
		$id     = $this->upload( 'photo.jpg' );
		$file   = $this->first_file( $id );
		$upload = $this->temp_path( 'small.jpg' );
		file_put_contents( $upload, 'candidate' );
		State::record_declined( $id, $file['key'], State::FILE, array( 'reason' => 'not-smaller' ) );
		$before = State::get( $id );
		$edit   = static function ( $meta_id, $object_id, $key, $value ) use ( $id, $file ) {
			if ( $id === $object_id && State::META === $key && isset( $value['files'][ $file['key'] ] ) ) {
				file_put_contents( $file['path'], 'later edit' );
			}
		};
		add_action( 'updated_post_meta', $edit, 10, 4 );
		try {
			$this->assertFalse( FileStore::replace_optimized( $id, $file, $upload, array( 'optimized_sha1' => sha1( 'candidate' ) ) ) );
		} finally {
			remove_action( 'updated_post_meta', $edit );
		}
		$this->assertStringEqualsFile( $file['path'], 'later edit' );
		$this->assertSame( $before, State::get( $id ) );
		$this->assertSame( array(), glob( $file['path'] . '.oo-*.tmp' ) );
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
