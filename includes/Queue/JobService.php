<?php
/**
 * Job lifecycle.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Queue;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\Disk;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\Support;
use OpenOptimizer\Replace\Replacer;
use OpenOptimizer\Settings\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Starts single-item jobs, records item results, and finishes jobs (log
 * row, cache purge hook). In stage 3 the page that starts a job runs it;
 * stage 4's queue runner builds on the same calls.
 */
final class JobService {

	/** Failures that another attempt can't fix, so they aren't retried. */
	private const FINAL_REASONS = array( 'missing', 'backup-missing', 'browser-unsupported', 'upload-too-large' );

	/**
	 * Worker options from the current settings (the stage 2 worker contract).
	 *
	 * @param bool $png_lossy Use lossy PNG for this run (S12).
	 * @return array<string, mixed>
	 */
	public static function worker_options( bool $png_lossy = false ): array {
		$s = Settings::get();
		return array(
			'quality'  => array(
				'jpeg'      => (int) $s['quality']['jpeg'],
				'webp'      => (int) $s['quality']['webp'],
				'png_lossy' => (int) $s['quality']['png_lossy'],
			),
			'pngLossy' => $png_lossy,
			'metadata' => array(
				'mode'     => (string) $s['metadata']['mode'],
				'keepIcc'  => (bool) $s['metadata']['keep_icc'],
				'embedded' => array_values( (array) $s['metadata']['embedded'] ),
			),
			'limits'   => array(
				'maxBytes'      => (int) $s['limits']['max_bytes'],
				'maxMegapixels' => (int) $s['limits']['max_megapixels'],
			),
		);
	}

	/**
	 * Starts a manual job for one attachment.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param int  $user_id       Owner.
	 * @param bool $png_lossy     Use lossy PNG.
	 * @return array<string, mixed>|WP_Error Job with its items, or an error.
	 */
	public static function start( int $attachment_id, int $user_id, bool $png_lossy = false ) {
		if ( ! Support::is_supported( $attachment_id ) ) {
			return new WP_Error( 'open_optimizer_unsupported', __( 'This file type cannot be optimized.', 'open-optimizer' ), array( 'status' => 400 ) );
		}
		// The busy check and the insert must not interleave with another start.
		return Lock::with( $attachment_id, static fn() => self::create_job( $attachment_id, $user_id, $png_lossy ) );
	}

	/**
	 * Creates the job; runs under the attachment's lock.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param int  $user_id       Owner.
	 * @param bool $png_lossy     Use lossy PNG.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function create_job( int $attachment_id, int $user_id, bool $png_lossy ) {
		$active = JobRepository::active_job_for( $attachment_id );
		if ( $active ) {
			$owner = get_userdata( $active['owner_id'] );
			return new WP_Error(
				'open_optimizer_busy',
				sprintf(
					/* translators: %s: user display name. */
					__( 'This image is already being optimized by %s.', 'open-optimizer' ),
					$owner ? $owner->display_name : __( 'another user', 'open-optimizer' )
				),
				array(
					'status' => 409,
					'job_id' => $active['id'],
				)
			);
		}

		$files = array_values( array_filter( FileSet::for_attachment( $attachment_id ), static fn( $f ): bool => $f['eligible'] ) );
		if ( ! $files ) {
			return new WP_Error( 'open_optimizer_nothing_to_do', __( 'None of this image\'s files can be optimized.', 'open-optimizer' ), array( 'status' => 400 ) );
		}

		$job_id = JobRepository::create( 'manual', 2, $user_id, self::worker_options( $png_lossy ), $attachment_id, $files );
		if ( ! $job_id ) {
			return new WP_Error( 'open_optimizer_db_error', __( 'The optimization could not be saved. Try again.', 'open-optimizer' ), array( 'status' => 500 ) );
		}
		State::set_last_job( $attachment_id, $job_id );

		/**
		 * Fires after a job was created.
		 *
		 * @param int $job_id Job ID.
		 */
		do_action( 'open_optimizer_job_created', $job_id );

		return self::describe( $job_id );
	}

	/**
	 * A job and its items, as returned to the browser.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed>
	 */
	public static function describe( int $job_id ): array {
		$job          = (array) JobRepository::job( $job_id );
		$job['items'] = array_map(
			static fn( array $item ): array => array(
				'id'         => $item['id'],
				'fileKey'    => $item['file_key'],
				'status'     => $item['status'],
				'attempts'   => $item['attempts'],
				'leaseToken' => $item['lease_token'],
				'result'     => $item['result'],
			),
			JobRepository::items( $job_id )
		);
		// Results over this can't be uploaded, so the browser doesn't try.
		$job['maxUploadBytes'] = (int) wp_max_upload_size();
		return $job;
	}

	/**
	 * Checks that the current user may work on an item now.
	 *
	 * @param array<string, mixed> $item  Job item.
	 * @param string|null          $token Lease token, or null when not needed (reading the source).
	 * @return WP_Error|null Error, or null when allowed.
	 */
	public static function authorize( array $item, ?string $token ): ?WP_Error {
		$job = JobRepository::job( (int) $item['job_id'] );
		if ( ! $job || ! in_array( $job['status'], JobRepository::JOB_ACTIVE, true ) || 'queued' !== $item['status'] ) {
			return new WP_Error( 'open_optimizer_not_active', __( 'This item is no longer being processed.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		if ( get_current_user_id() !== $item['lease_owner'] && ! current_user_can( Capabilities::MANAGE ) ) {
			return new WP_Error( 'open_optimizer_not_owner', __( 'This item belongs to another user\'s job.', 'open-optimizer' ), array( 'status' => 403 ) );
		}
		if ( null !== $token && ! hash_equals( (string) $item['lease_token'], $token ) ) {
			return new WP_Error( 'open_optimizer_bad_lease', __( 'The item\'s lease token does not match.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Records a worker result for an item, replacing the file when it was
	 * optimized. A failed item is queued again once.
	 *
	 * @param array<string, mixed> $item   Job item (already authorized).
	 * @param array<string, mixed> $report Worker result, without the bytes.
	 * @param string|null          $upload Path of the optimized file, if any.
	 * @return array<string, mixed>|WP_Error The item's result, or 409 when the item closed meanwhile.
	 */
	public static function record( array $item, array $report, ?string $upload ) {
		// A cancel must not slip in between the active check and the file write.
		return Lock::with(
			(int) $item['attachment_id'],
			static function () use ( $item, $report, $upload ) {
				$item = (array) JobRepository::item( (int) $item['id'] );
				$job  = JobRepository::job( (int) $item['job_id'] );
				if ( ! $job || ! in_array( $job['status'], JobRepository::JOB_ACTIVE, true ) || 'queued' !== $item['status'] ) {
					return new WP_Error( 'open_optimizer_not_active', __( 'This item is no longer being processed.', 'open-optimizer' ), array( 'status' => 409 ) );
				}
				return self::record_locked( $item, $job, $report, $upload );
			}
		);
	}

	/**
	 * Records a result; runs under the attachment's lock.
	 *
	 * @param array<string, mixed> $item   Fresh item row.
	 * @param array<string, mixed> $job    Its active job.
	 * @param array<string, mixed> $report Worker result.
	 * @param string|null          $upload Optimized file, if any.
	 * @return array<string, mixed>
	 */
	private static function record_locked( array $item, array $job, array $report, ?string $upload ): array {
		$result = self::clean_report( $report );

		if ( 'optimized' === $result['outcome'] ) {
			$outcome = $upload
				? Replacer::accept( $item, $upload, md5( (string) wp_json_encode( $job['options'] ) ) )
				: array(
					'status' => 'failed',
					'reason' => 'missing-file',
				);
		} else {
			$outcome = array(
				'status' => $result['outcome'],
				'reason' => $result['reason'],
			);
		}
		$result = array_merge( $result, $outcome );

		$retry = 'failed' === $outcome['status'] && 'failed' === $result['outcome']
			&& $item['attempts'] < 1 && ! in_array( $result['reason'], self::FINAL_REASONS, true );
		if ( $retry ) {
			// Retry once: the item stays queued for the runner.
			JobRepository::update_item(
				(int) $item['id'],
				array(
					'attempts' => $item['attempts'] + 1,
					'result'   => $result,
				)
			);
			return array( 'status' => 'queued' ) + $result;
		}

		JobRepository::update_item(
			(int) $item['id'],
			array(
				'status'   => $outcome['status'],
				'attempts' => $item['attempts'] + ( 'failed' === $outcome['status'] ? 1 : 0 ),
				'result'   => $result,
			)
		);

		$action = 'done' === $outcome['status'] ? 'optimized' : $outcome['status'];
		/**
		 * Fires after an item finished: open_optimizer_item_optimized,
		 * open_optimizer_item_skipped or open_optimizer_item_failed.
		 *
		 * @param int                  $attachment_id Attachment ID.
		 * @param string               $file_key      File key.
		 * @param array<string, mixed> $result        Item result.
		 */
		do_action( "open_optimizer_item_{$action}", (int) $item['attachment_id'], (string) $item['file_key'], $result );

		self::maybe_complete( (int) $item['job_id'] );
		return $result;
	}

	/**
	 * Cancels a job's remaining items and finishes it.
	 *
	 * @param int $job_id Job ID.
	 * @return WP_Error|null Error when the attachment's lock wasn't acquired.
	 */
	public static function cancel( int $job_id ): ?WP_Error {
		$items = JobRepository::items( $job_id );
		if ( ! $items ) {
			return null;
		}
		$done = Lock::with(
			(int) $items[0]['attachment_id'],
			static function () use ( $job_id ): bool {
				$job = JobRepository::job( $job_id );
				if ( $job && in_array( $job['status'], JobRepository::JOB_ACTIVE, true ) ) {
					JobRepository::cancel_items( $job_id );
					self::finish( $job_id, 'cancelled' );
				}
				return true;
			}
		);
		return is_wp_error( $done ) ? $done : null;
	}

	/**
	 * Finishes a job once no item is queued.
	 *
	 * @param int $job_id Job ID.
	 */
	private static function maybe_complete( int $job_id ): void {
		foreach ( JobRepository::items( $job_id ) as $item ) {
			if ( 'queued' === $item['status'] ) {
				return;
			}
		}
		self::finish( $job_id, 'done' );
	}

	/**
	 * Sets the final status, logs the job and announces changed files.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $status done or cancelled.
	 */
	private static function finish( int $job_id, string $status ): void {
		if ( ! JobRepository::finish_job( $job_id, $status ) ) {
			return; // Another request finished it.
		}
		$job   = (array) JobRepository::job( $job_id );
		$items = JobRepository::items( $job_id );
		Logger::log_job( $job, $items );

		$changed = array();
		foreach ( $items as $item ) {
			if ( 'done' === $item['status'] ) {
				$changed[ $item['attachment_id'] ][] = $item['file_key'];
			}
		}
		foreach ( $changed as $attachment_id => $keys ) {
			Disk::purge_cache( (int) $attachment_id, $keys );
		}

		/**
		 * Fires when a job finished or was cancelled.
		 *
		 * @param int    $job_id Job ID.
		 * @param string $status done or cancelled.
		 */
		do_action( 'open_optimizer_job_completed', $job_id, $status );
	}

	/**
	 * Keeps the known fields of a worker report, sanitized.
	 *
	 * @param array<string, mixed> $report Worker result.
	 * @return array<string, mixed>
	 */
	private static function clean_report( array $report ): array {
		$strings  = static fn( $values ): array => array_values( array_map( 'sanitize_text_field', array_filter( is_array( $values ) ? $values : array(), 'is_scalar' ) ) );
		$outcome  = in_array( $report['outcome'] ?? '', array( 'optimized', 'skipped', 'failed' ), true ) ? $report['outcome'] : 'failed';
		$metadata = is_array( $report['metadata'] ?? null ) ? $report['metadata'] : array();
		return array(
			'outcome'    => $outcome,
			'reason'     => sanitize_key( (string) ( $report['reason'] ?? '' ) ),
			'detail'     => sanitize_text_field( (string) ( $report['detail'] ?? '' ) ),
			'elapsed_ms' => max( 0, (int) ( $report['elapsedMs'] ?? 0 ) ),
			'metadata'   => array(
				'kept'         => $strings( $metadata['kept'] ?? array() ),
				'dropped'      => $strings( $metadata['dropped'] ?? array() ),
				'unretainable' => $strings( $metadata['unretainable'] ?? array() ),
				'notes'        => $strings( $metadata['notes'] ?? array() ),
			),
			'notes'      => $strings( $report['notes'] ?? array() ),
		);
	}
}
