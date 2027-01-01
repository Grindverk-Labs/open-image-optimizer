<?php
/**
 * Bulk runs and their images.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Bulk;

use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\Support;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Queue\JobRepository;
use WP_Query;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Plugin tables; queue state changes on every request.

/**
 * Reads and writes `opimop_bulk_runs` and `opimop_bulk_items`. A run lists its images
 * (one row each); an image becomes an ordinary job only when the run is
 * advanced (BulkService).
 *
 * Run statuses: running ⇄ paused → done | cancelled.
 * Image statuses: waiting → preparing → queued (has a job) → done | skipped | cancelled.
 */
final class BulkRepository {

	/** Unfinished runs; at most one per site. */
	public const RUN_ACTIVE = array( 'running', 'paused' );

	/** Rows per INSERT when listing a run's images. */
	private const CHUNK = 500;

	/**
	 * Every supported image in the library, oldest first.
	 *
	 * @return int[] Attachment IDs.
	 */
	public static function all_supported_ids(): array {
		$query = self::supported_query(
			array(
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		return $query ? array_values( array_diff( array_map( 'intval', $query->posts ), self::made_from_originals() ) ) : array();
	}

	/**
	 * How many supported images the library has (the "all" estimate).
	 */
	public static function supported_count(): int {
		$query = self::supported_query( array( 'posts_per_page' => 1 ) );
		return $query ? max( 0, (int) $query->found_posts - count( self::made_from_originals() ) ) : 0;
	}

	/**
	 * The images with PNG files optimized with lossy compression that a run
	 * without it would make lossless again: those a job would take, with
	 * their original. Files aren't hashed, as a job does: that reads all of
	 * them, so a changed file is told by its size.
	 *
	 * @return array<int, int> Attachment ID => number of files.
	 */
	public static function lossy_png_files(): array {
		global $wpdb;
		// As State stores `encoding`, so only these images are read.
		$encoding = substr(
			maybe_serialize(
				array(
					'mime'  => 'image/png',
					'lossy' => true,
				)
			),
			strlen( 'a:2:{' ),
			-1
		);
		$ids      = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s ORDER BY post_id", State::META, '%' . $wpdb->esc_like( $encoding ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found    = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			_prime_post_caches( $chunk, false, true );
			foreach ( $chunk as $id ) {
				if ( ! Support::is_supported( $id ) ) {
					continue;
				}
				$count = 0;
				foreach ( array_intersect_key( State::get( $id )['files'], State::originals( $id ) ) as $key => $record ) {
					if ( 'image/png' !== ( $record['encoding']['mime'] ?? '' ) || empty( $record['encoding']['lossy'] ) ) {
						continue;
					}
					$file = FileSet::file( $id, (string) $key, false );
					if ( $file && $file['eligible'] && (int) ( $record['optimized_bytes'] ?? 0 ) === $file['bytes'] && is_file( OriginalStore::path( (string) $key ) ) ) {
						++$count;
					}
				}
				if ( $count ) {
					$found[ $id ] = $count;
				}
			}
		}
		return $found;
	}

	/**
	 * Images in a supported format that Support::is_supported refuses: made
	 * from an original (an uploads scanner imported it). Only images
	 * whose file path names the originals folder are checked; the database
	 * match ignores case and position, so is_supported decides.
	 *
	 * @return int[] Attachment IDs.
	 */
	private static function made_from_originals(): array {
		$folder = FileSet::key_for( OriginalStore::dir() );
		if ( null === $folder ) {
			return array();
		}
		$query = self::supported_query(
			array(
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only the run's start and the estimate.
				'meta_query'     => array(
					array(
						'key'     => '_wp_attached_file',
						'value'   => $folder . '/',
						'compare' => 'LIKE',
					),
				),
			)
		);
		if ( ! $query ) {
			return array();
		}
		return array_values( array_filter( array_map( 'intval', $query->posts ), static fn( int $id ): bool => ! Support::is_supported( $id ) ) );
	}

	/**
	 * Queries attachments in a supported format, oldest first.
	 *
	 * @param array<string, mixed> $args Paging and extra arguments.
	 * @return WP_Query|null Null when no format is supported.
	 */
	private static function supported_query( array $args ): ?WP_Query {
		$mimes = Support::mime_types();
		if ( ! $mimes ) {
			// An empty list would match every type.
			return null;
		}
		return new WP_Query(
			$args + array(
				'post_type'              => 'attachment',
				// Every status: 'any' would leave out trashed images.
				'post_status'            => array_keys( get_post_stati() ),
				'post_mime_type'         => $mimes,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Bulk runs must list every attachment regardless of language or folder filters.
				'cache_results'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
	}

	/**
	 * Creates a run and lists its images. The run stays `starting`, which
	 * nothing else sees, until every image is listed; if listing fails, the
	 * run is deleted.
	 *
	 * @param int                  $owner_id       Administrator who started it.
	 * @param string               $scope          all or selected.
	 * @param array<string, mixed> $options        { regenerate, pngLossy }.
	 * @param int[]                $attachment_ids Distinct images, in processing order.
	 * @return int Run ID, or 0 when it couldn't be saved.
	 */
	public static function create_run( int $owner_id, string $scope, array $options, array $attachment_ids ): int {
		global $wpdb;
		$now     = JobRepository::now();
		$created = $wpdb->insert(
			self::table( 'opimop_bulk_runs' ),
			array(
				'owner_id'   => $owner_id,
				'status'     => 'starting',
				'scope'      => $scope,
				'options'    => (string) wp_json_encode( $options ),
				'total'      => count( $attachment_ids ),
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$run_id  = $created ? (int) $wpdb->insert_id : 0;
		if ( ! $run_id ) {
			return 0;
		}
		$table = self::table( 'opimop_bulk_items' );
		foreach ( array_chunk( $attachment_ids, self::CHUNK ) as $chunk ) {
			$rows = array();
			$args = array();
			foreach ( $chunk as $attachment_id ) {
				$rows[] = '(%d, %d, %s)';
				array_push( $args, $run_id, (int) $attachment_id, $now );
			}
			$values = implode( ', ', $rows );
			if ( false === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (run_id, attachment_id, updated_at) VALUES {$values}", $args ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name and one placeholder group per row.
				self::delete_run( $run_id );
				return 0;
			}
		}
		if ( ! self::transition_run( $run_id, array( 'starting' ), 'running' ) ) {
			self::delete_run( $run_id );
			return 0;
		}
		return $run_id;
	}

	/**
	 * Deletes a run that couldn't be started, with its images.
	 *
	 * @param int $run_id Run ID.
	 */
	private static function delete_run( int $run_id ): void {
		global $wpdb;
		$wpdb->delete( self::table( 'opimop_bulk_items' ), array( 'run_id' => $run_id ) );
		$wpdb->delete( self::table( 'opimop_bulk_runs' ), array( 'id' => $run_id ) );
	}

	/**
	 * A run row, with options decoded.
	 *
	 * @param int $run_id Run ID.
	 * @return array<string, mixed>|null
	 */
	public static function run( int $run_id ): ?array {
		global $wpdb;
		$table = self::table( 'opimop_bulk_runs' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $run_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		return $row ? self::decode_run( $row ) : null;
	}

	/**
	 * The site's unfinished run, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function active_run(): ?array {
		global $wpdb;
		$table = self::table( 'opimop_bulk_runs' );
		$row   = $wpdb->get_row( "SELECT * FROM {$table} WHERE status IN ('running','paused') ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		return $row ? self::decode_run( $row ) : null;
	}

	/**
	 * The most recently finished run, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function last_finished(): ?array {
		global $wpdb;
		$table = self::table( 'opimop_bulk_runs' );
		$row   = $wpdb->get_row( "SELECT * FROM {$table} WHERE status IN ('done','cancelled') ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		return $row ? self::decode_run( $row ) : null;
	}

	/**
	 * Moves a run from one of `$from` to `$to`; a final status also stamps
	 * `finished_at`.
	 *
	 * @param int      $run_id Run ID.
	 * @param string[] $from   Allowed current statuses.
	 * @param string   $to     New status.
	 * @return bool Whether this call changed it.
	 */
	public static function transition_run( int $run_id, array $from, string $to ): bool {
		global $wpdb;
		if ( ! $from ) {
			return false;
		}
		$table        = self::table( 'opimop_bulk_runs' );
		$placeholders = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		$now          = JobRepository::now();
		$finished     = in_array( $to, array( 'done', 'cancelled' ), true ) ? $now : null;
		$args         = array_merge( array( $to, $now, null === $finished ? 0 : 1, $now, $run_id ), array_values( $from ) );
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, updated_at = %s, finished_at = IF( %d = 1, %s, finished_at ) WHERE id = %d AND status IN ({$placeholders})", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table name and one %s placeholder per status.
	}

	/**
	 * Gives a run to another administrator.
	 *
	 * @param int $run_id  Run ID.
	 * @param int $user_id New owner.
	 */
	public static function reassign_run( int $run_id, int $user_id ): void {
		global $wpdb;
		$table = self::table( 'opimop_bulk_runs' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET taken_over_from = owner_id, owner_id = %d, updated_at = %s WHERE id = %d", $user_id, JobRepository::now(), $run_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}

	/**
	 * Finishes a queued image and adds its file counts to its run, in one
	 * statement, so whoever sees the image final also sees its counts.
	 *
	 * @param array<string, mixed> $item    Image row (status queued).
	 * @param string               $status  done, skipped, failed or cancelled.
	 * @param int                  $done    Files replaced.
	 * @param int                  $skipped Files skipped.
	 * @param int                  $failed  Files failed.
	 * @param int                  $saved   Bytes saved on the files replaced.
	 * @param int                  $versions  Versions in other formats made.
	 * @param int                  $source  Size of the files replaced before.
	 * @param int                  $versions_saved Bytes the versions save against the files they stand in for.
	 * @return bool Whether this call finished it.
	 */
	public static function finish_item( array $item, string $status, int $done, int $skipped, int $failed, int $saved, int $versions = 0, int $source = 0, int $versions_saved = 0 ): bool {
		global $wpdb;
		$items = self::table( 'opimop_bulk_items' );
		$runs  = self::table( 'opimop_bulk_runs' );
		$now   = JobRepository::now();
		return 0 < (int) $wpdb->query( $wpdb->prepare( "UPDATE {$items} b JOIN {$runs} r ON r.id = b.run_id SET b.status = %s, b.updated_at = %s, r.files_done = r.files_done + %d, r.files_skipped = r.files_skipped + %d, r.files_failed = r.files_failed + %d, r.bytes_saved = r.bytes_saved + %d, r.source_bytes = r.source_bytes + %d, r.versions_made = r.versions_made + %d, r.versions_saved = r.versions_saved + %d, r.updated_at = %s WHERE b.id = %d AND b.status = 'queued'", $status, $now, $done, $skipped, $failed, $saved, $source, $versions, $versions_saved, $now, $item['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names.
	}

	/**
	 * A run's next images with a status, in order.
	 *
	 * @param int    $run_id Run ID.
	 * @param string $status waiting or preparing.
	 * @param int    $limit  Most rows.
	 * @return array<int, array<string, mixed>>
	 */
	public static function items_with_status( int $run_id, string $status, int $limit ): array {
		global $wpdb;
		$table = self::table( 'opimop_bulk_items' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE run_id = %d AND status = %s ORDER BY id LIMIT %d", $run_id, $status, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		return array_map( array( self::class, 'decode_item' ), (array) $rows );
	}

	/**
	 * Moves an image from one status to another, only if it still has the
	 * first one (so two requests can't both take it).
	 *
	 * @param int                  $item_id Image row ID.
	 * @param string               $from    Expected status.
	 * @param array<string, mixed> $fields  Columns to set (status, job_id, reason).
	 * @return bool Whether this call changed it.
	 */
	public static function update_item( int $item_id, string $from, array $fields ): bool {
		global $wpdb;
		$fields['updated_at'] = JobRepository::now();
		return 1 === (int) $wpdb->update(
			self::table( 'opimop_bulk_items' ),
			$fields,
			array(
				'id'     => $item_id,
				'status' => $from,
			)
		);
	}

	/**
	 * The image a job was made for.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed>|null
	 */
	public static function item_for_job( int $job_id ): ?array {
		global $wpdb;
		$table = self::table( 'opimop_bulk_items' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE job_id = %d LIMIT 1", $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		return $row ? self::decode_item( $row ) : null;
	}

	/**
	 * Images of unfinished runs that wait for an attachment (not yet jobs).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function waiting_for_attachment( int $attachment_id ): array {
		global $wpdb;
		$items = self::table( 'opimop_bulk_items' );
		$runs  = self::table( 'opimop_bulk_runs' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT b.* FROM {$items} b JOIN {$runs} r ON r.id = b.run_id WHERE b.attachment_id = %d AND b.status IN ('waiting','preparing') AND r.status IN ('running','paused')", $attachment_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names.
		return array_map( array( self::class, 'decode_item' ), (array) $rows );
	}

	/**
	 * Marks a run's images that have no job yet as cancelled.
	 *
	 * @param int $run_id Run ID.
	 */
	public static function cancel_waiting( int $run_id ): void {
		global $wpdb;
		$table = self::table( 'opimop_bulk_items' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'cancelled', updated_at = %s WHERE run_id = %d AND status IN ('waiting','preparing')", JobRepository::now(), $run_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}

	/**
	 * A run's images by status.
	 *
	 * @param int $run_id Run ID.
	 * @return array<string, int> Status => images (every status present).
	 */
	public static function counts( int $run_id ): array {
		global $wpdb;
		$table  = self::table( 'opimop_bulk_items' );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$table} WHERE run_id = %d GROUP BY status", $run_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		$counts = array_fill_keys( array( 'waiting', 'preparing', 'queued', 'done', 'skipped', 'failed', 'cancelled' ), 0 );
		foreach ( (array) $rows as $row ) {
			$counts[ $row['status'] ] = (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * A run's jobs that haven't finished.
	 *
	 * @param int $run_id Run ID.
	 * @return int[] Job IDs.
	 */
	public static function active_job_ids( int $run_id ): array {
		global $wpdb;
		$jobs         = JobRepository::table( 'opimop_jobs' );
		$placeholders = implode( ',', array_fill( 0, count( JobRepository::JOB_ACTIVE ), '%s' ) );
		$args         = array_merge( array( $run_id ), JobRepository::JOB_ACTIVE );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$jobs} WHERE run_id = %d AND status IN ({$placeholders}) ORDER BY id", $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name and one %s placeholder per status.
	}

	/**
	 * Full table name for the current site.
	 *
	 * @param string $name Table name without prefix.
	 */
	private static function table( string $name ): string {
		return JobRepository::table( $name );
	}

	/**
	 * Decodes a run row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function decode_run( array $row ): array {
		$options        = json_decode( (string) $row['options'], true );
		$row['options'] = array(
			'regenerate' => ! empty( $options['regenerate'] ),
			'pngLossy'   => ! empty( $options['pngLossy'] ),
		);
		foreach ( array( 'id', 'owner_id', 'taken_over_from', 'total', 'files_done', 'files_skipped', 'files_failed', 'bytes_saved', 'source_bytes', 'versions_made', 'versions_saved' ) as $column ) {
			$row[ $column ] = (int) $row[ $column ];
		}
		return $row;
	}

	/**
	 * Decodes an image row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function decode_item( array $row ): array {
		foreach ( array( 'id', 'run_id', 'attachment_id', 'job_id' ) as $column ) {
			$row[ $column ] = (int) $row[ $column ];
		}
		return $row;
	}
}
