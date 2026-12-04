<?php
/**
 * Sending browsers the WebP copies: the HTML of images.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Front\Delivery;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\Copies;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;
use WP_HTML_Tag_Processor;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's filters and Offload Media's global.

require_once __DIR__ . '/stubs/OffloadMedia.php';

/**
 * @covers \OpenOptimizer\Front\Delivery
 * @covers \OpenOptimizer\Media\Offload::offloads
 */
class DeliveryTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
		tear_down as uploads_tear_down;
	}

	/**
	 * The test image.
	 *
	 * @var int
	 */
	private int $id;

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$this->id = $this->upload( 'photo.jpg' );
	}

	public function tear_down(): void {
		unset( $GLOBALS['as3cf'] );
		// The images noted inside a <picture> last a request; here, a test.
		$noted = new \ReflectionProperty( Delivery::class, 'in_picture' );
		$noted->setAccessible( true );
		$noted->setValue( null, array() );
		$this->uploads_tear_down();
	}

	/**
	 * Gives files of the test image a WebP copy and its record.
	 *
	 * @param string[]|null $names Size names whose files get one, or null for all.
	 * @return string[] URLs of the files that have one.
	 */
	private function with_copies( ?array $names = null ): array {
		$base = wp_get_upload_dir()['baseurl'];
		$urls = array();
		foreach ( FileSet::for_attachment( $this->id, false ) as $key => $file ) {
			if ( null !== $names && ! array_intersect( $names, $file['size_names'] ) ) {
				continue;
			}
			file_put_contents( Copies::path( $file['path'], 'webp' ), 'webp' );
			State::record_copy( $this->id, (string) $key, 'webp', array( 'bytes' => 4 ) );
			$urls[] = $base . '/' . $key;
		}
		return $urls;
	}

	/**
	 * An image block for the test image, as post content stores it.
	 *
	 * @param string $size Size name.
	 */
	private function block( string $size = 'large' ): string {
		$src = (string) wp_get_attachment_image_url( $this->id, $size );
		return sprintf( '<figure class="wp-block-image size-%1$s"><img src="%2$s" alt="A photo" class="wp-image-%3$d"/></figure>', $size, $src, $this->id );
	}

	/**
	 * The attributes of every tag of a name in some HTML.
	 *
	 * @param string $html HTML.
	 * @param string $tag  Tag name.
	 * @return array<int, array<string, string|true>>
	 */
	private function tags( string $html, string $tag ): array {
		$tags = new WP_HTML_Tag_Processor( $html );
		$all  = array();
		while ( $tags->next_tag( $tag ) ) {
			$attributes = array();
			foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
				$attributes[ $name ] = $tags->get_attribute( $name );
			}
			$all[] = $attributes;
		}
		return $all;
	}

	/**
	 * The URLs of a srcset.
	 *
	 * @param string $srcset Srcset.
	 * @return string[]
	 */
	private function urls( string $srcset ): array {
		return array_map( static fn( string $c ): string => (string) strtok( trim( $c ), ' ' ), explode( ',', $srcset ) );
	}

	public function test_a_content_image_gets_a_picture_with_the_copies(): void {
		$with = $this->with_copies();
		$html = apply_filters( 'the_content', $this->block() );

		$this->assertCount( 1, $this->tags( $html, 'picture' ) );
		$this->assertSame( 'display: contents;', $this->tags( $html, 'picture' )[0]['style'] );
		$source = $this->tags( $html, 'source' );
		$this->assertCount( 1, $source );
		$this->assertSame( 'image/webp', $source[0]['type'] );
		$img = $this->tags( $html, 'img' )[0];
		$this->assertSame( $img['sizes'], $source[0]['sizes'] );
		// Every candidate of the image, each pointing to its copy.
		$this->assertSame(
			array_map( static fn( string $url ): string => $url . '.webp', $this->urls( (string) $img['srcset'] ) ),
			$this->urls( (string) $source[0]['srcset'] )
		);
		foreach ( $this->urls( (string) $img['srcset'] ) as $url ) {
			$this->assertContains( $url, $with );
		}
		// The image itself is unchanged but for the marker, and still inside its figure.
		$this->assertStringNotContainsString( '.webp', (string) $img['src'] . $img['srcset'] );
		$this->assertTrue( $img[ Delivery::MARKER ] );
		$this->assertSame( 'A photo', $img['alt'] );
		$this->assertMatchesRegularExpression( '#^<figure[^>]*><picture[^>]*><source[^>]*><img[^>]*></picture></figure>$#', trim( $html ) );
	}

	public function test_files_without_a_copy_keep_their_own_url_in_the_source(): void {
		$this->with_copies( array( 'medium', 'large' ) );
		// A recorded copy whose file is gone isn't sent either.
		$meta = wp_get_attachment_metadata( $this->id );
		wp_delete_file( dirname( (string) get_attached_file( $this->id ) ) . '/' . $meta['sizes']['large']['file'] . '.webp' );

		$html   = apply_filters( 'the_content', $this->block() );
		$source = $this->tags( $html, 'source' )[0];
		$img    = $this->tags( $html, 'img' )[0];
		$medium = (string) wp_get_attachment_image_url( $this->id, 'medium' );
		// Every width of the image is offered, so none is lost to a browser
		// that takes WebP; only medium points to its copy.
		$this->assertSame(
			array_map( static fn( string $c ): string => (string) preg_replace( '/\s+/', ' ', trim( $c ) ), explode( ',', (string) $img['srcset'] ) ),
			array_map( static fn( string $c ): string => (string) preg_replace( '/\s+/', ' ', str_replace( $medium . '.webp ', $medium . ' ', trim( $c ) ) ), explode( ',', (string) $source['srcset'] ) )
		);
		$this->assertSame(
			array( $medium . '.webp' ),
			array_values( array_filter( $this->urls( (string) $source['srcset'] ), static fn( string $url ): bool => str_ends_with( $url, '.webp' ) ) )
		);
	}

	public function test_an_image_without_copies_is_left_alone(): void {
		$plain = apply_filters( 'the_content', $this->block() );
		$this->assertStringNotContainsString( '<picture', $plain );
		$this->assertStringNotContainsString( Delivery::MARKER, $plain );

		// Nor one without an attachment ID.
		$this->with_copies();
		$html = apply_filters( 'the_content', '<img src="' . wp_get_attachment_url( $this->id ) . '" alt="">' );
		$this->assertStringNotContainsString( '<picture', $html );
		$this->assertStringNotContainsString( '.webp', $html );
	}

	public function test_a_featured_image_and_a_gallery_get_pictures(): void {
		$this->with_copies();
		$post = self::factory()->post->create();
		set_post_thumbnail( $post, $this->id );

		$featured = get_the_post_thumbnail( $post, 'medium' );
		$this->assertCount( 1, $this->tags( $featured, 'picture' ) );
		$this->assertStringContainsString( '.webp', (string) $this->tags( $featured, 'source' )[0]['srcset'] );

		$gallery = do_shortcode( '[gallery ids="' . $this->id . '"]' );
		$this->assertCount( 1, $this->tags( $gallery, 'picture' ) );
	}

	public function test_an_image_is_wrapped_once(): void {
		$this->with_copies();
		$html = apply_filters( 'the_content', $this->block() );
		// Block themes filter the whole template's image tags again.
		$this->assertSame( $html, wp_filter_content_tags( $html, 'template' ) );
		$this->assertSame( $html, apply_filters( 'the_content', $html ) );
	}

	public function test_an_image_already_inside_a_picture_is_left_alone(): void {
		$this->with_copies();
		$src  = (string) wp_get_attachment_image_url( $this->id, 'large' );
		$html = sprintf( '<picture><source type="image/avif" srcset="x.avif"><img src="%s" alt="" class="wp-image-%d"></picture>', $src, $this->id );

		$filtered = apply_filters( 'the_content', $html );
		$this->assertCount( 1, $this->tags( $filtered, 'picture' ) );
		$this->assertCount( 1, $this->tags( $filtered, 'source' ) );
	}

	public function test_the_template_pass_leaves_a_picture_alone_after_later_content(): void {
		$this->with_copies();
		$src  = (string) wp_get_attachment_image_url( $this->id, 'large' );
		$html = apply_filters( 'the_content', sprintf( '<picture><source type="image/avif" srcset="x.avif"><img src="%s" alt="" class="wp-image-%d"></picture>', $src, $this->id ) );
		// Another post's excerpt, or a widget, filtered after it.
		apply_filters( 'the_excerpt', 'An excerpt.' );

		$page = wp_filter_content_tags( $html, 'template' );
		$this->assertCount( 1, $this->tags( $page, 'picture' ) );
		$this->assertCount( 1, $this->tags( $page, 'source' ) );
	}

	public function test_an_image_wordpress_builds_gets_its_copy_beside_a_picture_in_content(): void {
		$this->with_copies();
		$src = (string) wp_get_attachment_image_url( $this->id, 'large' );
		apply_filters( 'the_content', sprintf( '<picture><source type="image/avif" srcset="x.avif"><img src="%s" alt="" class="wp-image-%d"></picture>', $src, $this->id ) );

		// The same file as a featured image or in a sidebar, outside that picture.
		$built = wp_get_attachment_image( $this->id, 'large' );
		$this->assertCount( 1, $this->tags( $built, 'picture' ) );
		$this->assertStringContainsString( '.webp', (string) $this->tags( $built, 'source' )[0]['srcset'] );
	}

	public function test_swap_points_the_urls_to_the_copies(): void {
		$with = $this->with_copies( array( 'full', 'large' ) );
		Settings::update( array( 'delivery' => 'swap' ) );

		$html = apply_filters( 'the_content', $this->block() );
		$this->assertStringNotContainsString( '<picture', $html );
		$img = $this->tags( $html, 'img' )[0];
		$this->assertSame( wp_get_attachment_image_url( $this->id, 'large' ) . '.webp', $img['src'] );
		$swapped = 0;
		foreach ( $this->urls( (string) $img['srcset'] ) as $url ) {
			if ( str_ends_with( $url, '.webp' ) ) {
				$this->assertContains( substr( $url, 0, -5 ), $with );
				++$swapped;
			} else {
				// Sizes without a copy keep their own file.
				$this->assertNotContains( $url, $with );
			}
		}
		$this->assertSame( 2, $swapped );
		// Again: nothing changes.
		$this->assertSame( $html, apply_filters( 'the_content', $html ) );
	}

	public function test_only_the_attachments_own_urls_get_copies(): void {
		$this->with_copies();
		$own  = (string) wp_get_attachment_image_url( $this->id, 'large' );
		$path = (string) wp_parse_url( $own, PHP_URL_PATH );
		$img  = fn( string $src ): string => sprintf( '<img src="%s" width="1024" height="576" alt="" class="wp-image-%d">', $src, $this->id );

		foreach ( array( 'picture', 'swap' ) as $delivery ) {
			Settings::update( array( 'delivery' => $delivery ) );
			// Another site (the address before a move), and other folders' files of the same name.
			foreach ( array( 'https://old-site.example' . $path, dirname( $own ) . '-elsewhere/' . wp_basename( $own ), str_replace( $path, '/archive' . $path, $own ) ) as $src ) {
				$this->assertNotSame( $own, $src );
				// (WordPress may add a srcset of the site's own URLs, which do have copies.)
				$this->assertStringNotContainsString( $src . '.webp', apply_filters( 'the_content', $img( $src ) ), "$delivery: $src" );
			}
			// The site's own, however it is written.
			$host = (string) wp_parse_url( $own, PHP_URL_HOST );
			foreach ( array( $own, $path, '//' . $host . $path, 'https://www.' . $host . $path . '?ver=2' ) as $src ) {
				$this->assertStringContainsString( '.jpg.webp', apply_filters( 'the_content', $img( $src ) ), "$delivery: $src" );
			}
			// A CDN that WordPress knows.
			$cdn = static fn( string $url ): string => str_replace( $host, 'cdn.example', $url ) . '?signed=a/b';
			add_filter( 'wp_get_attachment_url', $cdn );
			add_filter( 'wp_calculate_image_srcset', '__return_empty_array' );
			$this->assertStringContainsString( 'https://cdn.example' . $path . '.webp', apply_filters( 'the_content', $img( 'https://cdn.example' . $path ) ) );
			remove_filter( 'wp_get_attachment_url', $cdn );
			remove_filter( 'wp_calculate_image_srcset', '__return_empty_array' );
		}
	}

	public function test_nothing_is_rewritten_where_copies_are_not_sent(): void {
		$this->with_copies();
		$block = $this->block();
		$sent  = apply_filters( 'the_content', $block );
		$this->assertStringContainsString( '<picture', $sent );

		// Feeds.
		$this->go_to( get_feed_link() );
		$this->assertTrue( is_feed() );
		$this->assertStringNotContainsString( '<picture', apply_filters( 'the_content', $block ) );
		$this->go_to( '/' );

		// The admin.
		set_current_screen( 'edit-post' );
		$this->assertStringNotContainsString( '<picture', apply_filters( 'the_content', $block ) );
		set_current_screen( 'front' );

		// Copies off, or Modern Image Formats active.
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$this->assertStringNotContainsString( '<picture', apply_filters( 'the_content', $block ) );
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		add_filter( 'open_optimizer_versions_blocked', '__return_true' );
		$this->assertStringNotContainsString( '<picture', apply_filters( 'the_content', $block ) );
		remove_filter( 'open_optimizer_versions_blocked', '__return_true' );

		// A theme opting an image out.
		$opt_out = fn( bool $deliver, int $id ): bool => $id !== $this->id;
		add_filter( 'open_optimizer_deliver_versions', $opt_out, 10, 2 );
		$this->assertStringNotContainsString( '<picture', apply_filters( 'the_content', $block ) );
		remove_filter( 'open_optimizer_deliver_versions', $opt_out );

		$this->assertSame( $sent, apply_filters( 'the_content', $block ) );
	}

	/**
	 * A stand-in for Offload Media's main object.
	 *
	 * @param bool $copy_to_bucket Its copy-to-s3 setting.
	 * @param int  $offloaded      An attachment it has in the bucket.
	 */
	private function offload_media( bool $copy_to_bucket, int $offloaded = 0 ): void {
		$GLOBALS['as3cf'] = new class( $copy_to_bucket, $offloaded ) {
			/**
			 * Settings and the offloaded attachment.
			 *
			 * @param bool $copy      copy-to-s3.
			 * @param int  $offloaded Attachment in the bucket.
			 */
			public function __construct( private bool $copy, private int $offloaded ) {}

			/**
			 * A setting.
			 *
			 * @param string $key Setting.
			 * @return bool
			 */
			public function get_setting( string $key ) {
				return 'copy-to-s3' === $key && $this->copy;
			}

			/**
			 * Whether an attachment is in the bucket.
			 *
			 * @param int  $id                 Attachment ID.
			 * @param bool $skip_rewrite_check Check even when URLs aren't rewritten.
			 */
			public function is_attachment_served_by_provider( int $id, bool $skip_rewrite_check = false ): bool {
				return $skip_rewrite_check && $id === $this->offloaded;
			}
		};
	}

	public function test_offloaded_images_get_no_copies_and_none_are_sent(): void {
		$this->with_copies();
		$block = $this->block();

		$this->offload_media( false, $this->id );
		$this->assertStringNotContainsString( '<picture', apply_filters( 'the_content', $block ) );

		// Not this one: sent.
		$this->offload_media( false, $this->id + 1 );
		$this->assertStringContainsString( '<picture', apply_filters( 'the_content', $block ) );

		// Every upload goes to the bucket: no copies made, and the job says why.
		$this->offload_media( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$job = JobService::start( $this->id, get_current_user_id() );
		$this->assertIsArray( $job );
		$lease = JobService::claim_item( (array) JobRepository::item( $job['items'][0]['id'] ) );
		$this->assertIsArray( $lease );
		$this->assertSame( array(), $lease['targets'] );
		$result = JobService::record(
			(array) JobRepository::item( $job['items'][0]['id'] ),
			array(
				'outcome' => 'skipped',
				'reason'  => 'not-smaller',
			),
			null
		);
		$this->assertIsArray( $result );
		$this->assertSame(
			array(
				'status' => 'skipped',
				'reason' => 'offloaded',
			),
			$result['copies']['webp']
		);
	}
}
