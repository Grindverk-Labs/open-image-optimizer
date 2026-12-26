<?php
/**
 * Sending browsers the WebP versions: the HTML of images.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\Versions;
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
 * @covers \OpenOptimizer\Integrations\WpOffloadMedia::is_offloaded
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
		$this->uploads_tear_down();
	}

	/**
	 * Gives files of the test image a WebP version and its record.
	 *
	 * @param string[]|null $names Size names whose files get one, or null for all.
	 * @return string[] URLs of the files that have one.
	 */
	private function with_versions( ?array $names = null ): array {
		$base = wp_get_upload_dir()['baseurl'];
		$urls = array();
		foreach ( FileSet::for_attachment( $this->id, false ) as $key => $file ) {
			if ( null !== $names && ! array_intersect( $names, $file['size_names'] ) ) {
				continue;
			}
			file_put_contents( Versions::path( $file['path'], 'webp' ), 'webp' );
			State::record_version( $this->id, (string) $key, 'webp', array( 'bytes' => 4 ) );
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

	public function test_tools_leaves_a_version_in_service_when_withdrawal_fails(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$file = $this->first_file( $this->id );
		$dest = $file['path'] . '.webp';
		$url  = wp_get_attachment_url( $this->id ) . '.webp';
		file_put_contents( $dest, 'webp' );
		State::record_version( $this->id, $file['key'], 'webp', array( 'sha1' => sha1( 'webp' ) ) );
		$veto = fn( $check, $id, $key ) => $this->id === $id && State::META === $key ? false : $check;
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		try {
			$result = rest_get_server()->dispatch( new \WP_REST_Request( 'DELETE', '/open-optimizer/v1/versions' ) )->get_data();
			$this->assertSame( 0, $result['deleted'] );
			$this->assertSame( 1, $result['files'] );
			$this->assertSame( array( $file['key'] . '.webp' => 'record-failed' ), $result['problems'] );
			$this->assertStringEqualsFile( $dest, 'webp' );
			$this->assertStringContainsString( $url, apply_filters( 'the_content', $this->block( 'full' ) ) );
		} finally {
			remove_filter( 'update_post_metadata', $veto );
			wp_delete_file( $dest );
		}
	}

	public function test_a_blocked_webp_deletion_still_stops_delivery_and_purges_the_url(): void {
		$file = $this->first_file( $this->id );
		$dest = $file['path'] . '.webp';
		$url  = wp_get_attachment_url( $this->id ) . '.webp';
		file_put_contents( $dest, 'webp' );
		State::record_version( $this->id, $file['key'], 'webp', array( 'sha1' => sha1( 'webp' ) ) );
		$purged = array();
		add_action(
			'open_optimizer_purge_cache',
			static function ( $id, $urls ) use ( &$purged ) {
				$purged[] = $urls;
			},
			10,
			2
		);
		$veto = static fn( $candidate ) => $candidate === $dest ? '' : $candidate;
		add_filter( 'wp_delete_file', $veto );
		try {
			$this->assertStringContainsString( $url, apply_filters( 'the_content', $this->block( 'full' ) ) );
			Versions::delete_all( $this->id );
			$this->assertStringEqualsFile( $dest, 'webp' );
			$this->assertStringNotContainsString( $url, apply_filters( 'the_content', $this->block( 'full' ) ) );
			$this->assertSame( array( array( $url ) ), $purged );
		} finally {
			remove_filter( 'wp_delete_file', $veto );
			wp_delete_file( $dest );
		}
	}

	public function test_a_content_image_points_to_the_versions(): void {
		$plain = $this->tags( apply_filters( 'the_content', $this->block() ), 'img' )[0];
		$with  = $this->with_versions( array( 'full', 'large' ) );
		$html  = apply_filters( 'the_content', $this->block() );
		$img   = $this->tags( $html, 'img' )[0];
		$this->assertSame( wp_get_attachment_image_url( $this->id, 'large' ) . '.webp', $img['src'] );
		$swapped = 0;
		foreach ( $this->urls( (string) $img['srcset'] ) as $url ) {
			if ( str_ends_with( $url, '.webp' ) ) {
				$this->assertContains( substr( $url, 0, -5 ), $with );
				++$swapped;
			} else {
				// Sizes without a version keep their own file.
				$this->assertNotContains( $url, $with );
			}
		}
		$this->assertSame( 2, $swapped );
		$this->assertSame( array_keys( $plain ), array_keys( $img ), 'Nothing else is added.' );
		$this->assertStringNotContainsString( '<picture', $html );

		// Again, and as block themes do for the whole template: nothing changes.
		$this->assertSame( $html, apply_filters( 'the_content', $html ) );
		$this->assertSame( $html, wp_filter_content_tags( $html, 'template' ) );
	}

	public function test_a_recorded_version_without_its_file_is_not_sent(): void {
		$this->with_versions();
		$large = (string) wp_get_attachment_image_url( $this->id, 'large' );
		wp_delete_file( dirname( (string) get_attached_file( $this->id ) ) . '/' . wp_basename( $large ) . '.webp' );

		$img = $this->tags( apply_filters( 'the_content', $this->block() ), 'img' )[0];
		$this->assertSame( $large, $img['src'] );
		$this->assertStringContainsString( wp_get_attachment_image_url( $this->id, 'medium' ) . '.webp 300w', (string) $img['srcset'] );
	}

	public function test_an_image_without_versions_is_left_alone(): void {
		$this->assertStringNotContainsString( '.webp', apply_filters( 'the_content', $this->block() ) );

		// Nor one without an attachment ID.
		$this->with_versions();
		$html = apply_filters( 'the_content', '<img src="' . wp_get_attachment_url( $this->id ) . '" alt="">' );
		$this->assertStringNotContainsString( '.webp', $html );
	}

	public function test_images_wordpress_builds_point_to_the_versions(): void {
		$this->with_versions();
		$post = self::factory()->post->create();
		set_post_thumbnail( $post, $this->id );

		foreach ( array( get_the_post_thumbnail( $post, 'medium' ), do_shortcode( '[gallery ids="' . $this->id . '"]' ) ) as $html ) {
			$img = $this->tags( $html, 'img' )[0];
			$this->assertStringEndsWith( '.webp', (string) $img['src'] );
		}
	}

	public function test_an_existing_picture_keeps_its_sources(): void {
		$this->with_versions();
		$large  = (string) wp_get_attachment_image_url( $this->id, 'large' );
		$source = '<source media="(max-width: 600px)" srcset="' . wp_get_attachment_image_url( $this->id, 'medium' ) . '">';
		$in     = sprintf( '<picture>%s<img src="%s" alt="" class="wp-image-%d"></picture>', $source, $large, $this->id );
		$built  = '<picture>' . $source . wp_get_attachment_image( $this->id, 'large' ) . '</picture>';

		// In a post, and around an image WordPress built, as themes do.
		foreach ( array( $in, $built ) as $picture ) {
			$html = apply_filters( 'the_content', $picture );
			$this->assertCount( 1, $this->tags( $html, 'picture' ) );
			$this->assertCount( 1, $this->tags( $html, 'source' ) );
			$this->assertStringContainsString( $source, $html );
			$this->assertSame( $large . '.webp', $this->tags( $html, 'img' )[0]['src'] );
		}
	}

	public function test_a_lazy_gallery_keeps_the_sizes_wordpress_adds_later(): void {
		$this->with_versions();
		$this->go_to( (string) get_permalink( self::factory()->post->create() ) );
		the_post();
		$first = '';
		foreach ( range( 1, 4 ) as $n ) {
			$first .= str_replace( 'A photo', "Photo $n", $this->block( 'medium' ) );
		}
		$img = $this->tags( apply_filters( 'the_content', $first . '[gallery size="large" ids="' . $this->id . '"]' ), 'img' )[4];
		$this->assertSame( 'lazy', $img['loading'] );
		$this->assertStringContainsString( '.webp 1024w', (string) $img['srcset'] );
		if ( function_exists( 'wp_img_tag_add_auto_sizes' ) ) {
			$this->assertStringStartsWith( 'auto, ', (string) $img['sizes'] );
		}
	}

	public function test_the_fallback_script_is_printed_only_while_versions_are_sent(): void {
		$this->assertStringContainsString( 'open-optimizer-webp-fallback', get_echo( 'wp_head' ) );
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$this->assertStringNotContainsString( 'open-optimizer-webp-fallback', get_echo( 'wp_head' ) );
	}

	public function test_only_the_attachments_own_urls_get_versions(): void {
		$this->with_versions();
		$own  = (string) wp_get_attachment_image_url( $this->id, 'large' );
		$path = (string) wp_parse_url( $own, PHP_URL_PATH );
		$img  = fn( string $src ): string => sprintf( '<img src="%s" width="1024" height="576" alt="" class="wp-image-%d">', $src, $this->id );

		// Another site (the address before a move), and other folders' files of the same name.
		foreach ( array( 'https://old-site.example' . $path, dirname( $own ) . '-elsewhere/' . wp_basename( $own ), str_replace( $path, '/archive' . $path, $own ) ) as $src ) {
			$this->assertNotSame( $own, $src );
			// (WordPress may add a srcset of the site's own URLs, which do have versions.)
			$this->assertStringNotContainsString( $src . '.webp', apply_filters( 'the_content', $img( $src ) ), $src );
		}
		// The site's own, however it is written.
		$host = (string) wp_parse_url( $own, PHP_URL_HOST );
		foreach ( array( $own, $path, '//' . $host . $path, 'https://www.' . $host . $path . '?ver=2' ) as $src ) {
			$this->assertStringContainsString( '.jpg.webp', apply_filters( 'the_content', $img( $src ) ), $src );
		}
		// A CDN that WordPress knows.
		$cdn = static fn( string $url ): string => str_replace( $host, 'cdn.example', $url ) . '?signed=a/b';
		add_filter( 'wp_get_attachment_url', $cdn );
		add_filter( 'wp_calculate_image_srcset', '__return_empty_array' );
		$this->assertStringContainsString( 'https://cdn.example' . $path . '.webp', apply_filters( 'the_content', $img( 'https://cdn.example' . $path ) ) );
		remove_filter( 'wp_get_attachment_url', $cdn );
		remove_filter( 'wp_calculate_image_srcset', '__return_empty_array' );
	}

	public function test_srcset_urls_may_have_commas(): void {
		$this->with_versions();
		$large  = (string) wp_get_attachment_image_url( $this->id, 'large' );
		$medium = (string) wp_get_attachment_image_url( $this->id, 'medium' );
		$srcset = fn( string $srcset ): string => (string) $this->tags( wp_get_attachment_image( $this->id, 'large', false, array( 'srcset' => $srcset ) ), 'img' )[0]['srcset'];

		// With and without a space between the candidates.
		foreach ( array( ', ', ',' ) as $between ) {
			$this->assertSame(
				"$large.webp?fit=1024,576 1024w, $medium.webp?fit=300,169 300w",
				$srcset( "$large?fit=1024,576 1024w{$between}$medium?fit=300,169 300w" )
			);
		}
		$this->assertSame( "$medium.webp, $large.webp 2x", $srcset( "$medium, $large 2x" ) );
		// A URL without a version stays whole.
		$cdn = 'https://cdn.example/width=300,quality=75/photo.jpg 300w';
		$this->assertSame( "$large.webp 1024w, $cdn", $srcset( "$large 1024w, $cdn" ) );
	}

	public function test_a_replaced_file_loses_its_version(): void {
		$this->with_versions();
		$file = (string) get_attached_file( $this->id );
		State::record_version(
			$this->id,
			(string) FileSet::key_for( $file ),
			'webp',
			array(
				'bytes'        => 4,
				'source_bytes' => filesize( $file ),
			)
		);
		$img = fn(): array => $this->tags( wp_get_attachment_image( $this->id, 'full' ), 'img' )[0];
		$this->assertStringEndsWith( '/photo.jpg.webp', (string) $img()['src'] );

		// Another plugin puts a new picture there, and nothing optimizes it.
		imagejpeg( imagecreatetruecolor( 1600, 900 ), $file );
		clearstatcache();
		$this->assertStringEndsWith( '/photo.jpg', (string) $img()['src'] );
		// The other files are unchanged.
		$this->assertStringContainsString( '/photo-300x169.jpg.webp 300w', (string) $img()['srcset'] );
	}

	public function test_nothing_is_rewritten_where_versions_are_not_sent(): void {
		$this->with_versions();
		$block = $this->block();
		$sent  = apply_filters( 'the_content', $block );
		$this->assertStringContainsString( '.webp', $sent );

		// Feeds.
		$this->go_to( get_feed_link() );
		$this->assertTrue( is_feed() );
		$this->assertStringNotContainsString( '.webp', apply_filters( 'the_content', $block ) );
		$this->go_to( '/' );

		// Emails: newsletters built in cron, and WooCommerce's order emails.
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertStringNotContainsString( '.webp', apply_filters( 'the_content', $block ) );
		remove_filter( 'wp_doing_cron', '__return_true' );
		$email = fn() => print( wp_get_attachment_image( $this->id ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		add_action( 'woocommerce_email_order_details', $email );
		$this->assertStringNotContainsString( '.webp', get_echo( 'do_action', array( 'woocommerce_email_order_details' ) ) );
		remove_action( 'woocommerce_email_order_details', $email );

		// The admin.
		set_current_screen( 'edit-post' );
		$this->assertStringNotContainsString( '.webp', apply_filters( 'the_content', $block ) );
		set_current_screen( 'front' );

		// Versions off, or Modern Image Formats active.
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$this->assertStringNotContainsString( '.webp', apply_filters( 'the_content', $block ) );
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		add_filter( 'open_optimizer_versions_blocked', '__return_true' );
		$this->assertStringNotContainsString( '.webp', apply_filters( 'the_content', $block ) );
		remove_filter( 'open_optimizer_versions_blocked', '__return_true' );

		// A theme opting an image out.
		$opt_out = fn( bool $deliver, int $id ): bool => $id !== $this->id;
		add_filter( 'open_optimizer_deliver_versions', $opt_out, 10, 2 );
		$this->assertStringNotContainsString( '.webp', apply_filters( 'the_content', $block ) );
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

	public function test_offloaded_images_get_no_versions_and_none_are_sent(): void {
		$this->with_versions();
		$block = $this->block();

		$this->offload_media( false, $this->id );
		$this->assertStringNotContainsString( '.webp', apply_filters( 'the_content', $block ) );

		// Not this one: sent.
		$this->offload_media( false, $this->id + 1 );
		$this->assertStringContainsString( '.webp', apply_filters( 'the_content', $block ) );

		// Every upload goes to the bucket: no versions made, and the job says why.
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
			$result['versions']['webp']
		);
	}

	public function test_non_http_schemes_and_missing_attachment_url_are_not_rewritten(): void {
		$this->with_versions();
		$own  = (string) wp_get_attachment_image_url( $this->id, 'large' );
		$host = (string) wp_parse_url( $own, PHP_URL_HOST );
		$path = (string) wp_parse_url( $own, PHP_URL_PATH );
		$img  = fn( string $src ): string => sprintf( '<img src="%s" alt="" class="wp-image-%d">', $src, $this->id );

		$ftp = 'ftp://' . $host . $path;
		$this->assertStringNotContainsString( $ftp . '.webp', \OpenOptimizer\Front\Delivery::content_image( $img( $ftp ), 'the_content', $this->id ) );

		// When wp_get_attachment_url() returns false, a root-level /filename.jpg must not match.
		add_filter( 'wp_get_attachment_url', '__return_false' );
		try {
			$root = '/' . wp_basename( $own );
			$this->assertStringNotContainsString( $root . '.webp', \OpenOptimizer\Front\Delivery::content_image( $img( $root ), 'the_content', $this->id ) );
		} finally {
			remove_filter( 'wp_get_attachment_url', '__return_false' );
		}

		// A filtered non-HTTP attachment URL must not poison the lookup map with an empty key.
		$ftp_filter = static fn(): string => 'ftp://' . $host . $path;
		add_filter( 'wp_get_attachment_url', $ftp_filter );
		try {
			$this->assertStringNotContainsString( '.webp', \OpenOptimizer\Front\Delivery::content_image( $img( 'ftp://other.example/file.jpg' ), 'the_content', $this->id ) );
		} finally {
			remove_filter( 'wp_get_attachment_url', $ftp_filter );
		}
	}
}
