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

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Media\FileSet
 * @covers \OpenOptimizer\Media\Support
 * @covers \OpenOptimizer\Media\State
 */
class FileSetTest extends WP_UnitTestCase {

	use UploadsFixtures;

	private const FIXTURES = __DIR__ . '/../fixtures';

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

	public function test_an_upload_over_the_default_threshold_is_scaled(): void {
		// No filter: core's own 2560 px threshold.
		foreach ( array( 'jpg', 'png' ) as $ext ) {
			$id    = $this->upload( "gen/large.$ext" );
			$files = FileSet::for_attachment( $id );

			$first = reset( $files );
			$this->assertStringEndsWith( "-scaled.$ext", $first['key'], $ext );
			$this->assertSame( array( 'full' ), $first['size_names'], $ext );
			$this->assertSame( array( 2560, 1920 ), array( $first['width'], $first['height'] ), $ext );

			$last = end( $files );
			$this->assertSame( array( 'original_image' ), $last['size_names'], $ext );
			$this->assertSame( array( 4000, 3000 ), array( $last['width'], $last['height'] ), $ext );

			foreach ( $files as $key => $file ) {
				$this->assertTrue( $file['eligible'], $key );
			}
		}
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

		$id    = $this->upload( 'graphic-alpha.png' );
		$files = FileSet::for_attachment( $id );
		$last  = end( $files );
		wp_delete_file( $last['path'] );
		$files = FileSet::for_attachment( $id );
		$this->assertSame( 'missing', end( $files )['reason'] );
	}

	/**
	 * A copy of a PNG with a chunk inserted after IHDR.
	 *
	 * @param string $fixture PNG fixture.
	 * @param string $type    Chunk type.
	 * @param string $data    Chunk data.
	 */
	private function png_with_chunk( string $fixture, string $type, string $data ): string {
		$png  = (string) file_get_contents( self::FIXTURES . '/' . $fixture );
		$ihdr = 8 + 8 + 13 + 4;
		$tmp  = $this->temp_path( 'chunk.png' );
		file_put_contents( $tmp, substr( $png, 0, $ihdr ) . pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) ) . substr( $png, $ihdr ) );
		return $tmp;
	}

	/**
	 * A copy of a WebP with a chunk appended.
	 *
	 * @param string $fixture WebP fixture.
	 * @param string $type    Chunk FourCC.
	 * @param string $data    Chunk data.
	 */
	private function webp_with_chunk( string $fixture, string $type, string $data ): string {
		$webp  = (string) file_get_contents( self::FIXTURES . '/' . $fixture );
		$chunk = $type . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' );
		$body  = substr( $webp, 8 ) . $chunk;
		$tmp   = $this->temp_path( 'chunk.webp' );
		file_put_contents( $tmp, 'RIFF' . pack( 'V', strlen( $body ) ) . $body );
		return $tmp;
	}

	public function test_animation_is_found_by_chunk_not_by_text(): void {
		$this->assertFalse( Support::is_animated( $this->png_with_chunk( 'gen/rgb8.png', 'tEXt', "Comment\0has acTL in it" ), 'image/png' ), 'Text in a still PNG.' );
		$this->assertTrue( Support::is_animated( $this->png_with_chunk( 'gen/animated.png', 'tEXt', "Comment\0" . str_repeat( 'x', 70000 ) ), 'image/png' ), 'acTL after 64 KB of metadata.' );
		$this->assertFalse( Support::is_animated( $this->webp_with_chunk( 'gen/lossy.webp', 'XMP ', '<dc:title>ANIMAL</dc:title>' ), 'image/webp' ), 'Text in a still WebP.' );
		$this->assertFalse( Support::is_animated( self::FIXTURES . '/gen/meta.webp', 'image/webp' ) );
		$this->assertTrue( Support::is_animated( self::FIXTURES . '/gen/animated.webp', 'image/webp' ) );
		$this->assertFalse( Support::is_animated( self::FIXTURES . '/gen/lossy.webp', 'image/png' ), 'Not a PNG.' );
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

	public function test_optimized_without_copy_is_ineligible(): void {
		$id  = $this->upload( 'photo.jpg' );
		$key = array_key_first( FileSet::for_attachment( $id ) );
		State::record_file( $id, $key, array( 'source_bytes' => 10 ) );

		$file = FileSet::for_attachment( $id )[ $key ];
		$this->assertSame( 'no-original', $file['reason'] );
		$this->assertSame( 10, $file['optimized']['source_bytes'] );

		update_post_meta( $id, State::ORIGINALS_META, array( $key => array( 'bytes' => 10 ) ) );
		$this->assertTrue( FileSet::for_attachment( $id )[ $key ]['eligible'] );
	}

	public function test_paths_outside_uploads_are_rejected(): void {
		$this->assertNull( FileSet::path_for( '../../wp-config.php' ) );
		$this->assertNull( FileSet::key_for( ABSPATH . 'wp-config.php' ) );

		$id = $this->upload( 'photo.jpg' );
		update_post_meta( $id, '_wp_attached_file', '../../../wp-config.php' );
		$this->assertSame( array(), array_filter( FileSet::for_attachment( $id ), static fn( $f ): bool => 'full' === $f['size_names'][0] ) );
	}

	public function test_single_file_lookup_matches_the_full_list(): void {
		$id    = $this->upload( 'photo.jpg' );
		$files = FileSet::for_attachment( $id );
		$key   = array_keys( $files )[2];

		$this->assertSame( $files[ $key ], FileSet::file( $id, $key ) );
		$this->assertSame( '', FileSet::file( $id, $key, false )['fingerprint'] );
		$this->assertNull( FileSet::file( $id, 'not/a/file.jpg' ) );
	}
}
