<?php
/**
 * Working with Elementor: the HTML it saves, and WebP in its own images.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\Disk;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Settings\Settings;
use WP_HTML_Tag_Processor;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Elementor's hooks.
// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- Elementor's hooks.

/**
 * The hooks are fired, and the tags written, as Elementor 4.4.4 does.
 *
 * @covers \OpenOptimizer\Integrations\Elementor
 * @covers \OpenOptimizer\Front\Delivery
 */
class ElementorTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	private const SAVED_HTML = '_elementor_element_cache';

	/**
	 * Two images with WebP versions, and one without.
	 *
	 * @var int[]
	 */
	private array $ids;

	/**
	 * A page whose HTML Elementor saved.
	 *
	 * @var int
	 */
	private int $page;

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$this->ids = array( $this->upload( 'photo.jpg' ), $this->upload( 'photo.jpg' ), $this->upload( 'photo.jpg' ) );
		foreach ( array_slice( $this->ids, 0, 2 ) as $id ) {
			foreach ( FileSet::for_attachment( $id, false ) as $key => $file ) {
				file_put_contents( Versions::path( $file['path'], 'webp' ), 'webp' );
				State::record_version( $id, (string) $key, 'webp', array( 'sha1' => sha1( 'webp' ) ) );
			}
		}
		$this->page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $this->page, self::SAVED_HTML, '{}' );
		$this->go_to( '/' );
	}

	/**
	 * A stand-in for an Elementor widget.
	 *
	 * @param string $name    Widget name.
	 * @param mixed  $setting The setting with its images.
	 */
	private function widget( string $name, $setting ): object {
		return new class( $name, $setting ) {
			/**
			 * Settings by the name of the getter that has them.
			 *
			 * @param string $name    Widget name.
			 * @param mixed  $setting The setting with its images.
			 */
			public function __construct( private string $name, private $setting ) {}

			public function get_name(): string {
				return $this->name;
			}

			/**
			 * As in Controls_Stack.
			 *
			 * @param string $key Setting.
			 * @return mixed
			 */
			public function get_settings_for_display( $key ) {
				return 'image-carousel' === $this->name && 'carousel' === $key ? $this->setting : null;
			}

			/**
			 * As in the v4 elements.
			 *
			 * @param string $key Setting.
			 * @return mixed
			 */
			public function get_atomic_setting( string $key ) {
				return 'e-image' === $this->name && 'image' === $key ? $this->setting : null;
			}
		};
	}

	/**
	 * An attribute of every image in a widget's HTML after the filter.
	 *
	 * @param string $html      HTML.
	 * @param object $widget    Widget.
	 * @param string $attribute Attribute.
	 * @return array<int, string|true|null>
	 */
	private function images( string $html, object $widget, string $attribute = 'src' ): array {
		$tags   = new WP_HTML_Tag_Processor( apply_filters( 'elementor/widget/render_content', $html, $widget, array( 'mode' => 'normal' ) ) );
		$values = array();
		while ( $tags->next_tag( 'img' ) ) {
			$values[] = $tags->get_attribute( $attribute );
		}
		return $values;
	}

	/**
	 * Medium URLs of the three images.
	 *
	 * @return string[]
	 */
	private function urls(): array {
		return array_map( static fn( int $id ): string => (string) wp_get_attachment_image_url( $id, 'medium' ), $this->ids );
	}

	public function test_carousel_slides_are_sent_as_webp_where_they_have_a_version(): void {
		$carousel = $this->widget( 'image-carousel', array_map( static fn( int $id ): array => array( 'id' => $id ), $this->ids ) );
		$urls     = $this->urls();
		$expected = array( $urls[0] . '.webp', $urls[1] . '.webp', $urls[2] );
		$slides   = static fn( string $tag ): string => implode( '', array_map( static fn( string $url ): string => '<div class="swiper-slide"><figure>' . sprintf( $tag, $url ) . '</figure></div>', $urls ) );

		$this->assertSame( $expected, $this->images( $slides( '<img class="swiper-slide-image" src="%s" alt="" />' ), $carousel ) );

		$lazy = $slides( '<img class="swiper-slide-image swiper-lazy" data-src="%s" alt="" />' );
		$this->assertSame( $expected, $this->images( $lazy, $carousel, 'data-src' ) );
		$this->assertSame( array( null, null, null ), $this->images( $lazy, $carousel ), 'No src is added.' );
	}

	public function test_the_v4_image_is_sent_as_webp(): void {
		$full = (string) wp_get_attachment_url( $this->ids[0] );
		$url  = $this->urls()[0];
		$html = sprintf( '<img class="e-image-base" src="%1$s" width="300" srcset="%1$s 300w, %2$s 1600w" />', $url, $full );
		$this->assertSame( array( "$url.webp" ), $this->images( $html, $this->widget( 'e-image', array( 'id' => $this->ids[0] ) ) ) );
		$this->assertSame( array( "$url.webp 300w, $full.webp 1600w" ), $this->images( $html, $this->widget( 'e-image', array( 'id' => $this->ids[0] ) ), 'srcset' ) );
	}

	public function test_other_widgets_and_changed_ones_stay_as_they_are(): void {
		$html   = '<img src="' . esc_url( $this->urls()[0] ) . '" />';
		$filter = 'elementor/widget/render_content';
		$images = array( array( 'id' => $this->ids[0] ) );
		$this->assertSame( $html, apply_filters( $filter, $html, $this->widget( 'html', $images ), array() ) );
		$this->assertSame( $html, apply_filters( $filter, $html, $this->widget( 'image-carousel', null ), array() ) );
		$this->assertSame( $html, apply_filters( $filter, $html, $this->widget( 'image-carousel', array( array( 'url' => 'x' ), array( 'id' => '' ) ) ), array() ) );
		$this->assertSame( $html, apply_filters( $filter, $html, $this->widget( 'e-image', array( 'src' => 'x' ) ), array() ) );
		$this->assertSame( $html, apply_filters( $filter, $html, new \stdClass(), array() ) );
		$this->assertSame( $html, apply_filters( $filter, $html, null, array() ) );
		$this->assertNull( apply_filters( $filter, null, $this->widget( 'image-carousel', $images ), array() ) );
	}

	public function test_a_site_is_asked_about_each_image_with_only_its_own_tag(): void {
		$asked = array();
		add_filter(
			'open_optimizer_deliver_versions',
			static function ( $deliver, $id, $html, $context ) use ( &$asked ) {
				$asked[] = array( $id, $html, $context );
				return $deliver && ! str_contains( $html, 'first' );
			},
			10,
			4
		);
		$urls     = $this->urls();
		$carousel = $this->widget( 'image-carousel', array_map( static fn( int $id ): array => array( 'id' => $id ), array( ...$this->ids, $this->ids[0] ) ) );
		$tags     = array(
			"<img class=\"first\" src=\"{$urls[0]}\" />",
			"<img src=\"{$urls[1]}\" />",
			"<img src=\"{$urls[2]}\" />",
			"<img src=\"{$urls[0]}\" />",
		);
		$html     = '<div>' . implode( '</div><div>', $tags ) . '</div>';

		$this->assertSame( array( $urls[0], $urls[1] . '.webp', $urls[2], $urls[0] . '.webp' ), $this->images( $html, $carousel ) );
		$this->assertSame(
			array(
				array( $this->ids[0], $tags[0], 'elementor' ),
				array( $this->ids[1], $tags[1], 'elementor' ),
				array( $this->ids[0], $tags[3], 'elementor' ),
			),
			$asked,
			'Not about the image without a version.'
		);
	}

	public function test_saved_html_is_cleared_when_versions_are_deleted(): void {
		do_action( 'elementor/loaded' );
		Versions::delete_all( $this->ids[0] );
		$this->assertSame( '', get_post_meta( $this->page, self::SAVED_HTML, true ) );
	}

	public function test_saved_html_is_cleared_when_webp_is_turned_on_or_off_only(): void {
		do_action( 'elementor/loaded' );
		Settings::update( array( 'quality' => array( 'jpeg' => 71 ) ) );
		$this->assertSame( '{}', get_post_meta( $this->page, self::SAVED_HTML, true ), 'Another setting.' );
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$this->assertSame( '', get_post_meta( $this->page, self::SAVED_HTML, true ) );
		update_post_meta( $this->page, self::SAVED_HTML, '{}' );
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$this->assertSame( '', get_post_meta( $this->page, self::SAVED_HTML, true ) );
	}

	public function test_saved_html_stays_when_no_version_changed(): void {
		do_action( 'elementor/loaded' );
		$keys = array_keys( FileSet::for_attachment( $this->ids[2], false ) );
		Disk::purge_cache( $this->ids[2], $keys );
		do_action( 'open_optimizer_purge_cache', $this->ids[2], array( 'http://example.org/uploads/uploaded.webp' ) );
		$this->assertSame( '{}', get_post_meta( $this->page, self::SAVED_HTML, true ) );
	}

	public function test_saved_html_is_not_used_or_replaced_in_a_feed(): void {
		$this->go_to( '/?feed=rss2' );
		$this->assertTrue( is_feed() );
		$this->assertSame( '', get_post_meta( $this->page, self::SAVED_HTML, true ) );
		$this->assertSame( array(), get_post_meta( $this->page, self::SAVED_HTML, false ) );
		$this->assertFalse( update_metadata( 'post', $this->page, self::SAVED_HTML, 'jpeg' ) );
		update_post_meta( $this->page, 'another', 'value' );
		$this->assertSame( 'value', get_post_meta( $this->page, 'another', true ) );

		$this->go_to( '/' );
		$this->assertSame( '{}', get_post_meta( $this->page, self::SAVED_HTML, true ), 'Visitors keep it.' );
		update_post_meta( $this->page, self::SAVED_HTML, '[]' );
		$this->assertSame( '[]', get_post_meta( $this->page, self::SAVED_HTML, true ) );
	}

	public function test_a_feed_uses_the_saved_html_while_webp_is_off(): void {
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$this->go_to( '/?feed=rss2' );
		$this->assertSame( '{}', get_post_meta( $this->page, self::SAVED_HTML, true ) );
	}

	public function test_nothing_is_cleared_without_elementor(): void {
		$this->assertSame( 0, did_action( 'elementor/loaded' ) );
		Versions::delete_all( $this->ids[0] );
		$this->assertSame( '{}', get_post_meta( $this->page, self::SAVED_HTML, true ) );
	}
}
