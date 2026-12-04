<?php
/**
 * Sending browsers the copies in other formats.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Front;

use OpenOptimizer\Media\Copies;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\Offload;
use OpenOptimizer\Media\State;
use OpenOptimizer\Settings\Settings;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites the `<img>` tags of attachments whose files have WebP copies:
 * content images (`wp_content_img_tag`, images with a `wp-image-{id}`
 * class) and images WordPress builds (`wp_get_attachment_image`: featured
 * images, galleries, the site logo).
 *
 * - Picture (default): the `<img>` is wrapped, unchanged but for a marker,
 *   in `<picture style="display: contents">` with one WebP `<source>` whose
 *   `srcset` maps each of the image's URLs to its copy, leaving out URLs
 *   without one. The `<img>` still does the layout and is the fallback.
 * - Swap: `src` and each `srcset` URL that has a copy point to the copy.
 *
 * Only recorded copies that exist on disk are used. Nothing is rewritten in
 * the admin, feeds, REST responses or embeds, for offloaded attachments, for
 * an `<img>` already inside a `<picture>`, or while copies are off or
 * Modern Image Formats is active.
 */
final class Delivery {

	/** Marks an `<img>` this class wrapped, so a later pass leaves it alone. */
	public const MARKER = 'data-open-optimizer-picture';

	/** Content filters that run `wp_filter_content_tags()` at priority 12. */
	private const CONTENT_FILTERS = array( 'the_content', 'the_excerpt', 'widget_text_content', 'widget_block_content' );

	/**
	 * `src` values of the images inside a `<picture>` in the content
	 * filtered so far in this request, read just before WordPress filters
	 * its image tags. Kept for the whole request: a block theme's template
	 * pass sees that content again, after any later content filter.
	 *
	 * @var array<string, true>
	 */
	private static array $in_picture = array();

	/**
	 * Hooks the image filters.
	 */
	public static function register(): void {
		add_filter( 'wp_content_img_tag', array( self::class, 'content_image' ), 10, 3 );
		add_filter( 'wp_get_attachment_image', array( self::class, 'attachment_image' ), 10, 2 );
		foreach ( self::CONTENT_FILTERS as $filter ) {
			add_filter( $filter, array( self::class, 'note_pictures' ), 11 );
		}
	}

	/**
	 * Notes the images already inside a `<picture>` in content (another
	 * plugin's, or written by hand), before WordPress filters its image tags.
	 *
	 * @param mixed $content Content.
	 * @return mixed
	 */
	public static function note_pictures( $content ) {
		if ( ! is_string( $content ) || false === stripos( $content, '<picture' ) || ! self::active() ) {
			return $content;
		}
		if ( preg_match_all( '#<picture\b.*?</picture>#is', $content, $pictures ) ) {
			foreach ( $pictures[0] as $picture ) {
				$tags = new WP_HTML_Tag_Processor( $picture );
				while ( $tags->next_tag( array( 'tag_name' => 'img' ) ) ) {
					$src = $tags->get_attribute( 'src' );
					if ( is_string( $src ) ) {
						self::$in_picture[ $src ] = true;
					}
				}
			}
		}
		return $content;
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
	 * Whether copies are sent at all in this request.
	 */
	private static function active(): bool {
		// Before the main query exists, is_feed() and is_embed() can't answer.
		if ( ! isset( $GLOBALS['wp_query'] ) || is_admin() || is_feed() || is_embed() || wp_is_serving_rest_request() ) {
			return false;
		}
		return in_array( 'webp', Copies::enabled(), true );
	}

	/**
	 * Rewrites one `<img>` tag, if it gets copies.
	 *
	 * @param string $html          The `<img>` tag.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $context       Where it is.
	 */
	private static function rewrite( string $html, int $attachment_id, string $context ): string {
		if ( ! self::active() || Offload::offloads( $attachment_id ) ) {
			return $html;
		}
		$img = new WP_HTML_Tag_Processor( $html );
		if ( ! $img->next_tag( array( 'tag_name' => 'img' ) ) || null !== $img->get_attribute( self::MARKER ) ) {
			return $html;
		}
		$src = $img->get_attribute( 'src' );
		if ( ! is_string( $src ) || '' === $src ) {
			return $html;
		}
		// A tag WordPress just built can't be inside content's <picture>.
		if ( 'wp_get_attachment_image' !== $context && isset( self::$in_picture[ $src ] ) ) {
			return $html;
		}
		$copies = self::copies( $attachment_id );
		if ( ! $copies ) {
			return $html;
		}

		/**
		 * Filters whether an image is sent with its WebP versions.
		 *
		 * @param bool   $deliver       Whether to rewrite the image.
		 * @param int    $attachment_id Attachment ID.
		 * @param string $html          The `<img>` tag.
		 * @param string $context       Where it is: the_content, wp_get_attachment_image, template, …
		 */
		if ( ! apply_filters( 'open_optimizer_deliver_versions', true, $attachment_id, $html, $context ) ) {
			return $html;
		}

		$srcset = $img->get_attribute( 'srcset' );
		$srcset = is_string( $srcset ) && '' !== trim( $srcset ) ? $srcset : null;
		if ( 'swap' === Settings::get()['delivery'] ) {
			return self::swap( $img, $src, $srcset, $copies );
		}
		return self::picture( $img, $src, $srcset, $copies, $attachment_id );
	}

	/**
	 * Wraps the `<img>` in a `<picture>` with a WebP source.
	 *
	 * @param WP_HTML_Tag_Processor                               $img           Processor at the `<img>`.
	 * @param string                                              $src           Its src.
	 * @param string|null                                         $srcset        Its srcset.
	 * @param array{keys: array<string, string>, hosts: string[]} $copies See copies().
	 * @param int                                                 $attachment_id Attachment ID.
	 */
	private static function picture( WP_HTML_Tag_Processor $img, string $src, ?string $srcset, array $copies, int $attachment_id ): string {
		// The source offers every width the <img> does: a browser that takes
		// it never falls back to the <img>'s srcset. A file without a copy
		// keeps its own URL; browsers decode an image by its content.
		$candidates = array();
		$copied     = false;
		foreach ( null === $srcset ? array( $src ) : self::split_srcset( $srcset ) as $candidate ) {
			$parts        = preg_split( '/\s+/', $candidate, 2 );
			$copy         = self::copy_url( (string) $parts[0], $copies );
			$copied       = $copied || null !== $copy;
			$candidates[] = trim( ( $copy ?? (string) $parts[0] ) . ' ' . ( $parts[1] ?? '' ) );
		}
		if ( ! $copied ) {
			return $img->get_updated_html();
		}
		$sizes  = $img->get_attribute( 'sizes' );
		$source = sprintf(
			'<source type="image/webp" srcset="%s"%s>',
			esc_attr( implode( ', ', $candidates ) ),
			null !== $srcset && is_string( $sizes ) ? sprintf( ' sizes="%s"', esc_attr( $sizes ) ) : ''
		);
		$img->set_attribute( self::MARKER, true );
		return sprintf(
			'<picture class="%s" style="display: contents;">%s%s</picture>',
			esc_attr( 'open-optimizer-picture open-optimizer-picture-' . $attachment_id ),
			$source,
			$img->get_updated_html()
		);
	}

	/**
	 * Points `src` and each `srcset` URL that has a copy to the copy.
	 *
	 * @param WP_HTML_Tag_Processor                               $img    Processor at the `<img>`.
	 * @param string                                              $src    Its src.
	 * @param string|null                                         $srcset Its srcset.
	 * @param array{keys: array<string, string>, hosts: string[]} $copies See copies().
	 */
	private static function swap( WP_HTML_Tag_Processor $img, string $src, ?string $srcset, array $copies ): string {
		$copy = self::copy_url( $src, $copies );
		if ( null !== $copy ) {
			$img->set_attribute( 'src', $copy );
		}
		if ( null !== $srcset ) {
			$candidates = array();
			foreach ( self::split_srcset( $srcset ) as $candidate ) {
				$parts        = preg_split( '/\s+/', $candidate, 2 );
				$url          = self::copy_url( (string) $parts[0], $copies ) ?? (string) $parts[0];
				$candidates[] = trim( $url . ' ' . ( $parts[1] ?? '' ) );
			}
			$img->set_attribute( 'srcset', implode( ', ', $candidates ) );
		}
		return $img->get_updated_html();
	}

	/**
	 * The candidates of a srcset ("url 300w"). WordPress's URLs have no
	 * commas; a URL that does is left out rather than split wrongly.
	 *
	 * @param string $srcset Srcset.
	 * @return string[]
	 */
	private static function split_srcset( string $srcset ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $srcset ) ) ) );
	}

	/**
	 * The URL of a file's copy, from the file's URL, or null when the file
	 * has none or the URL isn't the attachment's own: posts can name another
	 * site (after a move) or another file of the same name, where there is
	 * no copy. Browsers don't fall back from a missing one.
	 *
	 * @param string                                              $url    File URL.
	 * @param array{keys: array<string, string>, hosts: string[]} $copies See copies().
	 */
	private static function copy_url( string $url, array $copies ): ?string {
		$cut   = strcspn( $url, '?#' );
		$path  = substr( $url, 0, $cut );
		$parts = wp_parse_url( $path );
		if ( ! is_array( $parts ) ) {
			return null;
		}
		$file = rawurldecode( $parts['path'] ?? '' );
		$key  = $copies['keys'][ wp_basename( $file ) ] ?? null;
		if ( null === $key || ! str_ends_with( $file, '/' . $key ) ) {
			return null;
		}
		if ( isset( $parts['host'] ) && ! in_array( self::host( $path ), $copies['hosts'], true ) ) {
			return null;
		}
		return $path . '.webp' . substr( $url, $cut );
	}

	/**
	 * The host of a URL, with its port and without "www.", or ''.
	 *
	 * @param string $url URL.
	 */
	private static function host( string $url ): string {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) ? strtolower( $parts['host'] ?? '' ) : '';
		return (string) preg_replace( '/^www\./', '', $host ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/**
	 * An attachment's files that have a WebP copy on disk, and the hosts
	 * they are served from: the uploads folder's, and the attachment URL's,
	 * which CDN plugins filter.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{keys: array<string, string>, hosts: string[]}|null File name => file key, and hosts; null without copies.
	 */
	private static function copies( int $attachment_id ): ?array {
		$keys = array();
		foreach ( State::get( $attachment_id )['copies'] as $key => $formats ) {
			$path = FileSet::path_for( (string) $key );
			if ( null !== $path && isset( $formats['webp'] ) && is_file( Copies::path( $path, 'webp' ) ) ) {
				$keys[ wp_basename( (string) $key ) ] = (string) $key;
			}
		}
		return $keys ? array(
			'keys'  => $keys,
			'hosts' => array(
				self::host( wp_get_upload_dir()['baseurl'] ),
				self::host( (string) wp_get_attachment_url( $attachment_id ) ),
			),
		) : null;
	}
}
