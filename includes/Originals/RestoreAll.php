<?php
/**
 * Putting every image's originals back.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Originals;

use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * Restores the images that are still optimized and have originals, in
 * batches by attachment ID: from the Settings page ("Put the original images
 * back now") and when the plugin is deleted with that choice. Each image is
 * restored as from its media panel, under its lock, so only files the plugin
 * wrote are overwritten and the originals are kept.
 */
final class RestoreAll {

	/** Images restored per request from the Settings page. */
	public const BATCH = 25;

	/**
	 * How many images are still optimized and have originals.
	 */
	public static function remaining(): int {
		$count = 0;
		$after = 0;
		do {
			$ids = self::ids_after( $after, 500 );
			foreach ( $ids as $id ) {
				$count += self::restorable( $id ) ? 1 : 0;
				$after  = $id;
			}
		} while ( $ids );
		return $count;
	}

	/**
	 * Restores the images after `$after` (an attachment ID), up to `$limit`
	 * of those with attachment originals.
	 *
	 * @param int $after Last attachment ID done, 0 to start.
	 * @param int $limit Attachments with originals to look at.
	 * @return array{after: int, done: bool, restored: int, unchanged: int, failed: int}
	 *         Where to carry on, whether that was the last, and images:
	 *         restored, left as they were (every file changed since it was
	 *         optimized), and with a file that couldn't be written.
	 */
	public static function batch( int $after, int $limit = self::BATCH ): array {
		$out = array(
			'after'     => $after,
			'done'      => false,
			'restored'  => 0,
			'unchanged' => 0,
			'failed'    => 0,
		);
		$ids = self::ids_after( $after, $limit );
		foreach ( $ids as $id ) {
			$out['after'] = $id;
			if ( ! self::restorable( $id ) ) {
				continue;
			}
			$result = Lock::with(
				$id,
				static function () use ( $id ): array {
					OriginalStore::reconcile( $id );
					return OriginalStore::restore( $id );
				}
			);
			if ( is_wp_error( $result ) || $result['failed'] ) {
				++$out['failed'];
			} elseif ( $result['restored'] ) {
				++$out['restored'];
			} else {
				++$out['unchanged'];
			}
		}
		$out['done'] = count( $ids ) < $limit;
		return $out;
	}

	/**
	 * Restores every image.
	 *
	 * @return array{restored: int, unchanged: int, failed: int} Images.
	 */
	public static function all(): array {
		$totals = array(
			'restored'  => 0,
			'unchanged' => 0,
			'failed'    => 0,
		);
		$after  = 0;
		do {
			$batch = self::batch( $after, 100 );
			foreach ( $totals as $name => $count ) {
				$totals[ $name ] = $count + $batch[ $name ];
			}
			$after = $batch['after'];
		} while ( ! $batch['done'] );
		return $totals;
	}

	/**
	 * Whether an image has a file that is recorded as optimized and has its
	 * original.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function restorable( int $attachment_id ): bool {
		return (bool) array_intersect_key( State::get( $attachment_id )['files'], State::originals( $attachment_id ) );
	}

	/**
	 * Attachments with originals after an ID, in ID order, with their meta
	 * cached.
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
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id LIMIT %d",
					State::ORIGINALS_META,
					$after,
					$limit
				)
			)
		);
		update_meta_cache( 'post', $ids );
		return $ids;
	}
}
