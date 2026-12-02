<?php
/**
 * The largest size WordPress keeps as an upload's main image.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Queue\UploadHook;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sets WordPress's "big image" threshold from the settings (`max_size`):
 * WordPress's own (2560 pixels, or what other plugins make it), another
 * size, or no scaling. WordPress does the scaling, as it always has: uploads
 * over the threshold get a `-scaled` main image and keep the full-size upload
 * as `original_image`. JPEG and WebP from WordPress 5.3, PNG from 6.8.
 *
 * The filter works without the image, so the value WordPress 7.1 gives the
 * browser for client-side media processing (the REST index's
 * `image_size_threshold`, read with placeholder arguments) follows it too.
 *
 * With `keep_full_size` off, a new upload's full-size file is deleted once
 * its `-scaled` main image exists, and `original_image` dropped from its
 * metadata: WordPress then uses the scaled image wherever it would have read
 * the full-size one (missing sizes, regenerating, the "Original image" link).
 * Not for offloaded images, whose bucket copy would stay behind, images whose
 * files another attachment shares, or files outside the uploads folder.
 */
final class MaxSize {

	public const MIN = 1000;
	public const MAX = 10000;

	/**
	 * Hooks the threshold. Priority 10: another plugin's filter at a later
	 * priority still has the last word.
	 */
	public static function register(): void {
		add_filter( 'big_image_size_threshold', array( self::class, 'threshold' ), 10 );
		// Before UploadHook queues the image's job (1000), so the job leaves
		// the deleted file out.
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'on_metadata' ), 900, 3 );
	}

	/**
	 * Deletes a new upload's full-size file when the settings say so
	 * (wp_generate_attachment_metadata, at the end of an upload).
	 *
	 * @param mixed  $metadata      Attachment metadata.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $context       create or update.
	 * @return mixed The metadata, without `original_image` when its file was deleted.
	 */
	public static function on_metadata( $metadata, $attachment_id = 0, $context = 'create' ) {
		if ( ! is_array( $metadata ) || empty( $metadata['original_image'] ) || Settings::get()['max_size']['keep_full_size'] ) {
			return $metadata;
		}
		if ( ! UploadHook::ends_upload( (string) $context, (int) $attachment_id ) ) {
			return $metadata;
		}
		return self::drop_full_size( (int) $attachment_id, $metadata )[0];
	}

	/**
	 * Deletes an image's full-size file and drops it from the metadata, when
	 * its scaled main image is there to take its place.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $metadata      Its metadata, with `original_image`.
	 * @return array{0: array<string, mixed>, 1: string} The metadata, unchanged unless the
	 *         file was deleted, and what happened: deleted, kept (no scaled image,
	 *         offloaded, or kept by the filter) or failed (the file stays).
	 */
	public static function drop_full_size( int $attachment_id, array $metadata ): array {
		$full = self::deletable( $attachment_id, $metadata );
		if ( null === $full ) {
			return array( $metadata, 'kept' );
		}
		if ( ! self::delete_file( $full ) ) {
			return array( $metadata, 'failed' ); // Couldn't delete it: keep the record.
		}
		unset( $metadata['original_image'] );
		return array( $metadata, 'deleted' );
	}

	/**
	 * The full-size file that may be deleted, or null when the image keeps
	 * it: no scaled image to take its place, either file outside the uploads
	 * folder (a filtered attached file), offloaded, its files shared with
	 * another attachment (which still names the file), or kept by the filter.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $metadata      Its metadata, with `original_image`.
	 */
	public static function deletable( int $attachment_id, array $metadata ): ?string {
		$scaled = (string) get_attached_file( $attachment_id );
		$full   = dirname( $scaled ) . '/' . wp_basename( (string) $metadata['original_image'] );
		if ( '' === $scaled || $full === $scaled || ! is_file( $scaled ) ) {
			return null;
		}
		if ( null === FileSet::key_for( $scaled ) || null === FileSet::key_for( $full ) ) {
			return null;
		}
		if ( Offload::offloads( $attachment_id ) || SharedFiles::shared( $attachment_id ) ) {
			return null;
		}
		/**
		 * Filters whether an image keeps its full-size upload when the
		 * settings say to delete it: at the end of an upload ("Delete the
		 * full-size upload") and in the library action ("Delete full-size
		 * uploads").
		 *
		 * @param bool $keep          Keep it. Default false.
		 * @param int  $attachment_id Attachment ID.
		 */
		if ( apply_filters( 'open_optimizer_keep_full_size', false, $attachment_id ) ) {
			return null;
		}
		return $full;
	}

	/**
	 * Deletes a full-size file.
	 *
	 * @param string $full Its path.
	 * @return bool Whether it is gone.
	 */
	public static function delete_file( string $full ): bool {
		wp_delete_file( $full );
		clearstatcache( true, $full );
		return ! file_exists( $full );
	}

	/**
	 * The threshold for an upload.
	 *
	 * @param int|false $threshold Pixels, or false for no scaling.
	 * @return int|false
	 */
	public static function threshold( $threshold ) {
		$setting = Settings::get()['max_size'];
		if ( 'off' === $setting['mode'] ) {
			return false;
		}
		return 'custom' === $setting['mode'] ? (int) $setting['px'] : $threshold;
	}
}
