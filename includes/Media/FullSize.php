<?php
/**
 * Deleting the full-size uploads already in the library.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Queue\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * "Delete full-size uploads now" on the Settings page: for images WordPress
 * scaled, deletes the full-size upload it keeps (`original_image`), as
 * MaxSize does for new uploads, in batches by attachment ID. Each image is
 * changed under its lock; the plugin's original of that file and its records
 * go with it. Images that share their files with another attachment are left
 * alone (the other one still names the file), and so are offloaded ones and
 * files outside the uploads folder (MaxSize::deletable()).
 */
final class FullSize {

	/** Images looked at per request from the Settings page. */
	public const BATCH = 25;

	/**
	 * Images with a full-size upload on disk, and the space those take: a
	 * file several images share counts once.
	 *
	 * @return array{count: int, bytes: int}
	 */
	public static function usage(): array {
		$usage = array(
			'count' => 0,
			'bytes' => 0,
		);
		$seen  = array();
		$after = 0;
		do {
			$ids = self::ids_after( $after, 500 );
			foreach ( $ids as $id ) {
				$after = $id;
				$path  = self::full_path( $id );
				if ( null === $path ) {
					continue;
				}
				++$usage['count'];
				$key = (string) FileSet::key_for( $path );
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ]    = true;
					$usage['bytes'] += (int) filesize( $path );
				}
			}
		} while ( $ids );
		return $usage;
	}

	/**
	 * Deletes the full-size uploads of the images after `$after` (an
	 * attachment ID), looking at up to `$limit` scaled images.
	 *
	 * @param int $after Last attachment ID done, 0 to start.
	 * @param int $limit Scaled images to look at.
	 * @return array{after: int, done: bool, deleted: int, kept: int, failed: int, bytes: int}
	 *         Where to carry on, whether that was the last, and images whose
	 *         full-size upload was deleted (with the bytes freed), kept (shared,
	 *         offloaded, no scaled image, or kept by the filter) or not deleted
	 *         (the file couldn't be removed, or the image is busy).
	 */
	public static function batch( int $after, int $limit = self::BATCH ): array {
		$out = array(
			'after'   => $after,
			'done'    => false,
			'deleted' => 0,
			'kept'    => 0,
			'failed'  => 0,
			'bytes'   => 0,
		);
		$ids = self::ids_after( $after, $limit );
		if ( ! $ids ) {
			// The last request after a full batch: nothing left, so no scan.
			$out['done'] = true;
			return $out;
		}
		// One scan of the shared files for the batch, not a lookup per image.
		SharedFiles::batch(
			static function () use ( $ids, &$out ): void {
				foreach ( $ids as $id ) {
					$out['after'] = $id;
					$path         = self::full_path( $id );
					if ( null === $path ) {
						continue;
					}
					$bytes  = (int) filesize( $path );
					$result = Lock::with( $id, static fn(): string => self::delete( $id ) );
					if ( 'deleted' === $result ) {
						++$out['deleted'];
						$out['bytes'] += $bytes;
					} elseif ( 'kept' === $result ) {
						++$out['kept'];
					} else {
						++$out['failed'];
					}
				}
			}
		);
		$out['done'] = count( $ids ) < $limit;
		return $out;
	}

	/**
	 * Deletes one image's full-size upload; runs under its lock. The
	 * metadata is saved first: if that fails, the file and the plugin's
	 * original of it stay, and if the file then can't be deleted, the
	 * metadata is put back.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string deleted, kept or failed.
	 */
	private static function delete( int $attachment_id ): string {
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $meta ) || null === self::full_path( $attachment_id ) ) {
			return 'kept';
		}
		$full = MaxSize::deletable( $attachment_id, $meta );
		if ( null === $full ) {
			return 'kept';
		}
		$without = $meta;
		unset( $without['original_image'] );
		if ( ! RescaleGuard::during( static fn() => wp_update_attachment_metadata( $attachment_id, $without ) ) ) {
			return 'failed';
		}
		if ( ! MaxSize::delete_file( $full ) ) {
			RescaleGuard::during( static fn() => wp_update_attachment_metadata( $attachment_id, $meta ) );
			return 'failed';
		}
		OriginalStore::forget_file( $attachment_id, (string) FileSet::key_for( $full ) );
		return 'deleted';
	}

	/**
	 * The image's full-size upload, when WordPress keeps one and it is on disk.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function full_path( int $attachment_id ): ?string {
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $meta ) || empty( $meta['original_image'] ) ) {
			return null;
		}
		$scaled = (string) get_attached_file( $attachment_id );
		$path   = dirname( $scaled ) . '/' . wp_basename( (string) $meta['original_image'] );
		if ( '' === $scaled || $path === $scaled || ! is_file( $path ) ) {
			return null;
		}
		// Only files in the uploads folder: a filtered attached file may point elsewhere.
		return null !== FileSet::key_for( $scaled ) && null !== FileSet::key_for( $path ) ? $path : null;
	}

	/**
	 * Attachments whose metadata names a full-size upload, after an ID, in ID
	 * order, with their meta cached.
	 *
	 * @param int $after Attachment ID.
	 * @param int $limit How many.
	 * @return int[]
	 */
	private static function ids_after( int $after, int $limit ): array {
		global $wpdb;
		$ids = array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Admin action, batched by ID.
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND meta_value LIKE %s AND post_id > %d ORDER BY post_id LIMIT %d",
					'%' . $wpdb->esc_like( 's:14:"original_image"' ) . '%',
					$after,
					$limit
				)
			)
		);
		update_meta_cache( 'post', $ids );
		return $ids;
	}
}
