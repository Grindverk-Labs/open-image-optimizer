<?php
/**
 * Which media the plugin handles.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Supported formats and the cheap server-side checks that are repeated on
 * every optimized upload: animation and the size limits.
 */
final class Support {

	public const DEFAULT_MIME_TYPES = array( 'image/jpeg', 'image/png', 'image/webp' );

	/** Maximum container chunks walked when probing for animation. */
	private const MAX_CHUNKS = 10000;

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
	 * shown only for these. An attachment made from one of the original
	 * copies (an uploads scanner imported it) isn't: optimizing it would
	 * replace the copy.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function is_supported( int $attachment_id ): bool {
		$post = get_post( $attachment_id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || ! self::is_supported_mime( (string) $post->post_mime_type ) ) {
			return false;
		}
		$file = get_attached_file( $attachment_id, true );
		return ! $file || ! OriginalStore::contains( $file );
	}

	/**
	 * Whether a PNG (acTL chunk before IDAT) or WebP (VP8X animation flag,
	 * or an ANIM or ANMF chunk) file is animated. Walks the chunk headers,
	 * so text inside metadata or pixel data never matches.
	 *
	 * @param string $path File path.
	 * @param string $mime MIME type.
	 */
	public static function is_animated( string $path, string $mime ): bool {
		if ( 'image/png' !== $mime && 'image/webp' !== $mime ) {
			return false;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Seeking through chunk headers of a local file.
		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}
		try {
			return 'image/png' === $mime ? self::png_is_animated( $handle ) : self::webp_is_animated( $handle );
		} finally {
			fclose( $handle );
		}
		// phpcs:enable
	}

	/**
	 * PNG: chunks are length (4, big-endian), type (4), data, CRC (4).
	 *
	 * @param resource $handle File handle.
	 */
	private static function png_is_animated( $handle ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- See is_animated().
		if ( "\x89PNG\r\n\x1a\n" !== fread( $handle, 8 ) ) {
			return false;
		}
		for ( $i = 0; $i < self::MAX_CHUNKS; $i++ ) {
			$header = fread( $handle, 8 );
			if ( false === $header || 8 !== strlen( $header ) ) {
				return false;
			}
			$type = substr( $header, 4, 4 );
			if ( 'acTL' === $type ) {
				return true;
			}
			if ( 'IDAT' === $type || 'IEND' === $type ) {
				return false;
			}
			$length = unpack( 'N', $header )[1];
			if ( $length < 0 || 0 !== fseek( $handle, $length + 4, SEEK_CUR ) ) {
				return false;
			}
		}
		return false;
		// phpcs:enable
	}

	/**
	 * WebP: a RIFF container of chunks: FourCC (4), size (4, little-endian),
	 * data padded to an even length.
	 *
	 * @param resource $handle File handle.
	 */
	private static function webp_is_animated( $handle ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- See is_animated().
		$riff = fread( $handle, 12 );
		if ( false === $riff || 12 !== strlen( $riff ) || 'RIFF' !== substr( $riff, 0, 4 ) || 'WEBP' !== substr( $riff, 8, 4 ) ) {
			return false;
		}
		for ( $i = 0; $i < self::MAX_CHUNKS; $i++ ) {
			$header = fread( $handle, 8 );
			if ( false === $header || 8 !== strlen( $header ) ) {
				return false;
			}
			$type = substr( $header, 0, 4 );
			if ( 'ANIM' === $type || 'ANMF' === $type ) {
				return true;
			}
			$size = unpack( 'V', substr( $header, 4, 4 ) )[1];
			if ( $size < 0 ) {
				return false;
			}
			$skip = $size + ( $size & 1 );
			if ( 'VP8X' === $type ) {
				$flags = (string) fread( $handle, 1 );
				if ( '' !== $flags && ( ord( $flags ) & 0x02 ) ) {
					return true;
				}
				--$skip;
			}
			if ( 0 !== fseek( $handle, $skip, SEEK_CUR ) ) {
				return false;
			}
		}
		return false;
		// phpcs:enable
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
