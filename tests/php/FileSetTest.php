<?php
/**
 * File set and support tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\Support;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Media\FileSet
 * @covers \OpenOptimizer\Media\Support
 * @covers \OpenOptimizer\Media\State
 */
class FileSetTest extends WP_UnitTestCase {

	private const FIXTURES = __DIR__ . '/../fixtures';

	public function tear_down(): void {
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Uploads a fixture through core so its sizes are generated.
	 *
	 * @param string $file Fixture path relative to tests/fixtures.
	 */
	private function upload( string $file ): int {
		// Copy first: create_upload_object() moves nothing, but keep fixtures pristine.
		$tmp = get_temp_dir() . wp_unique_filename( get_temp_dir(), wp_basename( $file ) );
		copy( self::FIXTURES . '/' . $file, $tmp );
		$id = self::factory()->attachment->create_upload_object( $tmp );
		wp_delete_file( $tmp );
		return (int) $id;
	}

	public function test_lists_full_then_sizes_small_to_large(): void {
		$id    = $this->upload( 'photo.jpg' );
		$files = FileSet::for_attachment( $id );
		$first = reset( $files );

		$this->assertSame( array( 'full' ), $first['size_names'] );
		$this->assertSame( get_attached_file( $id ), $first['path'] );

		$areas = array_map( static fn( $f ): int => $f['width'] * $f['height'], array_slice( $files, 1 ) );
		$this->assertNotEmpty( $areas );
		$sorted = $areas;
		sort( $sorted );
		$this->assertSame( $sorted, array_values( $areas ) );

		foreach ( $files as $key => $file ) {
			$this->assertSame( $key, $file['key'] );
			$this->assertSame( 'image/jpeg', $file['mime'] );
			$this->assertTrue( $file['eligible'], $key );
			$this->assertSame( sha1_file( $file['path'] ), $file['fingerprint'] );
			$this->assertSame( $file['path'], FileSet::path_for( $key ) );
		}
	}

	public function test_scaled_upload_lists_original_image_last(): void {
		add_filter( 'big_image_size_threshold', static fn() => 1000 );
		$id    = $this->upload( 'photo.jpg' );
		$files = FileSet::for_attachment( $id );

		$this->assertStringContainsString( '-scaled.', array_key_first( $files ) );
		$last = end( $files );
		$this->assertSame( array( 'original_image' ), $last['size_names'] );
		$this->assertSame( 1600, $last['width'] );
	}

	public function test_files_shared_by_several_sizes_are_listed_once(): void {
		add_filter(
			'intermediate_image_sizes_advanced',
			static function ( array $sizes ): array {
				$sizes['twin'] = $sizes['medium'];
				return $sizes;
			}
		);
		$id    = $this->upload( 'photo.jpg' );
		$files = FileSet::for_attachment( $id );

		$medium = array_values( array_filter( $files, static fn( $f ): bool => in_array( 'medium', $f['size_names'], true ) ) );
		$this->assertCount( 1, $medium );
		$this->assertEqualsCanonicalizing( array( 'medium', 'twin' ), $medium[0]['size_names'] );
		$paths = array_column( $files, 'path' );
		$this->assertSame( $paths, array_unique( $paths ) );
	}

	public function test_each_file_has_its_own_format(): void {
		add_filter( 'image_editor_output_format', static fn() => array( 'image/jpeg' => 'image/webp' ) );
		$id    = $this->upload( 'photo.jpg' );
		$files = FileSet::for_attachment( $id );

		// Core converts the main file and sizes; the uploaded JPEG becomes original_image.
		$this->assertSame( 'image/webp', reset( $files )['mime'] );
		$this->assertSame( 'image/jpeg', end( $files )['mime'] );
		$this->assertSame( array( 'original_image' ), end( $files )['size_names'] );
		foreach ( $files as $file ) {
			$this->assertTrue( $file['eligible'] );
		}
	}

	public function test_unsupported_and_missing_files_are_ineligible(): void {
		add_filter( 'open_optimizer_supported_mime_types', static fn() => array( 'image/jpeg', 'image/png' ) );
		$id = $this->upload( 'photo.webp' );
		$this->assertFalse( Support::is_supported( $id ) );
		foreach ( FileSet::for_attachment( $id ) as $file ) {
			$this->assertSame( 'unsupported-format', $file['reason'] );
		}

		$id    = $this->upload( 'photo.png' );
		$files = FileSet::for_attachment( $id );
		$last  = end( $files );
		wp_delete_file( $last['path'] );
		$files = FileSet::for_attachment( $id );
		$this->assertSame( 'missing', end( $files )['reason'] );
	}

	public function test_animated_and_over_limit_files_are_ineligible(): void {
		$id = $this->upload( 'gen/animated.webp' );
		$this->assertSame( 'animated', array_values( FileSet::for_attachment( $id ) )[0]['reason'] );
		$this->assertTrue( Support::is_animated( self::FIXTURES . '/gen/animated.png', 'image/png' ) );
		$this->assertFalse( Support::is_animated( self::FIXTURES . '/gen/rgb8.png', 'image/png' ) );

		Settings::update( array( 'limits' => array( 'max_megapixels' => 1 ) ) );
		$id    = $this->upload( 'photo.jpg' );
		$files = array_values( FileSet::for_attachment( $id ) );
		$this->assertSame( 'too-many-pixels', $files[0]['reason'] ); // 1600x900.
		$this->assertTrue( $files[1]['eligible'] );
	}

	public function test_optimized_without_backup_is_ineligible(): void {
		$id  = $this->upload( 'photo.jpg' );
		$key = array_key_first( FileSet::for_attachment( $id ) );
		State::record_file( $id, $key, array( 'source_bytes' => 10 ) );

		$file = FileSet::for_attachment( $id )[ $key ];
		$this->assertSame( 'no-backup', $file['reason'] );
		$this->assertSame( 10, $file['optimized']['source_bytes'] );

		update_post_meta( $id, State::BACKUPS_META, array( $key => array( 'bytes' => 10 ) ) );
		$this->assertTrue( FileSet::for_attachment( $id )[ $key ]['eligible'] );

		State::clear_files( $id );
		$this->assertNull( FileSet::for_attachment( $id )[ $key ]['optimized'] );
	}

	public function test_paths_outside_uploads_are_rejected(): void {
		$this->assertNull( FileSet::path_for( '../../wp-config.php' ) );
		$this->assertNull( FileSet::key_for( ABSPATH . 'wp-config.php' ) );

		$id = $this->upload( 'photo.jpg' );
		update_post_meta( $id, '_wp_attached_file', '../../../wp-config.php' );
		$this->assertSame( array(), array_filter( FileSet::for_attachment( $id ), static fn( $f ): bool => 'full' === $f['size_names'][0] ) );
	}
}
