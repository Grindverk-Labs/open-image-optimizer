<?php
/**
 * Working with MetaSlider.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Integrations;

use OpenOptimizer\Front\Delivery;
use OpenOptimizer\Originals\StaleGuard;

defined( 'ABSPATH' ) || exit;

/**
 * MetaSlider crops slides itself, into size files it adds to the image's
 * metadata, so they are optimized with the image. Two things WordPress would
 * do are missing (checked against MetaSlider 3.116.0):
 *
 * - Cropping a slide again (another crop position) writes over the same
 *   file, without the filters that name the attachment. Its old original and
 *   record would stay, and the next optimization would stop at them.
 * - The `<img>` of a cropped slide is built by hand, without the attachment's
 *   ID, and with lazy loading on its URLs wait in `data-ms-src` and
 *   `data-ms-srcset`. No filter of WordPress reaches either.
 */
final class MetaSlider implements Integration {

	/**
	 * Hooks MetaSlider's action after writing a crop, and the filters for the
	 * HTML of an image slide, one for each of its slider libraries.
	 */
	public static function register(): void {
		add_action( 'metaslider_after_resize_image', array( self::class, 'on_cropped' ), 10, 4 );
		foreach ( array( 'flex', 'nivo', 'coin', 'responsive' ) as $library ) {
			add_filter( "metaslider_image_{$library}_slider_markup", array( self::class, 'slide' ), 10, 2 );
		}
	}

	/**
	 * Forgets the optimization of a crop MetaSlider just wrote.
	 *
	 * @param mixed $attachment_id Attachment ID.
	 * @param mixed $width         Width asked for.
	 * @param mixed $height        Height asked for.
	 * @param mixed $url           URL of the file, which is beside the attached file.
	 */
	public static function on_cropped( $attachment_id, $width = 0, $height = 0, $url = '' ): void {
		$attached = is_numeric( $attachment_id ) ? get_attached_file( (int) $attachment_id ) : false;
		$name     = is_string( $url ) ? wp_basename( (string) preg_replace( '/[?#].*/', '', $url ) ) : '';
		if ( $attached && '' !== $name ) {
			StaleGuard::on_file_written( (int) $attachment_id, dirname( $attached ) . '/' . $name );
		}
	}

	/**
	 * Points a slide's image to its WebP versions.
	 *
	 * @param mixed $html  HTML of the slide; its image comes first, before the caption.
	 * @param mixed $slide Slide details; `id` is the slide's post, or in old slideshows the attachment.
	 * @return mixed
	 */
	public static function slide( $html, $slide = array() ) {
		$id = is_array( $slide ) && is_numeric( $slide['id'] ?? null ) ? (int) $slide['id'] : 0;
		if ( ! is_string( $html ) || ! $id ) {
			return $html;
		}
		$attachment_id = 'attachment' === get_post_type( $id ) ? $id : (int) get_post_thumbnail_id( $id );
		return $attachment_id ? Delivery::rewrite( $html, $attachment_id, 'metaslider', 'data-ms-' ) : $html;
	}
}
