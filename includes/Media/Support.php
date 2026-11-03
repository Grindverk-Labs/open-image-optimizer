<?php
/**
 * Which media the plugin handles.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Supported formats and the cheap server-side checks that are repeated on
 * every optimized upload: animation and the size limits.
 */
final class Support {

	public const DEFAULT_MIME_TYPES = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * MIME types the plugin optimizes.
	 *
	 * @return string[]
	 */
	public static function mime_types(): array {
		/**
		 * Filters the MIME types the plugin optimizes. Only formats the
		 * browser codecs can encode are honored.
		 *
		 * @param string[] $types MIME types.
		 */
		$types = (array) apply_filters( 'open_optimizer_supported_mime_types', self::DEFAULT_MIME_TYPES );
		return array_values( array_intersect( self::DEFAULT_MIME_TYPES, $types ) );
	}

	/**
	 * Whether a MIME type is supported.
	 *
	 * @param string $mime MIME type.
	 */
	public static function is_supported_mime( string $mime ): bool {
		return in_array( $mime, self::mime_types(), true );
	}

	/**
	 * Whether an attachment is an image in a supported format. Controls are
	 * shown only for these.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function is_supported( int $attachment_id ): bool {
		$post = get_post( $attachment_id );
		return $post instanceof \WP_Post
			&& 'attachment' === $post->post_type
			&& self::is_supported_mime( (string) $post->post_mime_type );
	}

	/**
	 * Whether a PNG (acTL before IDAT) or WebP (VP8X animation flag or ANIM
	 * chunk) file is animated.
	 *
	 * @param string $path File path.
	 * @param string $mime MIME type.
	 */
	public static function is_animated( string $path, string $mime ): bool {
		if ( 'image/png' !== $mime && 'image/webp' !== $mime ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file, header only.
		$head = (string) file_get_contents( $path, false, null, 0, 65536 );
		if ( 'image/png' === $mime ) {
			$actl = strpos( $head, 'acTL' );
			$idat = strpos( $head, 'IDAT' );
			return false !== $actl && ( false === $idat || $actl < $idat );
		}
		if ( 'VP8X' === substr( $head, 12, 4 ) && ( ord( $head[20] ?? "\0" ) & 0x02 ) ) {
			return true;
		}
		return false !== strpos( $head, 'ANIM' );
	}

	/**
	 * Checks a file against the configured byte and megapixel limits.
	 *
	 * @param int $bytes  File size.
	 * @param int $width  Width in pixels.
	 * @param int $height Height in pixels.
	 * @return string|null Skip reason, or null when within limits.
	 */
	public static function limit_reason( int $bytes, int $width, int $height ): ?string {
		$limits = Settings::get()['limits'];
		if ( $bytes > (int) $limits['max_bytes'] ) {
			return 'too-large-bytes';
		}
		if ( $width * $height > (int) $limits['max_megapixels'] * 1000000 ) {
			return 'too-many-pixels';
		}
		return null;
	}
}
