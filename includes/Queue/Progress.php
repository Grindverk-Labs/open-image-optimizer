<?php
/**
 * Progress of a user's queue, in images.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Queue;

use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Capabilities;
use OpenOptimizer\Log\LogRepository;

defined( 'ABSPATH' ) || exit;

/**
 * How far the work of a user's runner has got, for the admin bar widget and
 * the Media pages.
 *
 * Every upload is its own job, so "7 of 20 images" needs a batch, and none
 * is stored: it is the claimable jobs outside bulk runs, plus the finished
 * and paused ones that ended no more than GAP before the earliest job of
 * the batch began (repeated as the batch grows backwards). With nothing
 * claimable the batch is anchored at the current time, so one that just
 * finished is reported a little longer. The gap joins uploads that arrive
 * more slowly than they are optimized.
 */
final class Progress {

	/** Seconds the queue may sit empty within one batch. */
	public const GAP = MINUTE_IN_SECONDS;

	/** Jobs last changed longer ago than this are never part of a batch. */
	private const WINDOW = DAY_IN_SECONDS;

	/** Most jobs looked at. */
	private const LIMIT = 2000;

	/**
	 * The user's batch and their bulk run.
	 *
	 * @param int $user_id User ID.
	 * @return array{batch: array<string, int>, bulk: array<string, int|string>|null}
	 */
	public static function for_user( int $user_id ): array {
		return array(
			'batch' => self::batch( $user_id ),
			'bulk'  => self::bulk( $user_id ),
		);
	}

	/**
	 * The current batch of jobs outside bulk runs.
	 *
	 * @param int $user_id User ID.
	 * @return array{id: int, total: int, finished: int, paused: int, uploads: int, filesTotal: int, filesFinished: int, bytesSaved: int}
	 */
	private static function batch( int $user_id ): array {
		$rows  = JobRepository::recent_jobs( $user_id, user_can( $user_id, Capabilities::MANAGE ), JobRepository::now( -self::WINDOW ), self::LIMIT );
		$start = time();
		$batch = array();
		// Claimable jobs come first, then the others, last changed first.
		foreach ( $rows as $row ) {
			if ( ! in_array( $row['status'], JobRepository::JOB_CLAIMABLE, true ) && self::time( $row['updated_at'] ) < $start - self::GAP ) {
				break;
			}
			$batch[] = $row;
			$start   = min( $start, self::time( $row['created_at'] ) );
		}

		$ids   = array_map( 'intval', array_column( $batch, 'id' ) );
		$by    = array_count_values( array_column( $batch, 'status' ) );
		$files = JobRepository::file_counts( $ids );
		return array(
			'id'            => $ids ? min( $ids ) : 0,
			'total'         => count( $batch ),
			'finished'      => $by['done'] ?? 0,
			'paused'        => $by['paused'] ?? 0,
			'uploads'       => array_count_values( array_column( $batch, 'type' ) )['upload'] ?? 0,
			'filesTotal'    => $files['total'],
			'filesFinished' => $files['finished'],
			'bytesSaved'    => LogRepository::bytes_saved( $ids ),
		);
	}

	/**
	 * The user's unfinished bulk run, in images.
	 *
	 * @param int $user_id User ID.
	 * @return array{total: int, finished: int, status: string}|null Null when they have none.
	 */
	private static function bulk( int $user_id ): ?array {
		$run = BulkRepository::active_run();
		if ( ! $run || $run['owner_id'] !== $user_id ) {
			return null;
		}
		$counts = BulkRepository::counts( $run['id'] );
		return array(
			'total'    => $run['total'],
			'finished' => $counts['done'] + $counts['skipped'] + $counts['failed'] + $counts['cancelled'],
			'status'   => (string) $run['status'],
		);
	}

	/**
	 * A UTC MySQL datetime as a timestamp.
	 *
	 * @param string $datetime Y-m-d H:i:s.
	 */
	private static function time( string $datetime ): int {
		return (int) strtotime( $datetime . ' UTC' );
	}
}
