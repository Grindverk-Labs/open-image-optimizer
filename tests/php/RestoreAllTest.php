<?php
/**
 * Putting every image's originals back, in batches.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Queue\Lock;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Originals\RestoreAll
 */
class RestoreAllTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
	}

	/**
	 * Uploads an image whose files the plugin replaced.
	 *
	 * @return array{0: int, 1: array<string, string>} Attachment ID, and each file's original SHA-1 by key.
	 */
	private function replaced_image(): array {
		$id       = $this->upload( 'photo.jpg' );
		$original = array();
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$original[ $key ] = sha1_file( $file['path'] );
			OriginalStore::keep( $id, $file );
			file_put_contents( $file['path'], "optimized $id $key" );
			State::record_file( $id, $key, array( 'optimized_sha1' => sha1_file( $file['path'] ) ) );
		}
		return array( $id, $original );
	}

	public function test_batches_restore_every_image_and_say_where_to_carry_on(): void {
		list( $first, $original ) = $this->replaced_image();
		list( $second )           = $this->replaced_image();
		$this->upload( 'photo.jpg' ); // Never optimized: no originals, not counted.
		$this->assertSame( 2, RestoreAll::remaining() );

		$batch = RestoreAll::batch( 0, 1 );
		$this->assertSame( $first, $batch['after'] );
		$this->assertFalse( $batch['done'] );
		$this->assertSame( 1, $batch['restored'] );
		$this->assertSame( 1, RestoreAll::remaining() );
		foreach ( FileSet::for_attachment( $first ) as $key => $file ) {
			$this->assertSame( $original[ $key ], sha1_file( $file['path'] ), $key );
		}

		$batch = RestoreAll::batch( $batch['after'], 1 );
		$this->assertSame( $second, $batch['after'] );
		$this->assertSame( 1, $batch['restored'] );
		$batch = RestoreAll::batch( $batch['after'], 1 );
		$this->assertTrue( $batch['done'] );
		$this->assertSame( 0, $batch['restored'] );
		$this->assertSame( 0, RestoreAll::remaining() );
		$this->assertNotSame( array(), State::originals( $first ), 'The originals are kept.' );
	}

	public function test_an_image_whose_files_all_changed_since_is_left_as_it_is(): void {
		list( $id ) = $this->replaced_image();
		foreach ( FileSet::for_attachment( $id ) as $file ) {
			file_put_contents( $file['path'], 'rewritten by another plugin' );
		}

		$this->assertSame(
			array(
				'restored'   => 0,
				'partly'     => 0,
				'unchanged'  => 1,
				'failed'     => 0,
				'failed_ids' => array(),
			),
			RestoreAll::all()
		);
		$this->assertSame( 'rewritten by another plugin', file_get_contents( get_attached_file( $id ) ) );
	}

	public function test_an_image_with_a_file_changed_since_is_put_back_in_part(): void {
		list( $id, $original ) = $this->replaced_image();
		$files                 = FileSet::for_attachment( $id );
		$this->assertGreaterThan( 1, count( $files ), 'The fixture has sizes.' );
		$changed = (string) array_key_last( $files );
		file_put_contents( $files[ $changed ]['path'], 'rewritten by another plugin' );

		$batch = RestoreAll::batch( 0 );

		$this->assertSame( 1, $batch['partly'] );
		$this->assertSame( 0, $batch['restored'] );
		$key = (string) array_key_first( $files );
		$this->assertSame( $original[ $key ], sha1_file( $files[ $key ]['path'] ) );
		$this->assertSame( 'rewritten by another plugin', file_get_contents( $files[ $changed ]['path'] ) );
		$this->assertSame( 1, RestoreAll::remaining(), 'Still counted, as the page counts it.' );
	}

	public function test_an_image_whose_lock_is_held_counts_as_failed(): void {
		list( $id ) = $this->replaced_image();
		$other      = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', Lock::name( $id ) ) ) );
		add_filter( 'open_optimizer_lock_timeout', '__return_zero' );

		$batch = RestoreAll::batch( 0 );

		$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', Lock::name( $id ) ) );
		$other->close();
		$this->assertSame( 1, $batch['failed'] );
		$this->assertSame( array( $id ), $batch['failed_ids'] );
		$this->assertTrue( RestoreAll::restorable( $id ), 'Still to do.' );
	}
}
