<?php
/**
 * Optimization log.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Log;

use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Plugin-owned table.

/**
 * Writes one `opimop_log` row per attachment per job, with per-file details in
 * the `files` JSON, and a row for an image skipped before it got a job.
 * Reading and pruning are in LogRepository.
 */
final class Logger {

	/**
	 * Logs a finished job.
	 *
	 * @param array<string, mixed>             $job   Job row.
	 * @param array<int, array<string, mixed>> $items The job's items.
	 * @return int[] Log row IDs.
	 */
	public static function log_job( array $job, array $items ): array {
		$by_attachment = array();
		foreach ( $items as $item ) {
			$by_attachment[ $item['attachment_id'] ][] = $item;
		}
		$ids = array();
		foreach ( $by_attachment as $attachment_id => $group ) {
			$ids[] = self::log_attachment( $job, (int) $attachment_id, $group );
		}
		return $ids;
	}

	/**
	 * Logs a bulk image that was skipped without a job: already optimized
	 * with these settings, busy, unsupported, sharing its files, or deleted
	 * while it waited. Its main file is recorded while it is still known
	 * (during `delete_attachment`), so the record can name it. A run taken
	 * over records its previous owner too, as job records do.
	 *
	 * @param array<string, mixed> $run           Run row.
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $reason        Why it was skipped.
	 * @param string[]             $keys          Files needing attention, otherwise log the main file.
	 */
	public static function log_bulk_skip( array $run, int $attachment_id, string $reason, array $keys = array() ): int {
		return self::insert_skip(
			$attachment_id,
			$reason,
			$keys,
			array(
				'run_id'          => (int) $run['id'],
				'user_id'         => (int) $run['owner_id'],
				'taken_over_from' => (int) ( $run['taken_over_from'] ?? 0 ),
				'settings'        => wp_json_encode( $run['options'] ),
			)
		);
	}

	/**
	 * Logs an image outside a bulk run that didn't get a job, or a file the
	 * plugin had to set aside.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param int      $user_id       Whose job it would have been; 0 for none.
	 * @param string   $reason        What happened.
	 * @param string[] $keys          Files needing attention, otherwise log the main file.
	 */
	public static function log_skip( int $attachment_id, int $user_id, string $reason, array $keys = array() ): int {
		return self::insert_skip(
			$attachment_id,
			$reason,
			$keys,
			array(
				'user_id'  => $user_id,
				'settings' => wp_json_encode( JobService::worker_options() ),
			)
		);
	}

	/**
	 * Writes the row of an image without a job.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $reason        Why it was skipped.
	 * @param string[]             $keys          Files needing attention, otherwise log the main file.
	 * @param array<string, mixed> $columns       Whose it was, and with which settings.
	 */
	private static function insert_skip( int $attachment_id, string $reason, array $keys, array $columns ): int {
		global $wpdb;
		if ( ! $keys ) {
			$path = get_attached_file( $attachment_id, true );
			$key  = $path ? FileSet::key_for( $path ) : null;
			if ( null !== $key ) {
				$keys[] = $key;
			}
		}
		$files = array();
		foreach ( $keys as $key ) {
			$files[] = array(
				'key'    => $key,
				'status' => 'skipped',
				'reason' => $reason,
			);
		}
		$wpdb->insert(
			JobRepository::table( 'opimop_log' ),
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'attachment_id' => $attachment_id,
				'outcome'       => 'skipped',
				'reason'        => $reason,
				'files'         => wp_json_encode( $files ),
			) + $columns
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetches log rows for an attachment, newest first.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_attachment( int $attachment_id ): array {
		global $wpdb;
		$table = JobRepository::table( 'opimop_log' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE attachment_id = %d ORDER BY id DESC", $attachment_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		return array_map( array( LogRepository::class, 'decode' ), (array) $rows );
	}

	/**
	 * Summarizes one attachment's items into a log row.
	 *
	 * @param array<string, mixed>             $job           Job row.
	 * @param int                              $attachment_id Attachment ID.
	 * @param array<int, array<string, mixed>> $items         Its items.
	 */
	private static function log_attachment( array $job, int $attachment_id, array $items ): int {
		global $wpdb;
		$files   = array();
		$counts  = array_fill_keys( JobRepository::ITEM_FINAL, 0 );
		$source  = 0;
		$output  = 0;
		$elapsed = 0;
		$reasons = array();
		foreach ( $items as $item ) {
			$result = is_array( $item['result'] ) ? $item['result'] : array();
			$status = in_array( $item['status'], JobRepository::ITEM_FINAL, true ) ? $item['status'] : 'cancelled';
			++$counts[ $status ];
			$elapsed += (int) ( $result['elapsed_ms'] ?? 0 );
			if ( 'done' === $status ) {
				$source += (int) ( $result['source_bytes'] ?? 0 );
				$output += (int) ( $result['optimized_bytes'] ?? 0 );
			} elseif ( ! empty( $result['reason'] ) ) {
				$reasons[] = (string) $result['reason'];
			}
			$files[] = array(
				'key'    => $item['file_key'],
				'status' => $status,
			) + $result;
		}

		if ( $counts['done'] ) {
			$outcome = 'optimized';
			$reason  = $counts['failed'] ? 'partial' : '';
		} elseif ( $counts['failed'] ) {
			$outcome = 'failed';
			$reason  = $reasons[0] ?? '';
		} elseif ( count( $items ) === $counts['cancelled'] ) {
			$outcome = 'cancelled';
			$reason  = '';
		} else {
			$outcome = 'skipped';
			$reason  = $reasons[0] ?? '';
		}

		$wpdb->insert(
			JobRepository::table( 'opimop_log' ),
			array(
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
				'job_id'          => (int) $job['id'],
				'run_id'          => (int) ( $job['run_id'] ?? 0 ),
				'attachment_id'   => $attachment_id,
				'user_id'         => (int) $job['owner_id'],
				'taken_over_from' => (int) ( $job['taken_over_from'] ?? 0 ),
				'outcome'         => $outcome,
				'reason'          => $reason,
				'source_bytes'    => $source,
				'optimized_bytes' => $output,
				'settings'        => wp_json_encode( $job['options'] ),
				'elapsed_ms'      => $elapsed,
				'files'           => wp_json_encode( $files ),
			)
		);
		return (int) $wpdb->insert_id;
	}
}
