<?php
/**
 * Putting every image's originals back.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Originals;

use OpenOptimizer\Media\FilePolicy;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Queue\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * Restores the images that are still optimized and have originals, in
 * batches by attachment ID: from the Tools page ("Put the original images
 * back now") and when the plugin is deleted with that choice. Each image is
 * restored as from its media panel, under its lock, so only files the plugin
 * wrote are overwritten and the originals are kept.
 */
final class RestoreAll {

	/** Images restored per request from the Tools page. */
	public const BATCH = 25;

	/**
	 * Option set while a restore from the Tools page is under way: it takes
	 * many requests, and originals deleted between them couldn't be put back.
	 * It holds the Unix time it runs out, for a restore that is abandoned. Not
	 * a transient: an object cache can drop one at any moment.
	 */
	public const RUNNING = 'open_optimizer_restoring';

	/** How long a batch holds the originals for the next one, in seconds. */
	public const HOLD = 2 * MINUTE_IN_SECONDS;

	/**
	 * Marks a restore as under way, until release() or for `$seconds`. Also
	 * keeps new jobs out while a site is deleted (JobService::stop_all()).
	 *
	 * @param int $seconds How long it lasts when nothing releases it.
	 */
	public static function hold( int $seconds = self::HOLD ): void {
		update_option( self::RUNNING, time() + $seconds, false );
	}

	/**
	 * Ends the hold.
	 */
	public static function release(): void {
		delete_option( self::RUNNING );
	}

	/**
	 * Whether a restore is under way. Read from the database: get_option()
	 * would repeat what this request saw earlier, and miss a restore another
	 * request started since (FilePolicy::with_restore_gate()).
	 */
	public static function running(): bool {
		global $wpdb;
		$until = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::RUNNING ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Must not come from a cache.
		return (int) $until > time();
	}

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
	 * @param int  $after      Last attachment ID done, 0 to start.
	 * @param int  $limit      Attachments with originals to look at.
	 * @param bool $check_busy Whether to fail attachments with an active job row.
	 *                         False during uninstall, when the plugin is
	 *                         deactivated and no runner can execute queued jobs.
	 * @return array{after: int, done: bool, restored: int, partly: int, unchanged: int, failed: int, failed_ids: int[], problems?: array<string, string>}
	 *         Where to carry on, whether that was the last, and images:
	 *         restored, restored in part (other files changed since they
	 *         were optimized), left as they were (every file changed), and
	 *         with a file that couldn't be written (or the image is busy or
	 *         its lock is held elsewhere), with their IDs. Images in part, left or failed are
	 *         still counted by remaining().
	 */
	public static function batch( int $after, int $limit = self::BATCH, bool $check_busy = true ): array {
		$out = array(
			'after'      => $after,
			'done'       => false,
			'restored'   => 0,
			'partly'     => 0,
			'unchanged'  => 0,
			'failed'     => 0,
			'failed_ids' => array(),
		);
		$ids = self::ids_after( $after, $limit );
		foreach ( $ids as $id ) {
			$out['after'] = $id;
			if ( ! self::restorable( $id ) ) {
				continue;
			}
			$result = Lock::with(
				$id,
				static function () use ( $id, $check_busy ) {
					if ( $check_busy ) {
						$busy = FilePolicy::restore_error( $id );
						if ( $busy ) {
							return $busy;
						}
					}
					$files = Reconciler::files_for_restore( $id );
					return is_wp_error( $files ) ? $files : OriginalStore::restore( $id, $files );
				}
			);
			if ( ! is_wp_error( $result ) && ! empty( $result['problems'] ) ) {
				$out['problems'] = ( $out['problems'] ?? array() ) + $result['problems'];
			}
			if ( is_wp_error( $result ) || $result['failed'] ) {
				++$out['failed'];
				$out['failed_ids'][] = $id;
			} elseif ( $result['restored'] && $result['skipped'] ) {
				++$out['partly'];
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
	 * @return array{restored: int, partly: int, unchanged: int, failed: int, failed_ids: int[]} Images, and the IDs of those that failed.
	 */
	public static function all(): array {
		$totals = array(
			'restored'   => 0,
			'partly'     => 0,
			'unchanged'  => 0,
			'failed'     => 0,
			'failed_ids' => array(),
		);
		$after  = 0;
		do {
			// Called during uninstall while deactivated: no runner can execute
			// leftover queued or paused rows in opimop_jobs, so skip the active-job check.
			$batch = self::batch( $after, 100, false );
			Versions::report_problems( $batch['problems'] ?? array() );
			$totals['failed_ids'] = array_merge( $totals['failed_ids'], $batch['failed_ids'] );
			foreach ( array( 'restored', 'partly', 'unchanged', 'failed' ) as $name ) {
				$totals[ $name ] += $batch[ $name ];
			}
			$after = $batch['after'];
		} while ( ! $batch['done'] );
		return $totals;
	}

	/**
	 * Include interrupted renames: the original and the optimization
	 * record may no longer have the same name. Reconcile under the lock.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function restorable( int $attachment_id ): bool {
		$files     = State::get( $attachment_id )['files'];
		$originals = State::originals( $attachment_id );
		if ( ! $files || ! $originals ) {
			return false;
		}
		return array_intersect_key( $files, $originals ) || array_diff_key( $files, FileSet::size_names( $attachment_id ) );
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
