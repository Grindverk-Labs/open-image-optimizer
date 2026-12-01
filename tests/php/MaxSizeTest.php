<?php
/**
 * The largest size WordPress keeps as an upload's main image.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Media\MaxSize
 */
class MaxSizeTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
	}

	/**
	 * The threshold as WordPress asks for it: for an upload, or with
	 * placeholders for the REST index (client-side media processing).
	 *
	 * @param bool $placeholders Ask without an image.
	 * @return int|false
	 */
	private function threshold( bool $placeholders = false ) {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, applied as core does.
		return $placeholders
			? apply_filters( 'big_image_size_threshold', 2560, array( 0, 0 ), '', 0 )
			: apply_filters( 'big_image_size_threshold', 2560, array( 3000, 2000 ), '/tmp/photo.jpg', 7 );
		// phpcs:enable
	}

	/**
	 * Uploads a generated JPEG.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 * @param int $id     Set to the attachment ID.
	 * @return array<string, mixed> Its metadata.
	 */
	private function upload_jpeg( int $width, int $height, int &$id = 0 ): array {
		$image = imagecreatetruecolor( $width, $height );
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 40, 120, 200 ) );
		$tmp = $this->temp_path( 'big.jpg' );
		imagejpeg( $image, $tmp, 90 );
		imagedestroy( $image );
		$id = self::factory()->attachment->create_upload_object( $tmp );
		$this->assertIsInt( $id );
		return (array) wp_get_attachment_metadata( $id );
	}

	public function test_by_default_wordpress_and_other_plugins_decide(): void {
		$this->assertSame( 2560, $this->threshold() );
		$this->assertSame( 2560, $this->threshold( true ) );
		$other = static fn() => 4000;
		add_filter( 'big_image_size_threshold', $other, 5 );
		$this->assertSame( 4000, $this->threshold() );
		remove_filter( 'big_image_size_threshold', $other, 5 );
	}

	public function test_another_size_scales_uploads_to_it(): void {
		Settings::update(
			array(
				'max_size' => array(
					'mode' => 'custom',
					'px'   => 1200,
				),
			)
		);
		$this->assertSame( 1200, $this->threshold() );
		$this->assertSame( 1200, $this->threshold( true ), 'Also for the browser (REST index).' );

		$meta = $this->upload_jpeg( 1800, 1200 );
		$this->assertSame( array( 1200, 800 ), array( $meta['width'], $meta['height'] ) );
		$this->assertStringEndsWith( '-scaled.jpg', $meta['file'] );
		$this->assertArrayHasKey( 'original_image', $meta );
	}

	public function test_off_keeps_large_uploads_as_they_are(): void {
		Settings::update( array( 'max_size' => array( 'mode' => 'off' ) ) );
		$this->assertFalse( $this->threshold() );
		$meta = $this->upload_jpeg( 2700, 1800 );
		$this->assertSame( 2700, $meta['width'] );
		$this->assertArrayNotHasKey( 'original_image', $meta );
	}

	/**
	 * Settings scaling uploads to 1,200 pixels, keeping the full-size upload
	 * or not.
	 *
	 * @param bool $keep Keep the full-size upload.
	 */
	private function scale_to_1200( bool $keep ): void {
		Settings::update(
			array(
				'setup_complete' => true,
				'max_size'       => array(
					'mode'           => 'custom',
					'px'             => 1200,
					'keep_full_size' => $keep,
				),
			)
		);
	}

	public function test_the_full_size_upload_can_be_deleted(): void {
		$this->scale_to_1200( false );
		$id   = 0;
		$meta = $this->upload_jpeg( 1800, 1200, $id );
		$this->assertArrayNotHasKey( 'original_image', $meta );
		$scaled = (string) get_attached_file( $id );
		$this->assertStringEndsWith( '-scaled.jpg', $scaled );
		$this->assertFileExists( $scaled );
		$this->assertFileDoesNotExist( str_replace( '-scaled.jpg', '.jpg', $scaled ) );
		// WordPress falls back to the scaled image.
		$this->assertSame( $scaled, wp_get_original_image_path( $id ) );
		// The image's job (queued after) has no item for it.
		$keys = array_column( JobRepository::items( (int) JobRepository::active_job_for( $id )['id'] ), 'file_key' );
		$this->assertNotEmpty( $keys );
		$this->assertNotContains( _wp_relative_upload_path( str_replace( '-scaled.jpg', '.jpg', $scaled ) ), $keys );
	}

	public function test_the_full_size_upload_is_kept_by_default_by_filter_and_outside_uploads(): void {
		$this->scale_to_1200( true );
		$this->assertArrayHasKey( 'original_image', $this->upload_jpeg( 1800, 1200 ) );

		$this->scale_to_1200( false );
		add_filter( 'open_optimizer_keep_full_size', '__return_true' );
		$this->assertArrayHasKey( 'original_image', $this->upload_jpeg( 1800, 1200 ) );
		remove_filter( 'open_optimizer_keep_full_size', '__return_true' );

		// A later metadata pass that isn't an upload's end leaves it alone.
		$this->scale_to_1200( true );
		$id   = 0;
		$meta = $this->upload_jpeg( 1800, 1200, $id );
		$this->scale_to_1200( false );
		$this->assertSame( $meta, apply_filters( 'wp_generate_attachment_metadata', $meta, $id, 'update' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		$this->assertFileExists( wp_get_original_image_path( $id ) );
	}

	public function test_the_setting_is_sanitized(): void {
		Settings::update(
			array(
				'max_size' => array(
					'mode'           => 'huge',
					'px'             => 50,
					'keep_full_size' => 0,
				),
			)
		);
		$this->assertSame(
			array(
				'mode'           => 'default',
				'px'             => 1000,
				'keep_full_size' => false,
			),
			Settings::get()['max_size']
		);
		Settings::update( array( 'max_size' => array( 'px' => 99999 ) ) );
		$this->assertSame( 10000, Settings::get()['max_size']['px'] );
	}
}
