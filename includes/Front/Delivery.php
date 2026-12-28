<?php
/**
 * Sending browsers the versions in other formats.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Front;

use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * Points the `<img>` tags of attachments whose files have WebP versions to the
 * versions, in `src` and `srcset`: content images (`wp_content_img_tag`, images
 * with a `wp-image-{id}` class) and images WordPress builds
 * (`wp_get_attachment_image`: featured images, galleries, the site logo).
 * Integrations pass on the tags other plugins build themselves.
 *
 * The page keeps its elements, so themes and scripts find what they expect.
 * A script loads the file itself where its version fails (FALLBACK).
 *
 * Only recorded versions that exist on disk, of files that weren't replaced
 * since, are used. Nothing is rewritten in the admin, feeds, REST responses,
 * embeds or emails, for offloaded attachments, or while versions are off or
 * another plugin makes them.
 */
final class Delivery {

	/**
	 * Loads the JPEG or PNG file when its WebP version fails: in a browser
	 * without WebP, or when the version was deleted and a cached page still
	 * names it. Plain old JavaScript, for the browsers it is for. Errors don't
	 * bubble, hence the capturing listener.
	 */
	private const FALLBACK = '
document.addEventListener( "error", function ( event ) {
	var img = event.target;
	function restore( name ) {
		var value = img.getAttribute( name ),
			file = value && value.replace( /(\.(?:jpe?g|jpe|png))\.webp(?=[\s,?#]|$)/gi, "$1" );
		if ( file !== value ) {
			img.setAttribute( name, file );
		}
	}
	if ( img.nodeName === "IMG" ) {
		restore( "srcset" );
		restore( "src" );
	}
}, true );
';

	/**
	 * Hooks the image filters.
	 */
	public static function register(): void {
		add_action( 'wp_head', array( self::class, 'print_fallback' ), 1 );
		add_filter( 'wp_content_img_tag', array( self::class, 'content_image' ), 10, 3 );
		add_filter( 'wp_get_attachment_image', array( self::class, 'attachment_image' ), 10, 2 );
	}

	/**
	 * Prints the fallback script, before any image on the page.
	 */
	public static function print_fallback(): void {
		if ( self::active() ) {
			wp_print_inline_script_tag( self::FALLBACK, array( 'id' => 'open-optimizer-webp-fallback' ) );
		}
	}

	/**
	 * Filters an image in content (`wp_content_img_tag`).
	 *
	 * @param mixed $html          The `<img>` tag.
	 * @param mixed $context       Where it is, e.g. the_content.
	 * @param mixed $attachment_id Attachment ID, 0 when unknown.
	 * @return mixed
	 */
	public static function content_image( $html, $context, $attachment_id ) {
		if ( ! is_string( $html ) || ! $attachment_id ) {
			return $html;
		}
		return self::rewrite( $html, (int) $attachment_id, is_string( $context ) ? $context : '' );
	}

	/**
	 * Filters an image WordPress built (`wp_get_attachment_image`).
	 *
	 * @param mixed $html          The `<img>` tag.
	 * @param mixed $attachment_id Attachment ID.
	 * @return mixed
	 */
	public static function attachment_image( $html, $attachment_id ) {
		if ( ! is_string( $html ) || ! $attachment_id ) {
			return $html;
		}
		return self::rewrite( $html, (int) $attachment_id, 'wp_get_attachment_image' );
	}

	/**
	 * Whether versions are sent at all in this request. Public for
	 * integrations with plugins that save HTML for other requests.
	 */
	public static function active(): bool {
		// Before the main query exists, is_feed() and is_embed() can't answer.
		if ( ! isset( $GLOBALS['wp_query'] ) || is_admin() || is_feed() || is_embed() || wp_is_serving_rest_request() ) {
			return false;
		}
		// Newsletters are built in cron, and an email can't load the JPEG or
		// PNG instead. Others are left out by filter (Integrations\WooCommerce).
		if ( wp_doing_cron() ) {
			return false;
		}
		return in_array( 'webp', Versions::enabled(), true );
	}

	/**
	 * Points one `<img>` tag to its versions, if it gets any: the first in the
	 * HTML. Public for integrations with plugins that build their own tags.
	 *
	 * @param string $html          The `<img>` tag, or HTML around it.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $context       Where it is.
	 * @param string $lazy_prefix   Prefix of the attributes where a lazy loader keeps the src and srcset
	 *                              for later, e.g. `data-` for `data-src` and `data-srcset`.
	 */
	public static function rewrite( string $html, int $attachment_id, string $context, string $lazy_prefix = '' ): string {
		if ( ! self::active() || null !== Versions::skip_reason( $attachment_id ) ) {
			return $html;
		}
		$img = new WP_HTML_Tag_Processor( $html );
		if ( ! $img->next_tag( array( 'tag_name' => 'img' ) ) ) {
			return $html;
		}
		$src = $img->get_attribute( 'src' );
		if ( ! is_string( $src ) || '' === $src ) {
			return $html;
		}
		$versions = self::versions( $attachment_id );
		if ( ! $versions || ! self::delivers( $attachment_id, $html, $context ) ) {
			return $html;
		}
		return self::point_to( $img, $versions, $lazy_prefix );
	}

	/**
	 * Points each `<img>` tag in the HTML to the versions of the attachment it
	 * shows, for integrations with plugins that build several at once. A tag
	 * may have its URL only in a lazy loader's attribute.
	 *
	 * @param string $html           HTML with the `<img>` tags.
	 * @param int[]  $attachment_ids The attachments shown in it, in any order.
	 * @param string $context        Where it is.
	 * @param string $lazy_prefix    As for rewrite().
	 */
	public static function rewrite_all( string $html, array $attachment_ids, string $context, string $lazy_prefix = '' ): string {
		if ( ! self::active() ) {
			return $html;
		}
		$versions = array();
		foreach ( $attachment_ids as $attachment_id ) {
			$versions[ $attachment_id ] ??= null === Versions::skip_reason( $attachment_id ) ? self::versions( $attachment_id ) : array();
		}
		$versions = array_filter( $versions );
		if ( ! $versions ) {
			return $html;
		}
		// Tags are found as in wp_filter_content_tags().
		return preg_replace_callback(
			'/<img\s[^>]+>/i',
			static function ( array $found ) use ( $versions, $context, $lazy_prefix ): string {
				foreach ( $versions as $attachment_id => $addresses ) {
					$img = new WP_HTML_Tag_Processor( $found[0] );
					$tag = $img->next_tag() ? self::point_to( $img, $addresses, $lazy_prefix ) : $found[0];
					if ( $tag !== $found[0] ) {
						return self::delivers( $attachment_id, $found[0], $context ) ? $tag : $found[0];
					}
				}
				return $found[0];
			},
			$html
		) ?? $html;
	}

	/**
	 * Whether a site lets an image be sent with its versions.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $html          The `<img>` tag, or HTML around it.
	 * @param string $context       Where it is.
	 */
	private static function delivers( int $attachment_id, string $html, string $context ): bool {
		/**
		 * Filters whether an image is sent with its WebP versions.
		 *
		 * @param bool   $deliver       Whether to rewrite the image.
		 * @param int    $attachment_id Attachment ID.
		 * @param string $html          The `<img>` tag.
		 * @param string $context       Where it is: the_content, wp_get_attachment_image, template, …
		 */
		return (bool) apply_filters( 'open_optimizer_deliver_versions', true, $attachment_id, $html, $context );
	}

	/**
	 * The HTML with the tag pointed to the versions.
	 *
	 * @param WP_HTML_Tag_Processor $img         At the tag.
	 * @param array<string, true>   $versions    Addresses with a version (see versions()).
	 * @param string                $lazy_prefix As for rewrite().
	 */
	private static function point_to( WP_HTML_Tag_Processor $img, array $versions, string $lazy_prefix ): string {
		self::rewrite_attributes( $img, '', $versions );
		if ( '' !== $lazy_prefix ) {
			self::rewrite_attributes( $img, $lazy_prefix, $versions );
		}
		return $img->get_updated_html();
	}

	/**
	 * Points a tag's src and srcset, or the attributes a lazy loader keeps
	 * them in, to the versions.
	 *
	 * @param WP_HTML_Tag_Processor $img      At the tag.
	 * @param string                $prefix   Prefix of the attribute names, or ''.
	 * @param array<string, true>   $versions Addresses with a version (see versions()).
	 */
	private static function rewrite_attributes( WP_HTML_Tag_Processor $img, string $prefix, array $versions ): void {
		$src     = $img->get_attribute( $prefix . 'src' );
		$version = is_string( $src ) ? self::version_url( $src, $versions ) : null;
		if ( null !== $version ) {
			$img->set_attribute( $prefix . 'src', $version );
		}
		$srcset = $img->get_attribute( $prefix . 'srcset' );
		// A lazy loader's placeholder may be a data URI, which isn't a list to take apart.
		if ( is_string( $srcset ) && '' !== trim( $srcset ) && ! str_starts_with( ltrim( $srcset ), 'data:' ) ) {
			$candidates = array();
			$changed    = false;
			foreach ( self::split_srcset( $srcset ) as list( $url, $descriptor ) ) {
				$version      = self::version_url( $url, $versions );
				$changed      = $changed || null !== $version;
				$candidates[] = trim( ( $version ?? $url ) . ' ' . $descriptor );
			}
			if ( $changed ) {
				$img->set_attribute( $prefix . 'srcset', implode( ', ', $candidates ) );
			}
		}
	}

	/**
	 * The URLs of a srcset and their descriptors ("300w", "2x" or none), read
	 * as browsers do: a URL ends at a space, so it may have commas inside
	 * (image CDNs put their options there).
	 *
	 * @param string $srcset Srcset.
	 * @return array<int, array{0: string, 1: string}> URL and descriptor.
	 */
	private static function split_srcset( string $srcset ): array {
		preg_match_all( '/([^\s,](?:\S*[^\s,])?)(?:,|\s+([^,]*))?/', $srcset, $matches, PREG_SET_ORDER );
		return array_map( static fn( array $m ): array => array( $m[1], trim( $m[2] ?? '' ) ), $matches );
	}

	/**
	 * The URL of a file's version, from the file's URL, or null when the file
	 * has none or the URL isn't the attachment's own: posts can name another
	 * site (after a move) or another file of the same name, where there is
	 * no version. Browsers don't fall back from a missing one.
	 *
	 * @param string              $url    File URL.
	 * @param array<string, true> $versions Addresses with a version (see versions()).
	 */
	private static function version_url( string $url, array $versions ): ?string {
		$cut     = strcspn( $url, '?#' );
		$address = self::address( substr( $url, 0, $cut ) );
		if ( '' === $address ) {
			return null;
		}
		return isset( $versions[ $address ] ) ? substr( $url, 0, $cut ) . '.webp' . substr( $url, $cut ) : null;
	}

	/**
	 * A URL without its scheme and "www.", decoded, to compare URLs written
	 * in different ways. One without a host is the site's own.
	 *
	 * @param string $url URL without query or fragment.
	 */
	private static function address( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		if ( isset( $parts['scheme'] ) && ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return '';
		}
		if ( ! isset( $parts['host'] ) ) {
			$parts = array_intersect_key( (array) wp_parse_url( wp_get_upload_dir()['baseurl'] ), array_flip( array( 'host', 'port' ) ) ) + $parts;
		}
		$host = (string) preg_replace( '/^www\./', '', strtolower( $parts['host'] ?? '' ) );
		return $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . rawurldecode( $parts['path'] ?? '' );
	}

	/**
	 * The addresses of an attachment's files that have a WebP version to send:
	 * in the uploads folder, and beside the attachment's URL, which CDN
	 * plugins filter.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, true>
	 */
	private static function versions( int $attachment_id ): array {
		$addresses      = array();
		$uploads        = wp_get_upload_dir()['baseurl'];
		$attachment_url = (string) wp_get_attachment_url( $attachment_id );
		$folder         = '' === $attachment_url ? '' : dirname( (string) preg_replace( '/[?#].*/', '', $attachment_url ) );
		foreach ( State::get( $attachment_id )['versions'] as $key => $formats ) {
			$path = FileSet::path_for( (string) $key );
			if ( null !== $path && isset( $formats['webp'] ) && Versions::is_current( $formats['webp'], $path, 'webp' ) ) {
				$upload_addr = self::address( $uploads . '/' . $key );
				if ( '' !== $upload_addr ) {
					$addresses[ $upload_addr ] = true;
				}
				if ( '' !== $folder ) {
					$folder_addr = self::address( $folder . '/' . wp_basename( $key ) );
					if ( '' !== $folder_addr ) {
						$addresses[ $folder_addr ] = true;
					}
				}
			}
		}
		return $addresses;
	}
}
