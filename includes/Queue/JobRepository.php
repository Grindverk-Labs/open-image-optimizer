<?php
/**
 * Job and item storage.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Queue;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Plugin-owned tables; rows change constantly, so object caching would go stale.

/**
 * Reads and writes the `oo_jobs` and `oo_job_items` tables. One item is one
 * file. Stage 4 adds leases with expiry, claiming and priorities on top.
 */
final class JobRepository {

	public const JOB_ACTIVE = array( 'queued', 'running' );

	public const ITEM_FINAL = array( 'done', 'skipped', 'failed', 'cancelled' );

	/**
	 * Creates a job with one queued item per file, leased to the owner.
	 *
	 * @param string                           $type          upload, manual or bulk.
	 * @param int                              $priority      1 (highest) to 3.
	 * @param int                              $owner_id      User ID.
	 * @param array<string, mixed>             $options       Worker options.
	 * @param int                              $attachment_id Attachment ID.
	 * @param array<int, array<string, mixed>> $files         FileSet records.
	 * @return int Job ID, or 0 when the job or one of its items couldn't be saved.
	 */
	public static function create( string $type, int $priority, int $owner_id, array $options, int $attachment_id, array $files ): int {
		global $wpdb;
		$now     = self::now();
		$created = $wpdb->insert(
			self::table( 'oo_jobs' ),
			array(
				'type'       => $type,
				'priority'   => $priority,
				'status'     => 'running',
				'owner_id'   => $owner_id,
				'options'    => (string) wp_json_encode( $options ),
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$job_id  = $created ? (int) $wpdb->insert_id : 0;
		if ( ! $job_id ) {
			return 0;
		}
		foreach ( $files as $file ) {
			$created = $wpdb->insert(
				self::table( 'oo_job_items' ),
				array(
					'job_id'        => $job_id,
					'attachment_id' => $attachment_id,
					'file_key'      => $file['key'],
					'file_path'     => $file['key'],
					'fingerprint'   => $file['fingerprint'],
					'status'        => 'queued',
					'lease_owner'   => $owner_id,
					'lease_token'   => wp_generate_password( 32, false ),
					'created_at'    => $now,
					'updated_at'    => $now,
				)
			);
			if ( ! $created ) {
				// A job missing items could never finish; remove all of it.
				$wpdb->delete( self::table( 'oo_job_items' ), array( 'job_id' => $job_id ), array( '%d' ) );
				$wpdb->delete( self::table( 'oo_jobs' ), array( 'id' => $job_id ), array( '%d' ) );
				return 0;
			}
		}
		return $job_id;
	}

	/**
	 * A job row, with options decoded.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed>|null
	 */
	public static function job( int $job_id ): ?array {
		global $wpdb;
		$table = self::table( 'oo_jobs' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		if ( ! $row ) {
			return null;
		}
		$row['options'] = json_decode( (string) $row['options'], true ) ?? array();
		return self::ints( $row, array( 'id', 'priority', 'owner_id' ) );
	}

	/**
	 * An item row, with its result decoded.
	 *
	 * @param int $item_id Item ID.
	 * @return array<string, mixed>|null
	 */
	public static function item( int $item_id ): ?array {
		global $wpdb;
		$table = self::table( 'oo_job_items' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $item_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		return $row ? self::decode_item( $row ) : null;
	}

	/**
	 * A job's items in creation order.
	 *
	 * @param int $job_id Job ID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function items( int $job_id ): array {
		global $wpdb;
		$table = self::table( 'oo_job_items' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE job_id = %d ORDER BY id", $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		return array_map( array( self::class, 'decode_item' ), $rows );
	}

	/**
	 * The unfinished job that includes an attachment, if any.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, mixed>|null
	 */
	public static function active_job_for( int $attachment_id ): ?array {
		global $wpdb;
		$jobs   = self::table( 'oo_jobs' );
		$items  = self::table( 'oo_job_items' );
		$job_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT j.id FROM {$jobs} j JOIN {$items} i ON i.job_id = j.id WHERE i.attachment_id = %d AND j.status IN ('queued','running') ORDER BY j.id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names.
				$attachment_id
			)
		);
		return $job_id ? self::job( $job_id ) : null;
	}

	/**
	 * Updates an item.
	 *
	 * @param int                  $item_id Item ID.
	 * @param array<string, mixed> $fields  Columns; `result` is JSON-encoded.
	 */
	public static function update_item( int $item_id, array $fields ): void {
		global $wpdb;
		if ( array_key_exists( 'result', $fields ) ) {
			$fields['result'] = wp_json_encode( $fields['result'] );
		}
		$fields['updated_at'] = self::now();
		$wpdb->update( self::table( 'oo_job_items' ), $fields, array( 'id' => $item_id ) );
	}

	/**
	 * IDs of an attachment's unfinished jobs, oldest first.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[]
	 */
	public static function active_job_ids( int $attachment_id ): array {
		global $wpdb;
		$jobs  = self::table( 'oo_jobs' );
		$items = self::table( 'oo_job_items' );
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT j.id FROM {$jobs} j JOIN {$items} i ON i.job_id = j.id WHERE i.attachment_id = %d AND j.status IN ('queued','running') ORDER BY j.id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names.
					$attachment_id
				)
			)
		);
	}

	/**
	 * Whether any job on this site is unfinished.
	 */
	public static function has_active_jobs(): bool {
		global $wpdb;
		$table = self::table( 'oo_jobs' );
		return (bool) $wpdb->get_var( "SELECT 1 FROM {$table} WHERE status IN ('queued','running') LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
	}

	/**
	 * Moves a job from an active status to `$status`. Only one caller can
	 * win when several finish the same job at once.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $status New status.
	 * @return bool Whether this call changed the status.
	 */
	public static function finish_job( int $job_id, string $status ): bool {
		global $wpdb;
		$table = self::table( 'oo_jobs' );
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status IN ('queued','running')", $status, self::now(), $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}

	/**
	 * Marks a job's unfinished items cancelled.
	 *
	 * @param int $job_id Job ID.
	 */
	public static function cancel_items( int $job_id ): void {
		global $wpdb;
		$table = self::table( 'oo_job_items' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'cancelled', updated_at = %s WHERE job_id = %d AND status = 'queued'", self::now(), $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}

	/**
	 * Prefixed table name for the current site.
	 *
	 * @param string $name Unprefixed name.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	/**
	 * Current UTC time in MySQL format.
	 */
	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Decodes an item row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function decode_item( array $row ): array {
		$row['result'] = null === $row['result'] ? null : json_decode( (string) $row['result'], true );
		return self::ints( $row, array( 'id', 'job_id', 'attachment_id', 'attempts', 'lease_owner' ) );
	}

	/**
	 * Casts columns to int.
	 *
	 * @param array<string, mixed> $row  Row.
	 * @param string[]             $cols Columns.
	 * @return array<string, mixed>
	 */
	private static function ints( array $row, array $cols ): array {
		foreach ( $cols as $col ) {
			$row[ $col ] = (int) $row[ $col ];
		}
		return $row;
	}
}
