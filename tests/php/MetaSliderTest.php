<?php
/**
 * Working with MetaSlider: files it crops again, and WebP in its slides.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Settings\Settings;
use WP_HTML_Tag_Processor;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- MetaSlider's hooks.

/**
 * The hooks are fired as MetaSlider 3.116.0 does.
 *
 * @covers \OpenOptimizer\Integrations\MetaSlider
 */
class MetaSliderTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * The slide's image.
	 *
	 * @var int
	 */
	private int $id;

	/**
	 * The slide's own post.
	 *
	 * @var int
	 */
	private int $slide;

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$this->id    = $this->upload( 'photo.jpg' );
		$this->slide = self::factory()->post->create();
		set_post_thumbnail( $this->slide, $this->id );
		foreach ( FileSet::for_attachment( $this->id, false ) as $key => $file ) {
			file_put_contents( Versions::path( $file['path'], 'webp' ), 'webp' );
			State::record_version( $this->id, (string) $key, 'webp', array( 'sha1' => sha1( 'webp' ) ) );
		}
		$this->go_to( '/' );
	}

	/**
	 * A slide's HTML after MetaSlider's filter, and its image's attributes.
	 *
	 * @param string $html    Slide HTML.
	 * @param int    $id      The slide's `id`.
	 * @param string $library Slider library.
	 * @return WP_HTML_Tag_Processor At the image.
	 */
	private function slide( string $html, int $id, string $library = 'flex' ): WP_HTML_Tag_Processor {
		$img = new WP_HTML_Tag_Processor( apply_filters( "metaslider_image_{$library}_slider_markup", $html, array( 'id' => $id ), array() ) );
		$this->assertTrue( $img->next_tag( 'img' ) );
		return $img;
	}

	public function test_every_slider_library_sends_webp(): void {
		$url = (string) wp_get_attachment_image_url( $this->id, 'medium' );
		foreach ( array( 'flex', 'nivo', 'coin', 'responsive' ) as $library ) {
			$html = '<li class="ms-image"><a href="/x"><img src="' . esc_url( $url ) . '" class="msDefaultImage" /></a></li>';
			$this->assertSame( "$url.webp", $this->slide( $html, $this->slide, $library )->get_attribute( 'src' ), $library );
		}
	}

	public function test_an_old_slide_is_the_attachment_itself(): void {
		$url = (string) wp_get_attachment_image_url( $this->id, 'medium' );
		$this->assertSame( "$url.webp", $this->slide( '<img src="' . esc_url( $url ) . '" />', $this->id )->get_attribute( 'src' ) );
	}

	public function test_lazy_loaded_urls_are_changed_and_the_placeholder_is_not(): void {
		$full        = (string) wp_get_attachment_url( $this->id );
		$medium      = (string) wp_get_attachment_image_url( $this->id, 'medium' );
		$placeholder = 'data:image/png;base64,iVBORw0KGgo=';
		$img         = $this->slide(
			sprintf( '<li><img src="%1$s" srcset="%1$s" data-ms-src="%2$s" data-ms-srcset="%2$s 1600w, %3$s 300w" /></li>', $placeholder, $full, $medium ),
			$this->slide
		);

		$this->assertSame( $placeholder, $img->get_attribute( 'src' ) );
		$this->assertSame( $placeholder, $img->get_attribute( 'srcset' ) );
		$this->assertSame( "$full.webp", $img->get_attribute( 'data-ms-src' ) );
		$this->assertSame( "$full.webp 1600w, $medium.webp 300w", $img->get_attribute( 'data-ms-srcset' ) );
	}

	public function test_an_image_in_the_caption_and_unknown_slides_stay_as_they_are(): void {
		$url  = (string) wp_get_attachment_image_url( $this->id, 'medium' );
		$html = '<li><img src="' . esc_url( $url ) . '" /><div class="caption"><img src="' . esc_url( $url ) . '" /></div></li>';
		$img  = $this->slide( $html, $this->slide );
		$this->assertTrue( $img->next_tag( 'img' ) );
		$this->assertSame( $url, $img->get_attribute( 'src' ) );

		$filter = 'metaslider_image_flex_slider_markup';
		$this->assertSame( $html, apply_filters( $filter, $html, array( 'id' => self::factory()->post->create() ), array() ), 'A slide without an image.' );
		$this->assertSame( $html, apply_filters( $filter, $html, null, null ), 'MetaSlider changed.' );
		$this->assertNull( apply_filters( $filter, null, array( 'id' => $this->slide ), array() ) );
	}

	public function test_a_crop_written_again_loses_its_record_and_version_and_others_keep_theirs(): void {
		$files = FileSet::for_attachment( $this->id );
		foreach ( $files as $key => $file ) {
			State::record_file(
				$this->id,
				(string) $key,
				array(
					'sha1'  => $file['fingerprint'],
					'bytes' => $file['bytes'],
				)
			);
		}
		$url  = (string) wp_get_attachment_image_url( $this->id, 'medium' );
		$path = dirname( (string) get_attached_file( $this->id ) ) . '/' . wp_basename( $url );
		$key  = (string) FileSet::key_for( $path );
		$this->assertArrayHasKey( $key, State::get( $this->id )['files'] );
		copy( dirname( __DIR__ ) . '/fixtures/photo.jpg', $path );

		do_action( 'metaslider_after_resize_image', $this->id, 300, 169, $url );

		$left = State::get( $this->id );
		$this->assertArrayNotHasKey( $key, $left['files'] );
		$this->assertArrayNotHasKey( $key, $left['versions'] );
		$this->assertFileDoesNotExist( "$path.webp" );
		$this->assertCount( count( $files ) - 1, $left['files'] );
		$this->assertCount( count( $files ) - 1, $left['versions'] );
	}

	public function test_a_crop_without_a_usable_name_changes_nothing(): void {
		$before = State::get( $this->id );
		do_action( 'metaslider_after_resize_image', $this->id, 300, 169, '' );
		do_action( 'metaslider_after_resize_image', false, 300, 169, 'http://example.org/a.jpg' );
		do_action( 'metaslider_after_resize_image', $this->id );
		$this->assertSame( $before, State::get( $this->id ) );
	}
}
