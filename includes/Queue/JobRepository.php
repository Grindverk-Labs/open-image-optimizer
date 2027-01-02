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
 * Reads and writes the `opimop_jobs` and `opimop_job_items` tables. One item is one
 * file. A runner leases queued items for a while (claim); the lease token
 * proves which runner may post the result.
 *
 * Job statuses: held (a preview; not claimable) → queued → running (an item
 * was claimed) ⇄ paused → done | cancelled.
 */
final class JobRepository {

	/** Unfinished: the attachment is busy, and leased items may still post results. */
	public const JOB_ACTIVE = array( 'held', 'queued', 'running', 'paused' );

	/** Runners may claim items of these jobs. */
	public const JOB_CLAIMABLE = array( 'queued', 'running' );

	public const ITEM_FINAL = array( 'done', 'skipped', 'failed', 'cancelled' );

	/** Priority by job type: uploads first, bulk last. */
	public const PRIORITY = array(
		'upload' => 1,
		'manual' => 2,
		'bulk'   => 3,
	);

	/**
	 * Creates a job with one queued item per file. Items get a lease token
	 * only when a runner claims them.
	 *
	 * @param string                                     $type          upload, manual or bulk.
	 * @param int                                        $owner_id      User ID; 0 for none (any manager's runner may claim it).
	 * @param array<string, mixed>                       $options       Worker options.
	 * @param int                                        $attachment_id Attachment ID.
	 * @param array<int, array<string, mixed>>           $files         FileSet records.
	 * @param string                                     $status        queued, or held for a preview.
	 * @param int                                        $run_id        Bulk run, or 0.
	 * @param array<string, string|array<string, mixed>> $skipped Files skipped before the job starts: key => reason, or key => result fields (reason, source_bytes).
	 * @return int Job ID, or 0 when the job or one of its items couldn't be saved.
	 */
	public static function create( string $type, int $owner_id, array $options, int $attachment_id, array $files, string $status = 'queued', int $run_id = 0, array $skipped = array() ): int {
		global $wpdb;
		$now     = self::now();
		$created = $wpdb->insert(
			self::table( 'opimop_jobs' ),
			array(
				'type'          => $type,
				'priority'      => self::PRIORITY[ $type ] ?? 2,
				'status'        => $status,
				'owner_id'      => $owner_id,
				'attachment_id' => $attachment_id,
				'run_id'        => $run_id,
				'options'       => (string) wp_json_encode( $options ),
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);
		$job_id  = $created ? (int) $wpdb->insert_id : 0;
		if ( ! $job_id ) {
			return 0;
		}
		$rows = array();
		foreach ( $files as $file ) {
			$rows[] = array(
				'file_key'    => $file['key'],
				'file_path'   => $file['key'],
				'fingerprint' => $file['fingerprint'],
				'status'      => 'queued',
				'width'       => (int) ( $file['width'] ?? 0 ),
				'height'      => (int) ( $file['height'] ?? 0 ),
			);
		}
		foreach ( $skipped as $key => $reason ) {
			// A reason, or the result fields (reason, source_bytes).
			$result = is_array( $reason ) ? $reason : array( 'reason' => $reason );
			$rows[] = array(
				'file_key'  => (string) $key,
				'file_path' => '',
				'status'    => 'skipped',
				'result'    => (string) wp_json_encode( array( 'outcome' => 'skipped' ) + $result ),
			);
		}
		foreach ( $rows as $row ) {
			$created = $wpdb->insert(
				self::table( 'opimop_job_items' ),
				$row + array(
					'job_id'        => $job_id,
					'attachment_id' => $attachment_id,
					'lease_owner'   => $owner_id,
					'created_at'    => $now,
					'updated_at'    => $now,
				)
			);
			if ( ! $created ) {
				// A job missing items could never finish; remove all of it.
				$wpdb->delete( self::table( 'opimop_job_items' ), array( 'job_id' => $job_id ), array( '%d' ) );
				$wpdb->delete( self::table( 'opimop_jobs' ), array( 'id' => $job_id ), array( '%d' ) );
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
		$table = self::table( 'opimop_jobs' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		if ( ! $row ) {
			return null;
		}
		$row['options'] = json_decode( (string) $row['options'], true ) ?? array();
		return self::ints( $row, array( 'id', 'priority', 'owner_id', 'attachment_id', 'taken_over_from', 'run_id' ) );
	}

	/**
	 * An item row, with its result decoded.
	 *
	 * @param int $item_id Item ID.
	 * @return array<string, mixed>|null
	 */
	public static function item( int $item_id ): ?array {
		global $wpdb;
		$table = self::table( 'opimop_job_items' );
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
		$table = self::table( 'opimop_job_items' );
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
		$active = self::in_list( self::JOB_ACTIVE );
		$jobs   = self::table( 'opimop_jobs' );
		$items  = self::table( 'opimop_job_items' );
		$job_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT j.id FROM {$jobs} j JOIN {$items} i ON i.job_id = j.id WHERE i.attachment_id = %d AND j.status IN ({$active}) ORDER BY j.id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names and escaped status lists.
				$attachment_id
			)
		);
		return $job_id ? self::job( $job_id ) : null;
	}

	/**
	 * The latest job a bulk run made for an attachment, finished or not.
	 *
	 * @param int $run_id        Run ID.
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, mixed>|null
	 */
	public static function job_for_run( int $run_id, int $attachment_id ): ?array {
		global $wpdb;
		$jobs   = self::table( 'opimop_jobs' );
		$job_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$jobs} WHERE run_id = %d AND attachment_id = %d ORDER BY id DESC LIMIT 1", $run_id, $attachment_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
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
		$wpdb->update( self::table( 'opimop_job_items' ), $fields, array( 'id' => $item_id ) );
	}

	/**
	 * IDs of an attachment's unfinished jobs, oldest first.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[]
	 */
	public static function active_job_ids( int $attachment_id ): array {
		global $wpdb;
		$active = self::in_list( self::JOB_ACTIVE );
		$jobs   = self::table( 'opimop_jobs' );
		$items  = self::table( 'opimop_job_items' );
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT j.id FROM {$jobs} j JOIN {$items} i ON i.job_id = j.id WHERE i.attachment_id = %d AND j.status IN ({$active}) ORDER BY j.id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names and escaped status lists.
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
		$active = self::in_list( self::JOB_ACTIVE );
		$table  = self::table( 'opimop_jobs' );
		return (bool) $wpdb->get_var( "SELECT 1 FROM {$table} WHERE status IN ({$active}) LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and escaped status list.
	}

	/**
	 * Leases up to `$count` claimable items, in priority order: the user's own
	 * jobs, plus unowned jobs for managers. An image's small files come first:
	 * finding their quality is quick, and its large files start from that. Two
	 * runners can't lease the same item: the UPDATE only takes rows whose lease
	 * is free. It checks the job again too, so a job paused or taken over since
	 * the SELECT isn't leased.
	 *
	 * @param int  $user_id Runner's user.
	 * @param bool $manager Whether the user may claim unowned jobs.
	 * @param int  $count   Most items to lease.
	 * @param int  $seconds Lease length.
	 * @return array<int, array<string, mixed>> Leased items, each with its token.
	 */
	public static function claim( int $user_id, bool $manager, int $count, int $seconds ): array {
		global $wpdb;
		$claimable = self::in_list( self::JOB_CLAIMABLE );
		$in_run    = self::run_allows_claims();
		$jobs      = self::table( 'opimop_jobs' );
		$items     = self::table( 'opimop_job_items' );
		$now       = self::now();
		$ids       = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT i.id FROM {$items} i JOIN {$jobs} j ON j.id = i.job_id WHERE ( j.owner_id = %d OR j.owner_id = %d ) AND j.status IN ({$claimable}) AND {$in_run} AND i.status = 'queued' AND ( i.lease_expires IS NULL OR i.lease_expires < %s ) ORDER BY j.priority, j.id, i.width * i.height, i.id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names and escaped status lists.
				$user_id,
				$manager ? 0 : $user_id,
				$now,
				$count
			)
		);
		if ( ! $ids ) {
			return array();
		}
		$token = wp_generate_password( 32, false );
		$in    = implode( ',', array_map( 'intval', $ids ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$items} i JOIN {$jobs} j ON j.id = i.job_id SET i.lease_token = %s, i.lease_expires = %s, i.updated_at = %s WHERE i.id IN ({$in}) AND i.status = 'queued' AND ( i.lease_expires IS NULL OR i.lease_expires < %s ) AND j.status IN ({$claimable}) AND {$in_run} AND ( j.owner_id = %d OR j.owner_id = %d )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names, integer IDs and escaped status list.
				$token,
				self::now( $seconds ),
				$now,
				$now,
				$user_id,
				$manager ? 0 : $user_id
			)
		);
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$items} WHERE lease_token = BINARY %s ORDER BY job_id, width * height, id", $token ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		$rows = array_map( array( self::class, 'decode_item' ), $rows );
		foreach ( array_unique( array_column( $rows, 'job_id' ) ) as $job_id ) {
			self::transition( (int) $job_id, array( 'queued' ), 'running' );
		}
		return $rows;
	}

	/**
	 * Leases one item of an active, unpaused job (the preview of a held job,
	 * or a specific file). Checks job status and ownership atomically inside
	 * the UPDATE so a concurrent pause, cancel, or takeover cannot race it.
	 *
	 * @param int      $item_id Item ID.
	 * @param int      $seconds Lease length.
	 * @param int|null $user_id Caller user ID, or null to skip owner check.
	 * @param bool     $manager Whether the caller may work on any job.
	 * @return array<string, mixed>|null The leased item, or null when it isn't free.
	 */
	public static function claim_item( int $item_id, int $seconds, ?int $user_id = null, bool $manager = false ): ?array {
		global $wpdb;
		if ( null !== $user_id && ! $manager && $user_id <= 0 ) {
			return null;
		}
		$items = self::table( 'opimop_job_items' );
		$jobs  = self::table( 'opimop_jobs' );
		$now   = self::now();
		$token = wp_generate_password( 32, false );
		$scope = null !== $user_id && ! $manager;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$items} i JOIN {$jobs} j ON j.id = i.job_id SET i.lease_token = %s, i.lease_expires = %s, i.updated_at = %s WHERE i.id = %d AND i.status = 'queued' AND ( i.lease_expires IS NULL OR i.lease_expires < %s ) AND j.status IN ('held','queued','running') AND ( %d = 0 OR j.owner_id = %d )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names.
				$token,
				self::now( $seconds ),
				$now,
				$item_id,
				$now,
				$scope ? 1 : 0,
				(int) $user_id
			)
		);
		$item = self::item( $item_id );
		if ( ! $item || ! hash_equals( $token, (string) $item['lease_token'] ) ) {
			return null;
		}
		self::transition( $item['job_id'], array( 'queued' ), 'running' );
		return $item;
	}

	/**
	 * Extends live leases still held with these tokens.
	 *
	 * @param array<int, string> $leases  Item ID => lease token.
	 * @param int                $seconds Lease length from now.
	 * @param int|null           $user_id Caller user ID, or null to skip owner check.
	 * @param bool               $manager Whether the caller may renew any job's lease.
	 * @return int[] IDs of items whose lease is gone (finished, cancelled, expired, taken over).
	 */
	public static function renew( array $leases, int $seconds, ?int $user_id = null, bool $manager = false ): array {
		global $wpdb;
		$active = self::in_list( self::JOB_ACTIVE );
		$items  = self::table( 'opimop_job_items' );
		$jobs   = self::table( 'opimop_jobs' );
		$now    = self::now();
		$scope  = null !== $user_id && ! $manager;
		$lost   = array();
		foreach ( $leases as $item_id => $token ) {
			if ( $scope && $user_id <= 0 ) {
				$lost[] = (int) $item_id;
				continue;
			}
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$items} i JOIN {$jobs} j ON j.id = i.job_id SET i.lease_expires = %s WHERE i.id = %d AND i.lease_token = BINARY %s AND i.lease_token <> '' AND i.status = 'queued' AND i.lease_expires >= %s AND j.status IN ({$active}) AND ( %d = 0 OR j.owner_id = %d )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names and escaped status lists.
					self::now( $seconds ),
					(int) $item_id,
					(string) $token,
					$now,
					$scope ? 1 : 0,
					(int) $user_id
				)
			);
			// MySQL reports 0 changed rows when the time didn't change, so check again.
			if ( ! $updated && ! self::holds( (int) $item_id, (string) $token, $user_id, $manager ) ) {
				$lost[] = (int) $item_id;
			}
		}
		return $lost;
	}

	/**
	 * Gives leased items back to the queue.
	 *
	 * @param array<int, string> $leases  Item ID => lease token.
	 * @param int|null           $user_id Caller user ID, or null to skip owner check.
	 * @param bool               $manager Whether the caller may release any job's lease.
	 */
	public static function release( array $leases, ?int $user_id = null, bool $manager = false ): void {
		global $wpdb;
		$scope = null !== $user_id && ! $manager;
		if ( $scope && $user_id <= 0 ) {
			return;
		}
		$items = self::table( 'opimop_job_items' );
		$jobs  = self::table( 'opimop_jobs' );
		foreach ( $leases as $item_id => $token ) {
			if ( '' === (string) $token ) {
				continue;
			}
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$items} i JOIN {$jobs} j ON j.id = i.job_id SET i.lease_token = '', i.lease_expires = NULL WHERE i.id = %d AND i.lease_token = BINARY %s AND i.status = 'queued' AND ( %d = 0 OR j.owner_id = %d )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names.
					(int) $item_id,
					(string) $token,
					$scope ? 1 : 0,
					(int) $user_id
				)
			);
		}
	}

	/**
	 * Whether an item is queued and holds an unexpired lease with this token.
	 *
	 * @param int      $item_id Item ID.
	 * @param string   $token   Lease token.
	 * @param int|null $user_id Caller user ID, or null to skip owner check.
	 * @param bool     $manager Whether the caller may hold any job's lease.
	 */
	public static function holds( int $item_id, string $token, ?int $user_id = null, bool $manager = false ): bool {
		$item = self::item( $item_id );
		if ( ! $item || 'queued' !== $item['status'] || '' === $token || ! hash_equals( (string) $item['lease_token'], $token ) ) {
			return false;
		}
		if ( empty( $item['lease_expires'] ) || (string) $item['lease_expires'] < self::now() ) {
			return false;
		}
		if ( null !== $user_id && ! $manager ) {
			$job = self::job( (int) $item['job_id'] );
			return $user_id > 0 && $job && $job['owner_id'] === $user_id;
		}
		return true;
	}

	/**
	 * Moves a job between statuses, only from one of `$from`.
	 *
	 * @param int      $job_id Job ID.
	 * @param string[] $from   Allowed current statuses.
	 * @param string   $to     New status.
	 * @return bool Whether this call changed it.
	 */
	public static function transition( int $job_id, array $from, string $to ): bool {
		global $wpdb;
		$in    = self::in_list( $from );
		$table = self::table( 'opimop_jobs' );
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status IN ({$in})", $to, self::now(), $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and escaped status list.
	}

	/**
	 * Cancels every unfinished job on this site at once, without finishing
	 * them (no log rows, no hooks): for a site being deleted.
	 */
	public static function cancel_all(): void {
		global $wpdb;
		$active = self::in_list( self::JOB_ACTIVE );
		$table  = self::table( 'opimop_jobs' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'cancelled', updated_at = %s WHERE status IN ({$active})", self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and escaped status list.
	}

	/**
	 * Attachments with an unfinished item a runner leased, whether or not the
	 * lease has run out: only these can have a result on its way.
	 *
	 * @return int[] Attachment IDs.
	 */
	public static function leased_attachments(): array {
		global $wpdb;
		$items = self::table( 'opimop_job_items' );
		return array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT attachment_id FROM {$items} WHERE status = 'queued' AND lease_token <> ''" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}

	/**
	 * Replaces a held job's worker options.
	 *
	 * @param int                  $job_id  Job ID.
	 * @param array<string, mixed> $options Worker options.
	 * @return bool Whether the job was held and changed.
	 */
	public static function set_held_options( int $job_id, array $options ): bool {
		global $wpdb;
		$table = self::table( 'opimop_jobs' );
		return false !== $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET options = %s, updated_at = %s WHERE id = %d AND status = 'held'", (string) wp_json_encode( $options ), self::now(), $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}

	/**
	 * Gives a job to another user and revokes its live leases, so the old
	 * owner's runner drops its items.
	 *
	 * @param int $job_id  Job ID.
	 * @param int $user_id New owner.
	 */
	public static function reassign( int $job_id, int $user_id ): void {
		global $wpdb;
		$jobs  = self::table( 'opimop_jobs' );
		$items = self::table( 'opimop_job_items' );
		$job   = self::job( $job_id );
		if ( ! $job ) {
			return;
		}
		$wpdb->update(
			$jobs,
			array(
				'owner_id'        => $user_id,
				'taken_over_from' => $job['owner_id'],
				'updated_at'      => self::now(),
			),
			array( 'id' => $job_id )
		);
		$wpdb->query( $wpdb->prepare( "UPDATE {$items} SET lease_owner = %d, lease_token = '', lease_expires = NULL, updated_at = %s WHERE job_id = %d AND status = 'queued'", $user_id, self::now(), $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}

	/**
	 * Whether any item of a job is leased right now.
	 *
	 * @param int $job_id Job ID.
	 */
	public static function has_live_lease( int $job_id ): bool {
		global $wpdb;
		$items = self::table( 'opimop_job_items' );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$items} WHERE job_id = %d AND status = 'queued' AND lease_token <> '' AND lease_expires >= %s LIMIT 1", $job_id, self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}

	/**
	 * Held (preview) jobs nobody is previewing any more: unchanged since
	 * `$before`, with no live lease.
	 *
	 * @param string $before UTC time.
	 * @return int[] Job IDs.
	 */
	public static function abandoned_held( string $before ): array {
		global $wpdb;
		$jobs  = self::table( 'opimop_jobs' );
		$items = self::table( 'opimop_job_items' );
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT j.id FROM {$jobs} j WHERE j.status = 'held' AND j.updated_at < %s AND NOT EXISTS ( SELECT 1 FROM {$items} i WHERE i.job_id = j.id AND i.status = 'queued' AND i.lease_token <> '' AND i.lease_expires >= %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names.
					$before,
					self::now()
				)
			)
		);
	}

	/**
	 * Queued items a user's runner could claim now (own jobs, plus unowned
	 * ones for managers).
	 *
	 * @param int  $user_id User ID.
	 * @param bool $manager Whether unowned jobs count.
	 */
	public static function claimable_count( int $user_id, bool $manager ): int {
		global $wpdb;
		$claimable = self::in_list( self::JOB_CLAIMABLE );
		$in_run    = self::run_allows_claims();
		$jobs      = self::table( 'opimop_jobs' );
		$items     = self::table( 'opimop_job_items' );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$items} i JOIN {$jobs} j ON j.id = i.job_id WHERE ( j.owner_id = %d OR j.owner_id = %d ) AND j.status IN ({$claimable}) AND {$in_run} AND i.status = 'queued'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names and escaped status lists.
				$user_id,
				$manager ? 0 : $user_id
			)
		);
	}

	/**
	 * Jobs for the queue screens, newest first, with item counts.
	 *
	 * @param int|null $owner_id Only this owner's jobs, or null for all.
	 * @param string[] $statuses Job statuses.
	 * @param string   $since    Only jobs updated at or after this UTC time ('' for any).
	 * @param int      $limit    Most jobs.
	 * @param int      $offset   Jobs to skip (pagination).
	 * @param bool     $bulk     Include jobs of bulk runs (the Queue page shows a run as one row instead).
	 * @return array<int, array<string, mixed>> Jobs with `counts` (item status => count).
	 */
	public static function list_jobs( ?int $owner_id, array $statuses, string $since = '', int $limit = 100, int $offset = 0, bool $bulk = true ): array {
		global $wpdb;
		$jobs = self::table( 'opimop_jobs' );
		$in   = self::in_list( $statuses );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$jobs} WHERE status IN ({$in}) AND ( %d = 0 OR owner_id = %d ) AND updated_at >= %s AND ( %d = 1 OR run_id = 0 ) ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and escaped status list.
				null === $owner_id ? 0 : 1,
				(int) $owner_id,
				'' === $since ? '1970-01-01 00:00:00' : $since,
				$bulk ? 1 : 0,
				$limit,
				$offset
			),
			ARRAY_A
		);
		return self::with_counts( $rows );
	}

	/**
	 * How many jobs list_jobs() would page through.
	 *
	 * @param int|null $owner_id Only this owner's jobs, or null for all.
	 * @param string[] $statuses Job statuses.
	 * @param bool     $bulk     Include jobs of bulk runs.
	 */
	public static function count_jobs( ?int $owner_id, array $statuses, bool $bulk = true ): int {
		global $wpdb;
		$jobs = self::table( 'opimop_jobs' );
		$in   = self::in_list( $statuses );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$jobs} WHERE status IN ({$in}) AND ( %d = 0 OR owner_id = %d ) AND ( %d = 1 OR run_id = 0 )", null === $owner_id ? 0 : 1, (int) $owner_id, $bulk ? 1 : 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and escaped status list.
	}

	/**
	 * Jobs a user's runner works on (own, plus unowned for managers) with
	 * one of these statuses.
	 *
	 * @param int      $user_id  User ID.
	 * @param bool     $manager  Whether unowned jobs count.
	 * @param string[] $statuses Job statuses.
	 * @return int[] Job IDs.
	 */
	public static function runnable_job_ids( int $user_id, bool $manager, array $statuses ): array {
		global $wpdb;
		$jobs = self::table( 'opimop_jobs' );
		$in   = self::in_list( $statuses );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$jobs} WHERE ( owner_id = %d OR owner_id = %d ) AND status IN ({$in}) ORDER BY id", $user_id, $manager ? 0 : $user_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and escaped status list.
	}

	/**
	 * Jobs outside bulk runs that a user's runner works on (own, plus
	 * unowned for managers) and that may belong to its current batch
	 * (Progress): the claimable ones first, then finished and paused ones
	 * changed since `$since`, last changed first.
	 *
	 * @param int    $user_id User ID.
	 * @param bool   $manager Whether unowned jobs count.
	 * @param string $since   UTC time the finished and paused jobs changed at or after.
	 * @param int    $limit   Most jobs.
	 * @return array<int, array{id: string, type: string, status: string, created_at: string, updated_at: string}>
	 */
	public static function recent_jobs( int $user_id, bool $manager, string $since, int $limit ): array {
		global $wpdb;
		$claimable = self::in_list( self::JOB_CLAIMABLE );
		$jobs      = self::table( 'opimop_jobs' );
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type, status, created_at, updated_at FROM {$jobs} WHERE ( owner_id = %d OR owner_id = %d ) AND run_id = 0 AND ( status IN ({$claimable}) OR ( status IN ('done','paused') AND updated_at >= %s ) ) ORDER BY status IN ({$claimable}) DESC, updated_at DESC, id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and escaped status list.
				$user_id,
				$manager ? 0 : $user_id,
				$since,
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * Files of some jobs, and how many of them are settled.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @return array{total: int, finished: int}
	 */
	public static function file_counts( array $job_ids ): array {
		global $wpdb;
		if ( ! $job_ids ) {
			return array(
				'total'    => 0,
				'finished' => 0,
			);
		}
		$items = self::table( 'opimop_job_items' );
		$ids   = implode( ',', array_map( 'intval', $job_ids ) );
		$row   = (array) $wpdb->get_row( "SELECT COUNT(*) AS total, SUM( status <> 'queued' ) AS finished FROM {$items} WHERE job_id IN ({$ids})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and integer IDs.
		return array(
			'total'    => (int) ( $row['total'] ?? 0 ),
			'finished' => (int) ( $row['finished'] ?? 0 ),
		);
	}

	/**
	 * One job with its item counts, as list_jobs() returns them.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed>|null
	 */
	public static function job_with_counts( int $job_id ): ?array {
		global $wpdb;
		$jobs = self::table( 'opimop_jobs' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$jobs} WHERE id = %d", $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		return self::with_counts( $rows )[0] ?? null;
	}

	/**
	 * Decodes job rows and adds `counts` (item status => count, plus `leased`).
	 *
	 * @param array<int, array<string, mixed>> $rows Job rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function with_counts( array $rows ): array {
		global $wpdb;
		$items = self::table( 'opimop_job_items' );
		if ( ! $rows ) {
			return array();
		}
		$ids    = implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) );
		$counts = array();
		$query  = $wpdb->prepare( "SELECT job_id, status, COUNT(*) AS n, SUM( lease_token <> '' AND lease_expires >= %s ) AS leased FROM {$items} WHERE job_id IN ({$ids}) GROUP BY job_id, status", self::now() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and integer IDs.
		foreach ( $wpdb->get_results( $query, ARRAY_A ) as $count ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
			$job_id                                = (int) $count['job_id'];
			$counts[ $job_id ][ $count['status'] ] = (int) $count['n'];
			if ( 'queued' === $count['status'] ) {
				$counts[ $job_id ]['leased'] = (int) $count['leased'];
			}
		}
		return array_map(
			static function ( array $row ) use ( $counts ): array {
				$row['options'] = json_decode( (string) $row['options'], true ) ?? array();
				$row            = self::ints( $row, array( 'id', 'priority', 'owner_id', 'attachment_id', 'taken_over_from', 'run_id' ) );
				$row['counts']  = $counts[ $row['id'] ] ?? array();
				return $row;
			},
			$rows
		);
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
		return self::transition( $job_id, self::JOB_ACTIVE, $status );
	}

	/**
	 * Marks a job's unfinished items cancelled.
	 *
	 * @param int $job_id Job ID.
	 */
	public static function cancel_items( int $job_id ): void {
		global $wpdb;
		$table = self::table( 'opimop_job_items' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'cancelled', updated_at = %s WHERE job_id = %d AND status = 'queued'", self::now(), $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}

	/**
	 * SQL condition on job alias `j`: the job is in no bulk run, or in a
	 * running one with the same owner. Pausing, cancelling or taking over a
	 * run so stops its jobs for the old owner at once, even those whose own
	 * status or owner couldn't be changed yet.
	 */
	private static function run_allows_claims(): string {
		$runs = self::table( 'opimop_bulk_runs' );
		return "( j.run_id = 0 OR EXISTS ( SELECT 1 FROM {$runs} r WHERE r.id = j.run_id AND r.status = 'running' AND r.owner_id = j.owner_id ) )";
	}

	/**
	 * A status list for SQL `IN (...)`: quoted and escaped.
	 *
	 * @param string[] $statuses Statuses.
	 */
	private static function in_list( array $statuses ): string {
		return "'" . implode( "','", array_map( 'esc_sql', $statuses ) ) . "'";
	}

	/**
	 * Active jobs a user's runner works on (own, plus unowned for
	 * managers), by status.
	 *
	 * @param int  $user_id User ID.
	 * @param bool $manager Whether unowned jobs count.
	 * @return array<string, int> Status => jobs.
	 */
	public static function active_counts( int $user_id, bool $manager ): array {
		global $wpdb;
		$active = self::in_list( self::JOB_ACTIVE );
		$jobs   = self::table( 'opimop_jobs' );
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT status, COUNT(*) AS n FROM {$jobs} WHERE ( owner_id = %d OR owner_id = %d ) AND status IN ({$active}) GROUP BY status", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and escaped status list.
				$user_id,
				$manager ? 0 : $user_id
			),
			ARRAY_A
		);
		return array_map( 'intval', array_column( (array) $rows, 'n', 'status' ) );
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
	 *
	 * @param int $offset Seconds to add.
	 */
	public static function now( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/**
	 * Decodes an item row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function decode_item( array $row ): array {
		$row['result'] = null === $row['result'] ? null : json_decode( (string) $row['result'], true );
		return self::ints( $row, array( 'id', 'job_id', 'attachment_id', 'attempts', 'lease_owner', 'width', 'height' ) );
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
