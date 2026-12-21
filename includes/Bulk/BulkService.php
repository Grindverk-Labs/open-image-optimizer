<?php
/**
 * Bulk runs: start, advance, pause, resume, cancel, take over.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Bulk;

use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\FilePolicy;
use OpenOptimizer\Media\SharedFiles;
use OpenOptimizer\Media\Support;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\Lock;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A bulk run optimizes many images at priority 3. Starting one only lists
 * its images; the owner's runner then asks the server to advance it, which
 * turns the next few images into ordinary per-attachment jobs (generating
 * missing sizes first when asked). Jobs are made just in time because
 * building one hashes every file, which for a whole library would take
 * minutes, and so that each job sees the files as they are by then.
 */
final class BulkService {

	/** Most images one advance prepares. */
	public const MAX_PER_ADVANCE = 25;

	/** Error codes from JobService::start that settle an image => its reason. */
	private const SKIP_REASONS = array(
		'open_optimizer_busy'              => 'busy',
		'open_optimizer_nothing_to_do'     => 'nothing-to-do',
		'open_optimizer_unsupported'       => 'unsupported-format',
		'open_optimizer_shared'            => 'shared',
		'open_optimizer_rename_conflict'   => 'rename-conflict',
		'open_optimizer_original_conflict' => 'original-conflict',
		'open_optimizer_webp_record_error' => 'version-record-failed',
	);

	/**
	 * Hooks job completion and media deletion.
	 */
	public static function register(): void {
		add_action( 'open_optimizer_job_completed', array( self::class, 'on_job_completed' ), 10, 2 );
		add_action( 'delete_attachment', array( self::class, 'on_delete_attachment' ) );
	}

	/**
	 * Starts a run, unless one is already active.
	 *
	 * @param int                  $user_id Administrator starting it.
	 * @param string               $scope   all or selected.
	 * @param int[]                $ids     Selected attachments (scope selected).
	 * @param array<string, mixed> $options { regenerate, pngLossy }.
	 * @return array<string, mixed>|WP_Error The run, or an error.
	 */
	public static function start( int $user_id, string $scope, array $ids, array $options ) {
		$options = array(
			'regenerate' => ! empty( $options['regenerate'] ),
			'pngLossy'   => ! empty( $options['pngLossy'] ),
		);
		if ( 'all' === $scope ) {
			/**
			 * Filters the images a bulk run over the whole library includes.
			 *
			 * @param int[]                $ids     Supported attachment IDs, oldest first.
			 * @param array<string, mixed> $options Run options.
			 */
			$ids = (array) apply_filters( 'open_optimizer_bulk_attachment_ids', BulkRepository::all_supported_ids(), $options );
		} else {
			$scope = 'selected';
			$ids   = array_filter( $ids, array( Support::class, 'is_supported' ) );
		}
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return new WP_Error( 'open_optimizer_bulk_empty', __( 'There are no supported images to optimize.', 'open-optimizer' ), array( 'status' => 400 ) );
		}

		$run_id = Lock::with_key(
			'bulk-start',
			static function () use ( $user_id, $scope, $options, $ids ) {
				$active = BulkRepository::active_run();
				if ( $active ) {
					return new WP_Error(
						'open_optimizer_bulk_active',
						__( 'A bulk optimization is already running. Pause or cancel it before starting another.', 'open-optimizer' ),
						array(
							'status' => 409,
							'run_id' => $active['id'],
						)
					);
				}
				return BulkRepository::create_run( $user_id, $scope, $options, $ids );
			}
		);
		if ( $run_id instanceof WP_Error ) {
			return $run_id;
		}
		if ( ! $run_id ) {
			return new WP_Error( 'open_optimizer_db_error', __( 'The bulk optimization could not be saved. Try again.', 'open-optimizer' ), array( 'status' => 500 ) );
		}

		/**
		 * Fires after a bulk run was started.
		 *
		 * @param int                  $run_id  Run ID.
		 * @param array<string, mixed> $options { regenerate, pngLossy }.
		 * @param int                  $total   Images in the run.
		 */
		do_action( 'open_optimizer_bulk_started', $run_id, $options, count( $ids ) );
		return (array) BulkRepository::run( $run_id );
	}

	/**
	 * Images waiting in a user's running run (the runner advances it while
	 * this is above zero).
	 *
	 * @param int $user_id User ID.
	 */
	public static function waiting_for( int $user_id ): int {
		$run = BulkRepository::active_run();
		if ( ! $run || 'running' !== $run['status'] || $run['owner_id'] !== $user_id ) {
			return 0;
		}
		$counts = BulkRepository::counts( $run['id'] );
		return $counts['waiting'] + $counts['preparing'];
	}

	/**
	 * Turns the next images of the user's run into jobs, within a time
	 * budget. One advance runs at a time per run.
	 *
	 * @param int $user_id The runner's user.
	 * @return array{prepared: int, waiting: int}|WP_Error
	 */
	public static function advance( int $user_id ) {
		$run = BulkRepository::active_run();
		if ( ! $run || 'running' !== $run['status'] || $run['owner_id'] !== $user_id ) {
			return array(
				'prepared' => 0,
				'waiting'  => 0,
			);
		}
		return Lock::with_key(
			'run-' . $run['id'],
			static function () use ( $run, $user_id ) {
				// Paused or taken over while this request waited for the lock?
				$run = BulkRepository::run( $run['id'] );
				if ( ! $run || 'running' !== $run['status'] || $run['owner_id'] !== $user_id ) {
					return array(
						'prepared' => 0,
						'waiting'  => 0,
					);
				}
				if ( FilePolicy::restore_conflict() ) {
					$counts = BulkRepository::counts( $run['id'] );
					return array(
						'prepared' => 0,
						'waiting'  => $counts['waiting'] + $counts['preparing'],
					);
				}
				// One scan for shared files, not one per image (SharedFiles::batch()).
				return SharedFiles::batch( static fn(): array => self::prepare( $run ) );
			}
		);
	}

	/**
	 * Advances a run; runs under its lock.
	 *
	 * @param array<string, mixed> $run Run row.
	 * @return array{prepared: int, waiting: int}
	 */
	private static function prepare( array $run ): array {
		/**
		 * Filters how long one bulk advance request may spend preparing images.
		 *
		 * @param int $seconds Time budget. Default 8.
		 */
		$deadline = microtime( true ) + max( 1, (int) apply_filters( 'open_optimizer_bulk_advance_seconds', 8 ) );
		$prepared = 0;

		// Images whose preparation died (memory, timeout): go on without generating.
		foreach ( BulkRepository::items_with_status( $run['id'], 'preparing', self::MAX_PER_ADVANCE ) as $item ) {
			if ( FilePolicy::restore_conflict() ) {
				break;
			}
			self::make_job( $run, $item, true );
			++$prepared;
		}
		while ( $prepared < self::MAX_PER_ADVANCE && microtime( true ) < $deadline ) {
			if ( FilePolicy::restore_conflict() ) {
				break;
			}
			$item = BulkRepository::items_with_status( $run['id'], 'waiting', 1 )[0] ?? null;
			if ( ! $item ) {
				break;
			}
			if ( ! BulkRepository::update_item( $item['id'], 'waiting', array( 'status' => 'preparing' ) ) ) {
				continue; // Another request took it.
			}
			$item['status'] = 'preparing';
			self::make_job( $run, $item, false );
			++$prepared;
		}

		self::maybe_finish( $run['id'] );
		$counts = BulkRepository::counts( $run['id'] );
		return array(
			'prepared' => $prepared,
			'waiting'  => $counts['waiting'] + $counts['preparing'],
		);
	}

	/**
	 * Makes the job for one image of a run, or settles the image when there
	 * is nothing to do.
	 *
	 * @param array<string, mixed> $run        Run row.
	 * @param array<string, mixed> $item       Image row (status preparing).
	 * @param bool                 $recovering An earlier preparation of the image died.
	 */
	private static function make_job( array $run, array $item, bool $recovering ): void {
		$attachment_id = $item['attachment_id'];
		if ( $recovering && self::link_existing( $run, $item ) ) {
			return;
		}
		if ( ! get_post( $attachment_id ) ) {
			self::settle_skipped( $run, $item, 'deleted' );
			return;
		}

		// Held from the busy check through job creation, so no other job
		// starts while sizes are made, and a busy image isn't changed.
		$job = Lock::with(
			$attachment_id,
			static function () use ( $run, $attachment_id, $recovering ) {
				$active = JobRepository::active_job_for( $attachment_id );
				if ( $active ) {
					return new WP_Error( 'open_optimizer_busy', '', array( 'job_id' => $active['id'] ) );
				}
				// Before sizes are made: skip unsupported, originals-folder, and shared non-owner attachments.
				$error = FilePolicy::optimize_error( $attachment_id );
				if ( $error ) {
					return $error;
				}
				$skipped = array();
				if ( $run['options']['regenerate'] ) {
					// A previous attempt at generating sizes for this image died: don't retry it.
					$skipped = $recovering ? array( 'size:*' => 'generation-failed' ) : Regenerator::fill_missing( $attachment_id );
				}
				return JobService::start( $attachment_id, $run['owner_id'], $run['options']['pngLossy'], 'bulk', 'queued', $run['id'], $skipped );
			}
		);
		if ( $job instanceof WP_Error ) {
			$reason = self::SKIP_REASONS[ $job->get_error_code() ] ?? null;
			if ( $reason ) {
				self::settle_skipped( $run, $item, $reason, $job->get_error_data()['files'] ?? array() );
			} else {
				// Locked or not saved: try again on a later advance.
				BulkRepository::update_item( $item['id'], 'preparing', array( 'status' => 'waiting' ) );
			}
			return;
		}
		self::link( $item, (int) $job['id'] );
	}

	/**
	 * Links a preparing image to a job the run already made for it: the
	 * request that made the job may have died before linking it.
	 *
	 * @param array<string, mixed> $run  Run row.
	 * @param array<string, mixed> $item Image row (status preparing).
	 * @return bool Whether there was such a job.
	 */
	private static function link_existing( array $run, array $item ): bool {
		$job = JobRepository::job_for_run( $run['id'], $item['attachment_id'] );
		if ( ! $job ) {
			return false;
		}
		self::link( $item, $job['id'] );
		return true;
	}

	/**
	 * Links an image to its job, and settles it when the job has already
	 * finished (only skipped sizes, or it ran before the link was saved).
	 *
	 * @param array<string, mixed> $item   Image row (status preparing).
	 * @param int                  $job_id Job ID.
	 */
	private static function link( array $item, int $job_id ): void {
		BulkRepository::update_item(
			$item['id'],
			'preparing',
			array(
				'status' => 'queued',
				'job_id' => $job_id,
			)
		);
		$status = (string) ( JobRepository::job( $job_id )['status'] ?? '' );
		if ( in_array( $status, array( 'done', 'cancelled' ), true ) ) {
			self::on_job_completed( $job_id, $status );
		}
	}

	/**
	 * Settles an image skipped before it got a job, and logs it with why (a
	 * job would have logged it otherwise), so the run's skipped images are
	 * all in the log.
	 *
	 * @param array<string, mixed> $run    Run row.
	 * @param array<string, mixed> $item   Image row.
	 * @param string               $reason Why, e.g. deleted or nothing-to-do.
	 * @param string[]             $files  File keys needing attention.
	 */
	private static function settle_skipped( array $run, array $item, string $reason, array $files = array() ): void {
		if ( BulkRepository::update_item(
			$item['id'],
			(string) $item['status'],
			array(
				'status' => 'skipped',
				'reason' => $reason,
			)
		) ) {
			Logger::log_bulk_skip( $run, $item['attachment_id'], $reason, $files );
		}
	}

	/**
	 * Settles a run's image when its job finishes (open_optimizer_job_completed),
	 * with the outcome its log record gets: done when a file was optimized,
	 * failed when none was and one failed, skipped otherwise, or cancelled.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $status done or cancelled.
	 */
	public static function on_job_completed( int $job_id, string $status ): void {
		$item = BulkRepository::item_for_job( $job_id );
		if ( ! $item || 'queued' !== $item['status'] ) {
			return;
		}
		$counts         = array_fill_keys( JobRepository::ITEM_FINAL, 0 );
		$saved          = 0;
		$source         = 0;
		$versions       = 0;
		$versions_saved = 0;
		foreach ( JobRepository::items( $job_id ) as $file ) {
			if ( isset( $counts[ $file['status'] ] ) ) {
				++$counts[ $file['status'] ];
			}
			foreach ( (array) ( $file['result']['versions'] ?? array() ) as $version ) {
				if ( 'done' === ( $version['status'] ?? null ) ) {
					++$versions;
					// Against the file browsers would otherwise download.
					$versions_saved += max( 0, (int) ( $version['file_bytes'] ?? 0 ) - (int) ( $version['bytes'] ?? 0 ) );
				}
			}
			if ( 'done' === $file['status'] && is_array( $file['result'] ) ) {
				$before  = (int) ( $file['result']['source_bytes'] ?? 0 );
				$saved  += max( 0, $before - (int) ( $file['result']['optimized_bytes'] ?? 0 ) );
				$source += $before;
			}
		}
		if ( 'done' !== $status ) {
			$final = 'cancelled';
		} elseif ( $counts['done'] ) {
			$final = 'done';
		} else {
			$final = $counts['failed'] ? 'failed' : 'skipped';
		}
		if ( BulkRepository::finish_item( $item, $final, $counts['done'], $counts['skipped'], $counts['failed'], $saved, $versions, $source, $versions_saved ) ) {
			self::maybe_finish( $item['run_id'] );
		}
	}

	/**
	 * Marks a run done once none of its images is open.
	 *
	 * @param int $run_id Run ID.
	 */
	public static function maybe_finish( int $run_id ): void {
		// Cancelling a run finishes its jobs one by one: no counting each time.
		$run = BulkRepository::run( $run_id );
		if ( ! $run || ! in_array( $run['status'], BulkRepository::RUN_ACTIVE, true ) ) {
			return;
		}
		$counts = BulkRepository::counts( $run_id );
		if ( $counts['waiting'] + $counts['preparing'] + $counts['queued'] > 0 ) {
			return;
		}
		if ( BulkRepository::transition_run( $run_id, BulkRepository::RUN_ACTIVE, 'done' ) ) {
			self::finished( $run_id, 'done' );
		}
	}

	/**
	 * Pauses a run: its jobs stop being claimed and it isn't advanced.
	 *
	 * @param int $run_id Run ID.
	 * @return WP_Error|null Error when it isn't running or paused, or some jobs couldn't be paused.
	 */
	public static function pause( int $run_id ): ?WP_Error {
		return self::change(
			$run_id,
			static function ( array $run ) use ( $run_id ): ?WP_Error {
				// Already paused: pause the jobs an earlier attempt missed.
				if ( 'paused' !== $run['status'] && ! BulkRepository::transition_run( $run_id, array( 'running' ), 'paused' ) ) {
					return self::not_changed();
				}
				return self::for_jobs( $run_id, array( JobService::class, 'pause' ) ); // Held or already paused jobs stay as they are.
			}
		);
	}

	/**
	 * Resumes a paused run.
	 *
	 * @param int $run_id Run ID.
	 * @return WP_Error|null Error when it isn't paused or running, or some jobs couldn't be resumed.
	 */
	public static function resume( int $run_id ): ?WP_Error {
		return self::change(
			$run_id,
			static function ( array $run ) use ( $run_id ): ?WP_Error {
				if ( 'running' !== $run['status'] && ! BulkRepository::transition_run( $run_id, array( 'paused' ), 'running' ) ) {
					return self::not_changed();
				}
				return self::for_jobs( $run_id, array( JobService::class, 'resume' ) );
			}
		);
	}

	/**
	 * Cancels a run: images without a job are cancelled, its jobs are
	 * cancelled (finished files stay optimized).
	 *
	 * @param int $run_id Run ID.
	 * @return WP_Error|null Error when it already finished, or some jobs couldn't be cancelled.
	 */
	public static function cancel( int $run_id ): ?WP_Error {
		return self::change(
			$run_id,
			static function ( array $run ) use ( $run_id ): ?WP_Error {
				$retry = 'cancelled' === $run['status'];
				if ( ! $retry && ! BulkRepository::transition_run( $run_id, BulkRepository::RUN_ACTIVE, 'cancelled' ) ) {
					return self::not_changed();
				}
				BulkRepository::cancel_waiting( $run_id );
				$error = self::for_jobs( $run_id, array( JobService::class, 'cancel' ) );
				if ( ! $retry ) {
					self::finished( $run_id, 'cancelled' );
				}
				return $error;
			}
		);
	}

	/**
	 * Moves a run and its unfinished jobs to the current user.
	 *
	 * @param int $run_id Run ID.
	 * @return WP_Error|null Error when it already finished, or some jobs couldn't be moved.
	 */
	public static function take_over( int $run_id ): ?WP_Error {
		$user_id = get_current_user_id();
		return self::change(
			$run_id,
			static function ( array $run ) use ( $run_id, $user_id ): ?WP_Error {
				if ( ! in_array( $run['status'], BulkRepository::RUN_ACTIVE, true ) ) {
					return self::not_changed();
				}
				if ( $run['owner_id'] !== $user_id ) {
					BulkRepository::reassign_run( $run_id, $user_id );
				}
				// Jobs already moved are left alone.
				return self::for_jobs( $run_id, array( JobService::class, 'take_over' ) );
			}
		);
	}

	/**
	 * Applies a job action to a run's unfinished jobs. Actions that don't
	 * apply to a job's status are fine; a job whose lock timed out makes the
	 * whole change fail, so it can be repeated (repeating finishes the jobs
	 * it missed). Meanwhile the claim query keeps those jobs from running.
	 *
	 * @param int                            $run_id Run ID.
	 * @param callable(int): (WP_Error|null) $action JobService action.
	 * @return WP_Error|null
	 */
	private static function for_jobs( int $run_id, callable $action ): ?WP_Error {
		$missed = 0;
		foreach ( BulkRepository::active_job_ids( $run_id ) as $job_id ) {
			$error = $action( $job_id );
			if ( $error instanceof WP_Error && 'open_optimizer_locked' === $error->get_error_code() ) {
				++$missed;
			}
		}
		if ( ! $missed ) {
			return null;
		}
		return new WP_Error(
			'open_optimizer_run_incomplete',
			sprintf(
				/* translators: %d: number of images. */
				_n( '%d image was busy and was not updated. Try again.', '%d images were busy and were not updated. Try again.', $missed, 'open-optimizer' ),
				$missed
			),
			array( 'status' => 503 )
		);
	}

	/**
	 * Settles waiting images of an attachment being deleted (delete_attachment).
	 * Its jobs are handled by JobService.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function on_delete_attachment( int $attachment_id ): void {
		foreach ( BulkRepository::waiting_for_attachment( $attachment_id ) as $item ) {
			$run = BulkRepository::run( $item['run_id'] );
			if ( ! $run ) {
				continue;
			}
			// A job that was made but not linked logs the image itself.
			if ( 'preparing' !== $item['status'] || ! self::link_existing( $run, $item ) ) {
				self::settle_skipped( $run, $item, 'deleted' );
			}
			self::maybe_finish( $item['run_id'] );
		}
	}

	/**
	 * Runs a change to a run under its lock, with the run read fresh.
	 *
	 * @param int                                             $run_id Run ID.
	 * @param callable(array<string, mixed>): (WP_Error|null) $change Change.
	 * @return WP_Error|null
	 */
	private static function change( int $run_id, callable $change ): ?WP_Error {
		if ( ! BulkRepository::run( $run_id ) ) {
			return new WP_Error( 'open_optimizer_no_run', __( 'This bulk optimization does not exist.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		$result = Lock::with_key(
			'run-' . $run_id,
			static function () use ( $run_id, $change ) {
				$run = BulkRepository::run( $run_id );
				return $run ? $change( $run ) : null;
			}
		);
		return $result instanceof WP_Error ? $result : null;
	}

	/**
	 * The error for an action that doesn't apply to the run's status.
	 */
	private static function not_changed(): WP_Error {
		return new WP_Error( 'open_optimizer_run_state', __( 'This bulk optimization has changed meanwhile. Reload to see its current state.', 'open-optimizer' ), array( 'status' => 409 ) );
	}

	/**
	 * Announces a finished run.
	 *
	 * @param int    $run_id Run ID.
	 * @param string $status done or cancelled.
	 */
	private static function finished( int $run_id, string $status ): void {
		$run = (array) BulkRepository::run( $run_id );

		/**
		 * Fires when a bulk run finished or was cancelled.
		 *
		 * @param int                $run_id Run ID.
		 * @param string             $status done or cancelled.
		 * @param array<string, int> $counts Images by status, plus files_done, files_skipped, files_failed, bytes_saved, source_bytes, versions_made and versions_saved.
		 */
		do_action(
			'open_optimizer_bulk_finished',
			$run_id,
			$status,
			BulkRepository::counts( $run_id ) + array(
				'files_done'     => (int) ( $run['files_done'] ?? 0 ),
				'files_skipped'  => (int) ( $run['files_skipped'] ?? 0 ),
				'files_failed'   => (int) ( $run['files_failed'] ?? 0 ),
				'bytes_saved'    => (int) ( $run['bytes_saved'] ?? 0 ),
				'source_bytes'   => (int) ( $run['source_bytes'] ?? 0 ),
				'versions_made'  => (int) ( $run['versions_made'] ?? 0 ),
				'versions_saved' => (int) ( $run['versions_saved'] ?? 0 ),
			)
		);
	}
}
