<?php
/**
 * Optimization log.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Log;

use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Queue\JobRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Plugin-owned table.

/**
 * Writes one `oo_log` row per attachment per job, with per-file details in
 * the `files` JSON, and a row for a bulk image deleted before it got a job.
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
	 */
	public static function log_bulk_skip( array $run, int $attachment_id, string $reason ): int {
		global $wpdb;
		$path  = get_attached_file( $attachment_id, true );
		$key   = $path ? FileSet::key_for( $path ) : null;
		$files = null === $key ? array() : array(
			array(
				'key'    => $key,
				'status' => 'skipped',
				'reason' => $reason,
			),
		);
		$wpdb->insert(
			JobRepository::table( 'oo_log' ),
			array(
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
				'run_id'          => (int) $run['id'],
				'attachment_id'   => $attachment_id,
				'user_id'         => (int) $run['owner_id'],
				'taken_over_from' => (int) ( $run['taken_over_from'] ?? 0 ),
				'outcome'         => 'skipped',
				'reason'          => $reason,
				'settings'        => wp_json_encode( $run['options'] ),
				'files'           => wp_json_encode( $files ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Logs an original that could not follow its renamed file.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Original's old uploads-relative key.
	 * @param string $to            Renamed file's uploads-relative key.
	 * @return bool Whether the record was saved.
	 */
	public static function log_original_rename_failure( int $attachment_id, string $from, string $to ): bool {
		global $wpdb;
		$files = wp_json_encode(
			array(
				array(
					'key'    => $from,
					'status' => 'failed',
					'reason' => 'original-failed',
					'detail' => sprintf(
						/* translators: 1: old file name, 2: new file name, relative to uploads. */
						__( 'The original could not be moved from %1$s to %2$s. Check the originals folder.', 'open-optimizer' ),
						$from,
						$to
					),
				),
			)
		);
		if ( false === $files ) {
			return false;
		}
		return 1 === $wpdb->insert(
			JobRepository::table( 'oo_log' ),
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'attachment_id' => $attachment_id,
				'user_id'       => 0,
				'outcome'       => 'failed',
				'reason'        => 'original-failed',
				'files'         => $files,
			)
		);
	}

	/**
	 * Logs versions left behind when an attachment is deleted or reconciled.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $keys          Uploads-relative version paths.
	 * @return bool Whether the record was saved.
	 */
	public static function log_version_cleanup_failure( int $attachment_id, array $keys ): bool {
		global $wpdb;
		$files = array_map(
			static fn( string $key ): array => array(
				'key'    => $key,
				'status' => 'failed',
				'reason' => 'version-delete-failed',
				'detail' => __( 'The WebP could not be removed or moved. Check the file in the uploads folder.', 'open-optimizer' ),
			),
			$keys
		);
		$json  = wp_json_encode( $files );
		if ( false === $json ) {
			return false;
		}
		return 1 === $wpdb->insert(
			JobRepository::table( 'oo_log' ),
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'attachment_id' => $attachment_id,
				'user_id'       => 0,
				'outcome'       => 'failed',
				'reason'        => 'version-delete-failed',
				'files'         => $json,
			)
		);
	}

	/**
	 * Logs a size rewrite that could not be marked or reconciled.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           Uploads-relative file key.
	 * @param bool   $unmarked      The rewrite marker could not be saved.
	 * @return bool Whether the record was saved.
	 */
	public static function log_rewrite_failure( int $attachment_id, string $key, bool $unmarked ): bool {
		global $wpdb;
		$reason = $unmarked ? 'rewrite-unmarked' : 'rewrite-pending';
		$files  = wp_json_encode(
			array(
				array(
					'key'    => $key,
					'status' => 'failed',
					'reason' => $reason,
					'detail' => $unmarked
						? __( 'The rewritten size could not be marked. Its old original or WebP may still be used.', 'open-optimizer' )
						: __( 'The rewritten size will be reconciled when the image is next processed.', 'open-optimizer' ),
				),
			)
		);
		if ( false === $files ) {
			return false;
		}
		return 1 === $wpdb->insert(
			JobRepository::table( 'oo_log' ),
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'attachment_id' => $attachment_id,
				'user_id'       => 0,
				'outcome'       => 'failed',
				'reason'        => $reason,
				'files'         => $files,
			)
		);
	}

	/**
	 * Fetches log rows for an attachment, newest first.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_attachment( int $attachment_id ): array {
		global $wpdb;
		$table = JobRepository::table( 'oo_log' );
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
			JobRepository::table( 'oo_log' ),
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
