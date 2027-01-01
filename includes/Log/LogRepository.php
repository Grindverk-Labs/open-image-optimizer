<?php
/**
 * Reading, deleting and pruning log records.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Log;

use OpenOptimizer\Queue\JobRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Plugin-owned table.

/**
 * Queries `opimop_log` with the visibility rule: users who may view all logs see
 * every record; others see records of jobs they owned when they finished or
 * owned before a takeover. Records of unowned jobs are for the first group.
 */
final class LogRepository {

	/** Rows one prune or delete statement removes. */
	private const BATCH = 1000;

	/** Outcomes a record can have. */
	public const OUTCOMES = array( 'optimized', 'skipped', 'failed', 'cancelled' );

	/**
	 * A page of records, newest first.
	 *
	 * @param int                  $viewer   User ID.
	 * @param bool                 $all      Whether the viewer may see every user's records.
	 * @param array<string, mixed> $filters  outcome, user (with $all), attachment, run; empty values are ignored.
	 * @param int                  $page     Page, from 1.
	 * @param int                  $per_page Rows per page.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function query( int $viewer, bool $all, array $filters, int $page, int $per_page ): array {
		global $wpdb;
		$table                  = self::table();
		list( $where, $params ) = self::where( $viewer, $all, $filters );
		$count_sql              = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		$total                  = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name and placeholder clauses built in where().
		$rows_params            = array_merge( $params, array( $per_page, max( 0, $page - 1 ) * $per_page ) );
		$rows                   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $rows_params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table name and placeholder clauses built in where().
		return array(
			'rows'  => array_map( array( self::class, 'decode' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Users who have records (as owner or as the owner before a takeover).
	 *
	 * @return int[]
	 */
	public static function user_ids(): array {
		global $wpdb;
		$table = self::table();
		return array_map( 'intval', $wpdb->get_col( "SELECT user_id FROM {$table} WHERE user_id > 0 UNION SELECT taken_over_from FROM {$table} WHERE taken_over_from > 0" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}

	/**
	 * Deletes every record.
	 *
	 * @return int Rows deleted.
	 */
	public static function delete_all(): int {
		global $wpdb;
		$table   = self::table();
		$deleted = self::in_batches( "DELETE FROM {$table} ORDER BY id LIMIT " . self::BATCH );
		self::announce( $deleted );
		return $deleted;
	}

	/**
	 * Removes records older than `$max_days` (0 for no age limit), then all
	 * but the newest `$max_records`.
	 *
	 * @param int $max_days    Age limit in days; 0 for none.
	 * @param int $max_records Count limit.
	 * @return int Rows deleted.
	 */
	public static function prune( int $max_days, int $max_records ): int {
		global $wpdb;
		$table   = self::table();
		$deleted = 0;
		if ( $max_days > 0 ) {
			$cutoff  = gmdate( 'Y-m-d H:i:s', time() - $max_days * DAY_IN_SECONDS );
			$deleted = self::in_batches( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s ORDER BY id LIMIT %d", $cutoff, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		}

		// The newest record beyond the limit; it and everything older go.
		$last = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", max( 0, $max_records ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		if ( $last ) {
			$deleted += self::in_batches( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d ORDER BY id LIMIT %d", $last, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		}
		self::announce( $deleted );
		return $deleted;
	}

	/**
	 * Bytes saved by some jobs, from their log records.
	 *
	 * @param int[] $job_ids Job IDs.
	 */
	public static function bytes_saved( array $job_ids ): int {
		global $wpdb;
		if ( ! $job_ids ) {
			return 0;
		}
		$table = self::table();
		$ids   = implode( ',', array_map( 'intval', $job_ids ) );
		$row   = (array) $wpdb->get_row( "SELECT SUM( source_bytes ) AS source, SUM( optimized_bytes ) AS optimized FROM {$table} WHERE job_id IN ({$ids}) AND outcome = 'optimized'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and integer IDs.
		return max( 0, (int) ( $row['source'] ?? 0 ) - (int) ( $row['optimized'] ?? 0 ) );
	}

	/**
	 * Decodes a row: integer columns, and the settings and files JSON.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	public static function decode( array $row ): array {
		foreach ( array( 'id', 'job_id', 'run_id', 'attachment_id', 'user_id', 'taken_over_from', 'source_bytes', 'optimized_bytes', 'elapsed_ms' ) as $column ) {
			$row[ $column ] = (int) ( $row[ $column ] ?? 0 );
		}
		$row['settings'] = json_decode( (string) $row['settings'], true );
		$files           = json_decode( (string) $row['files'], true );
		$row['files']    = is_array( $files ) ? $files : array();
		return $row;
	}

	/**
	 * The WHERE condition and bound parameters for a viewer and filters.
	 *
	 * @param int                  $viewer  User ID.
	 * @param bool                 $all     Whether the viewer sees every user's records.
	 * @param array<string, mixed> $filters Filters.
	 * @return array{0: string, 1: mixed[]} SQL clause with placeholders and its parameter values.
	 */
	private static function where( int $viewer, bool $all, array $filters ): array {
		if ( ! $all && $viewer <= 0 ) {
			return array( '1 = 0', array() );
		}
		$parts  = array( '1 = 1' );
		$params = array();
		$user   = $all ? (int) ( $filters['user'] ?? 0 ) : $viewer;
		if ( $user > 0 ) {
			$parts[]  = '( user_id = %d OR taken_over_from = %d )';
			$params[] = $user;
			$params[] = $user;
		}
		if ( in_array( $filters['outcome'] ?? '', self::OUTCOMES, true ) ) {
			$parts[]  = 'outcome = %s';
			$params[] = $filters['outcome'];
		}
		$columns = array(
			'attachment' => 'attachment_id',
			'run'        => 'run_id',
		);
		foreach ( $columns as $filter => $column ) {
			if ( ! empty( $filters[ $filter ] ) ) {
				$parts[]  = "{$column} = %d";
				$params[] = (int) $filters[ $filter ];
			}
		}
		return array( implode( ' AND ', $parts ), $params );
	}

	/**
	 * Repeats a DELETE ... LIMIT until it removes fewer rows than a batch.
	 *
	 * @param string $sql Prepared statement.
	 * @return int Rows deleted.
	 */
	private static function in_batches( string $sql ): int {
		global $wpdb;
		$deleted = 0;
		do {
			$rows     = (int) $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller.
			$deleted += $rows;
		} while ( self::BATCH === $rows );
		return $deleted;
	}

	/**
	 * Fires the pruned hook when rows were removed.
	 *
	 * @param int $deleted Rows deleted.
	 */
	private static function announce( int $deleted ): void {
		if ( $deleted ) {
			/**
			 * Fires after log records were removed, by retention or by deleting all.
			 *
			 * @param int $deleted Rows deleted.
			 */
			do_action( 'open_optimizer_logs_pruned', $deleted );
		}
	}

	/**
	 * The table name for the current site.
	 */
	private static function table(): string {
		return JobRepository::table( 'opimop_log' );
	}
}
