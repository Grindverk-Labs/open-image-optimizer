<?php
/**
 * Job lifecycle.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Queue;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\Disk;
use OpenOptimizer\Media\FilePolicy;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\Replacer;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\Reconciler;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Settings\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Job lifecycle: start, claim and lease, record results, pause, resume,
 * take over, cancel, and finish (log row, cache purge hook). Runners in the
 * owners' browsers do the work.
 */
final class JobService {

	/** A held job with no live lease is cancelled after this long unchanged. */
	public const HELD_SECONDS = 15 * MINUTE_IN_SECONDS;

	/** Failures that another attempt can't fix, so they aren't retried. */
	private const FINAL_REASONS = array( 'missing', 'original-missing', 'browser-unsupported', 'upload-too-large' );

	/**
	 * Worker options from the current settings.
	 *
	 * @param bool $png_lossy Use lossy PNG for this run.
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
			// Version formats; each item gets the ones that apply to its file.
			'targets'  => Versions::enabled(),
		);
	}

	/**
	 * How long a claimed item stays leased without a heartbeat.
	 */
	public static function lease_seconds(): int {
		/**
		 * Filters how many seconds a runner's lease on an item lasts. Runners
		 * renew every 30 seconds; an abandoned item is claimable again after
		 * this long.
		 *
		 * @param int $seconds Lease length. Default 120.
		 */
		return max( 45, (int) apply_filters( 'open_optimizer_lease_seconds', 120 ) );
	}

	/**
	 * Starts a job for one attachment.
	 *
	 * @param int                   $attachment_id Attachment ID.
	 * @param int                   $user_id       Owner; 0 for none.
	 * @param bool                  $png_lossy     Use lossy PNG.
	 * @param string                $type          manual, upload or bulk.
	 * @param string                $status        queued, or held for a preview (claimed item by item until released).
	 * @param int                   $run_id        Bulk run: only files not yet optimized with these settings are included.
	 * @param array<string, string> $skipped       Files to record as skipped up front: key => reason.
	 * @return array<string, mixed>|WP_Error Job with its items, or an error.
	 */
	public static function start( int $attachment_id, int $user_id, bool $png_lossy = false, string $type = 'manual', string $status = 'queued', int $run_id = 0, array $skipped = array() ) {
		self::expire_held();
		$error = FilePolicy::optimize_error( $attachment_id );
		if ( $error ) {
			return $error;
		}
		// The busy check and the insert must not interleave with another start.
		return Lock::with( $attachment_id, static fn() => self::create_job( $attachment_id, $user_id, $png_lossy, $type, $status, $run_id, $skipped ) );
	}

	/**
	 * The error for an attachment whose files another attachment optimizes.
	 *
	 * @param int $owner The attachment that optimizes them.
	 */
	public static function shared_error( int $owner ): WP_Error {
		return new WP_Error(
			'open_optimizer_shared',
			sprintf(
				/* translators: %d: attachment ID. */
				__( 'This image shares its files with image %d, which optimizes them.', 'open-optimizer' ),
				$owner
			),
			array(
				'status' => 400,
				'owner'  => $owner,
			)
		);
	}

	/**
	 * The hash recorded with each optimized file and each version: the worker
	 * options that can change that output, and no others, so a bulk run leaves
	 * alone what would come out the same. The size limits are left out: they
	 * decide whether a file is optimized, not what comes out.
	 *
	 * @param array<string, mixed> $options Worker options.
	 * @param string               $mime    MIME type of the file.
	 * @param string|null          $version  Format of the version made from it, or null for the file itself.
	 * @param bool                 $lossless Whether the file was encoded lossless: a lossless WebP stays so, whatever the quality.
	 */
	public static function settings_hash( array $options, string $mime, ?string $version = null, bool $lossless = false ): string {
		$formats = array(
			'image/jpeg' => 'jpeg',
			'image/webp' => 'webp',
			'image/png'  => 'png_lossy',
		);
		// Without lossy PNG, a PNG and its versions are lossless: no quality.
		$lossy   = 'image/png' === $mime ? ! empty( $options['pngLossy'] ) : ! ( $lossless && 'image/webp' === $mime );
		$quality = $options['quality'][ $version ?? ( $formats[ $mime ] ?? '' ) ] ?? null;
		return md5(
			(string) wp_json_encode(
				array(
					'quality'  => $lossy ? $quality : null,
					'metadata' => $options['metadata'] ?? null,
				)
			)
		);
	}

	/**
	 * Whether optimizing a file with these options would give what is there:
	 * it was optimized with them, or tried with them and the result not kept
	 * (not smaller).
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $file          From FileSet::for_attachment().
	 * @param array<string, mixed> $options       Worker options.
	 */
	private static function is_current( int $attachment_id, array $file, array $options ): bool {
		$mime = (string) $file['mime'];
		if ( $file['optimized'] ) {
			$lossless = false === ( $file['optimized']['encoding']['lossy'] ?? null );
			if ( ( $file['optimized']['settings_hash'] ?? null ) === self::settings_hash( $options, $mime, null, $lossless ) ) {
				return true;
			}
		}
		$declined = State::get( $attachment_id )['declined'][ $file['key'] ][ State::FILE ] ?? array();
		$lossless = false === ( $declined['lossy'] ?? null );
		return self::was_declined( $attachment_id, $file, State::FILE, self::settings_hash( $options, $mime, null, $lossless ) );
	}

	/**
	 * Whether a run already made this output from the file as it is now, with
	 * the same settings, and didn't keep it (not smaller).
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $file          From FileSet::for_attachment().
	 * @param string               $output        Version format, or State::FILE.
	 * @param string               $hash          Settings hash of that output.
	 */
	private static function was_declined( int $attachment_id, array $file, string $output, string $hash ): bool {
		$entry = State::get( $attachment_id )['declined'][ $file['key'] ][ $output ] ?? array();
		return ( $entry['source_sha1'] ?? null ) === $file['fingerprint'] && ( $entry['settings_hash'] ?? null ) === $hash;
	}

	/**
	 * Creates the job; runs under the attachment's lock.
	 *
	 * @param int                                        $attachment_id Attachment ID.
	 * @param int                                        $user_id       Owner.
	 * @param bool                                       $png_lossy     Use lossy PNG.
	 * @param string                                     $type          Job type.
	 * @param string                                     $status        Initial status.
	 * @param int                                        $run_id        Bulk run, or 0.
	 * @param array<string, string|array<string, mixed>> $skipped Files skipped up front: key => reason or result fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function create_job( int $attachment_id, int $user_id, bool $png_lossy, string $type, string $status, int $run_id, array $skipped ) {
		$restoring = FilePolicy::restore_conflict();
		if ( $restoring ) {
			return $restoring;
		}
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

		if ( ! StaleGuard::reconcile( $attachment_id ) ) {
			return new WP_Error( 'open_optimizer_reconcile_failed', __( 'The rewritten image could not be reconciled. Try again.', 'open-optimizer' ), array( 'status' => 500 ) );
		}
		// Records and versions under names another plugin renamed or deleted.
		$error = Reconciler::reconcile( $attachment_id );
		if ( $error ) {
			return $error;
		}

		$options = self::worker_options( $png_lossy );
		$all     = FileSet::for_attachment( $attachment_id );
		// A file rewritten behind our back is a new file: starting from its
		// old original would put the old picture back.
		$changed = array_keys( array_filter( $all, static fn( $f ): bool => $f['changed'] ) );
		foreach ( $changed as $key ) {
			if ( ! OriginalStore::forget_file( $attachment_id, (string) $key ) ) {
				return new WP_Error( 'open_optimizer_reconcile_failed', __( 'The rewritten image could not be reconciled. Try again.', 'open-optimizer' ), array( 'status' => 500 ) );
			}
		}
		if ( $changed ) {
			$all = FileSet::for_attachment( $attachment_id );
		}
		$files = array_values(
			array_filter(
				$all,
				// Bulk leaves files that would come out the same alone.
				static fn( $f ): bool => $f['eligible'] && ( ! $run_id || ! self::is_current( $attachment_id, $f, $options ) )
			)
		);
		if ( $run_id ) {
			// ...but makes the versions they are missing, or that were made with
			// other settings, without touching the files.
			$versions_only = array_keys( array_filter( $all, static fn( $f ): bool => self::misses_versions( $attachment_id, $f, $options ) ) );
			if ( $versions_only ) {
				$options['versionsOnly'] = array_map( 'strval', $versions_only );
				$files                   = array_merge( $files, array_values( array_intersect_key( $all, array_flip( $versions_only ) ) ) );
			}
		}
		if ( in_array( $type, array( 'upload', 'bulk' ), true ) ) {
			// Files that can't be optimized (animated, over a limit) are logged
			// as skipped; files already optimized are not, so reruns stay quiet.
			foreach ( $all as $file ) {
				if ( ! $file['eligible'] && ! $file['optimized'] ) {
					$skipped[ $file['key'] ] = array(
						'reason'       => (string) $file['reason'],
						'source_bytes' => (int) $file['bytes'],
					);
				}
			}
		}
		if ( ! $files && ! $skipped ) {
			return new WP_Error( 'open_optimizer_nothing_to_do', __( 'None of this image\'s files can be optimized.', 'open-optimizer' ), array( 'status' => 400 ) );
		}

		$job_id = FilePolicy::with_restore_gate(
			static function () use ( $type, $user_id, $options, $attachment_id, $files, $status, $run_id, $skipped ) {
				$restoring = FilePolicy::restore_conflict();
				if ( $restoring ) {
					return $restoring;
				}
				return JobRepository::create( $type, $user_id, $options, $attachment_id, $files, $status, $run_id, $skipped );
			}
		);
		if ( is_wp_error( $job_id ) ) {
			return $job_id;
		}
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
		if ( ! $files ) {
			self::maybe_complete( $job_id ); // Only skipped files: log it and finish.
		}

		return self::describe( $job_id );
	}

	/**
	 * Whether a file bulk leaves alone is missing a version the settings ask
	 * for, or has one made with other settings: bulk then makes only its
	 * versions. That is a file that would come out the same (is_current()), or
	 * one without an original whatever its settings (it isn't optimized
	 * again); other files are optimized, versions included. A version made
	 * before from this file with these settings and not kept (not smaller)
	 * isn't missing: it would come out the same. Without an original, a version
	 * there is stays: a new one would start from the compressed file.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $file          From FileSet::for_attachment().
	 * @param array<string, mixed> $options       Worker options.
	 */
	private static function misses_versions( int $attachment_id, array $file, array $options ): bool {
		// Without an original a file isn't optimized again, but can get versions.
		$no_original = 'no-original' === $file['reason'];
		$left        = $no_original || ( $file['eligible'] && self::is_current( $attachment_id, $file, $options ) );
		if ( ! $left || null !== Versions::skip_reason( $attachment_id ) ) {
			return false;
		}
		foreach ( Versions::targets_for( $options, $attachment_id, (string) $file['key'] ) as $format ) {
			$hash    = self::settings_hash( $options, (string) $file['mime'], $format );
			$version = $file['versions'][ $format ] ?? null;
			$settled = $version
				? $no_original || ( $version['settings_hash'] ?? null ) === $hash
				: self::was_declined( $attachment_id, $file, $format, $hash );
			if ( ! $settled ) {
				return true;
			}
		}
		return false;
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
				'id'       => $item['id'],
				'fileKey'  => $item['file_key'],
				'status'   => $item['status'],
				'attempts' => $item['attempts'],
				'result'   => $item['result'],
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
	 * @param string|null          $token Lease token, or null to check only the user and status.
	 * @return WP_Error|null Error, or null when allowed.
	 */
	public static function authorize( array $item, ?string $token ): ?WP_Error {
		$job = JobRepository::job( (int) $item['job_id'] );
		if ( ! $job || ! in_array( $job['status'], JobRepository::JOB_ACTIVE, true ) || 'queued' !== $item['status'] ) {
			return new WP_Error( 'open_optimizer_not_active', __( 'This item is no longer being processed.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		if ( ! self::may_run( $job ) ) {
			return new WP_Error( 'open_optimizer_not_owner', __( 'This item belongs to another user\'s job.', 'open-optimizer' ), array( 'status' => 403 ) );
		}
		// An empty token never matches: the item isn't leased.
		if ( null !== $token && ( '' === $token || ! hash_equals( (string) $item['lease_token'], $token ) ) ) {
			return new WP_Error( 'open_optimizer_bad_lease', __( 'This item is leased to another runner, or its lease was revoked.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Whether the current user's runner may work on a job: the owner's, and
	 * managers' for unowned jobs. Managers may also act on any job's items
	 * directly (they can take it over anyway).
	 *
	 * @param array<string, mixed> $job Job row.
	 */
	public static function may_run( array $job ): bool {
		$user_id = get_current_user_id();
		return ( $user_id > 0 && $user_id === $job['owner_id'] ) || current_user_can( Capabilities::MANAGE );
	}

	/**
	 * Leases up to `$count` items for the current user's runner.
	 *
	 * @param int $count Most items (1 to 8).
	 * @return array<string, mixed> { items: [...], jobs: { id: { type, attachmentId, name (its main file), options } }, claimable (queued items left, leased included), maxUploadBytes, leaseSeconds }.
	 */
	public static function claim( int $count ): array {
		self::expire_held();
		$rows  = JobRepository::claim( get_current_user_id(), current_user_can( Capabilities::MANAGE ), max( 1, min( 8, $count ) ), self::lease_seconds() );
		$jobs  = array();
		$items = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $jobs[ $row['job_id'] ] ) ) {
				$job                    = (array) JobRepository::job( $row['job_id'] );
				$jobs[ $row['job_id'] ] = array(
					'id'           => $job['id'],
					'type'         => $job['type'],
					'attachmentId' => $job['attachment_id'],
					'name'         => wp_basename( (string) get_attached_file( $job['attachment_id'] ) ),
					'options'      => $job['options'],
					'runId'        => $job['run_id'],
				);
			}
			$items[] = self::lease_payload( $row, $jobs[ $row['job_id'] ]['runId'], $jobs[ $row['job_id'] ]['options'] );
		}
		return array(
			'items'          => $items,
			'jobs'           => (object) $jobs,
			'claimable'      => JobRepository::claimable_count( get_current_user_id(), current_user_can( Capabilities::MANAGE ) ),
			'maxUploadBytes' => (int) wp_max_upload_size(),
			'leaseSeconds'   => self::lease_seconds(),
		);
	}

	/**
	 * Leases one item, e.g. a held job's main file for its preview.
	 *
	 * @param array<string, mixed> $item Job item.
	 * @return array<string, mixed>|WP_Error The lease, or 409 when the item isn't free.
	 */
	public static function claim_item( array $item ) {
		$error = self::authorize( $item, null );
		if ( $error ) {
			return $error;
		}
		$job = JobRepository::job( (int) $item['job_id'] );
		if ( ! $job || ! in_array( $job['status'], array( 'held', 'queued', 'running' ), true ) ) {
			return new WP_Error( 'open_optimizer_not_active', __( 'This item is no longer being processed.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		$leased = JobRepository::claim_item( (int) $item['id'], self::lease_seconds(), get_current_user_id(), current_user_can( Capabilities::MANAGE ) );
		if ( ! $leased ) {
			return new WP_Error( 'open_optimizer_leased', __( 'Another runner is working on this file.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		$job = (array) JobRepository::job( $leased['job_id'] );
		return self::lease_payload( $leased, (int) ( $job['run_id'] ?? 0 ), (array) ( $job['options'] ?? array() ) );
	}

	/**
	 * A leased item as sent to its runner. The bulk run lets the page that
	 * announces a run's end tell its files apart from other work.
	 *
	 * `targets` are the version formats the runner makes for this file. A file
	 * that only needs versions (`versionsOnly`) is left as it is; its versions must
	 * beat its current size (`servedBytes`).
	 *
	 * @param array<string, mixed> $item    Leased item row.
	 * @param int                  $run_id  The job's bulk run, or 0.
	 * @param array<string, mixed> $options The job's options.
	 * @return array<string, mixed>
	 */
	private static function lease_payload( array $item, int $run_id, array $options ): array {
		return array(
			'id'           => $item['id'],
			'jobId'        => $item['job_id'],
			'runId'        => $run_id,
			'attachmentId' => $item['attachment_id'],
			'fileKey'      => $item['file_key'],
			'attempts'     => $item['attempts'],
			'width'        => $item['width'],
			'height'       => $item['height'],
			'leaseToken'   => $item['lease_token'],
			'targets'      => null === Versions::skip_reason( (int) $item['attachment_id'] ) ? Versions::targets_for( $options, (int) $item['attachment_id'], (string) $item['file_key'] ) : array(),
		) + ( self::versions_only( $options, (string) $item['file_key'] ) ? array(
			'versionsOnly' => true,
			'servedBytes'  => (int) @filesize( (string) FileSet::path_for( (string) $item['file_key'] ) ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing file is 0; the result says why.
		) : array() );
	}

	/**
	 * Whether a job item only makes its file's versions.
	 *
	 * @param array<string, mixed> $item Job item.
	 */
	public static function versions_only_item( array $item ): bool {
		$job = JobRepository::job( (int) $item['job_id'] );
		return $job && self::versions_only( $job['options'], (string) $item['file_key'] );
	}

	/**
	 * Whether a job only makes a file's versions.
	 *
	 * @param array<string, mixed> $options Job options.
	 * @param string               $key     File key.
	 */
	private static function versions_only( array $options, string $key ): bool {
		return in_array( $key, (array) ( $options['versionsOnly'] ?? array() ), true );
	}

	/**
	 * Records a worker result for an item, replacing the file when it was
	 * optimized. A failed item is queued again once.
	 *
	 * @param array<string, mixed>  $item    Job item (already authorized).
	 * @param array<string, mixed>  $report  Worker result, without the bytes.
	 * @param string|null           $upload  Path of the optimized file, if any.
	 * @param array<string, string> $versions  Paths of the uploaded versions, by format.
	 * @return array<string, mixed>|WP_Error The item's result, or 409 when the item closed meanwhile.
	 */
	public static function record( array $item, array $report, ?string $upload, array $versions = array() ) {
		// A cancel must not slip in between the active check and the file write.
		return Lock::with(
			(int) $item['attachment_id'],
			static function () use ( $item, $report, $upload, $versions ) {
				$fresh = (array) JobRepository::item( (int) $item['id'] );
				$job   = JobRepository::job( (int) $fresh['job_id'] );
				if ( ! $job || ! in_array( $job['status'], JobRepository::JOB_ACTIVE, true ) || 'queued' !== $fresh['status'] ) {
					return new WP_Error( 'open_optimizer_not_active', __( 'This item is no longer being processed.', 'open-optimizer' ), array( 'status' => 409 ) );
				}
				// Taken over or reclaimed since the request was authorized.
				if ( ! hash_equals( (string) $fresh['lease_token'], (string) $item['lease_token'] ) ) {
					return new WP_Error( 'open_optimizer_bad_lease', __( 'This item is leased to another runner, or its lease was revoked.', 'open-optimizer' ), array( 'status' => 409 ) );
				}
				if ( isset( StaleGuard::marked( (int) $fresh['attachment_id'] )[ $fresh['file_key'] ] ) ) {
					if ( ! StaleGuard::reconcile( (int) $fresh['attachment_id'] ) ) {
						return new WP_Error( 'open_optimizer_reconcile_failed', __( 'The rewritten image could not be reconciled. Try again.', 'open-optimizer' ), array( 'status' => 500 ) );
					}
					$report   = array(
						'outcome' => 'skipped',
						'reason'  => 'stale',
					);
					$upload   = null;
					$versions = array();
				}
				return self::record_locked( $fresh, $job, $report, $upload, $versions );
			}
		);
	}

	/**
	 * Remembers that a file's result wasn't kept (not smaller), so bulk runs
	 * don't try again while the file and the settings stay the same. Also for
	 * a file optimized with other settings, which stays as those left it,
	 * unless the job was automatic: that one had to make it even smaller, which
	 * a run a user starts doesn't (Replacer::accept()).
	 *
	 * @param array<string, mixed>      $item     Job item.
	 * @param array<string, mixed>      $job      Job.
	 * @param array<string, mixed>|null $encoding How the browser encoded the result ({ mime, lossy, quality }), if it said.
	 */
	private static function remember_declined( array $item, array $job, ?array $encoding ): void {
		$file = FileSet::file( (int) $item['attachment_id'], (string) $item['file_key'], false );
		if ( ! $file || ( $file['optimized'] && 'upload' === $job['type'] ) ) {
			return;
		}
		$lossy = $encoding['lossy'] ?? true;
		State::record_declined(
			(int) $item['attachment_id'],
			(string) $item['file_key'],
			State::FILE,
			array(
				'reason'        => 'not-smaller',
				'source_sha1'   => (string) $item['fingerprint'],
				'settings_hash' => self::settings_hash( $job['options'], (string) $file['mime'], null, ! $lossy ),
				'lossy'         => $lossy,
			)
		);
	}

	/**
	 * Records a result; runs under the attachment's lock.
	 *
	 * @param array<string, mixed>  $item   Fresh item row.
	 * @param array<string, mixed>  $job    Its active job.
	 * @param array<string, mixed>  $report Worker result.
	 * @param string|null           $upload Optimized file, if any.
	 * @param array<string, string> $versions Uploaded versions, by format.
	 * @return array<string, mixed>
	 */
	private static function record_locked( array $item, array $job, array $report, ?string $upload, array $versions ): array {
		$result        = ReportSanitizer::clean( $report );
		$versions_only = self::versions_only( $job['options'], (string) $item['file_key'] );
		$file          = null;
		if ( $versions_only ) {
			// The file stays as it is, whatever the runner sent.
			$upload = null;
			// Its versions were made (or tried): a skip before that (browser
			// unsupported) keeps its reason, and no version is settled.
			if ( 'optimized' === $result['outcome'] || ( 'skipped' === $result['outcome'] && ! empty( $result['versions'] ) ) ) {
				$result['outcome'] = 'skipped';
				$result['reason']  = 'versions-only';
			}
		}

		if ( 'optimized' === $result['outcome'] ) {
			$outcome = $upload
				? Replacer::accept( $item, $upload, $job['options'], $result['encoding'], 'upload' !== $job['type'] )
				: array(
					'status' => 'failed',
					'reason' => 'missing-file',
				);
		} else {
			$outcome = array(
				'status' => $result['outcome'],
				'reason' => $result['reason'],
			);
			// Kept as it was: the size a version beside it is measured against.
			$file = in_array( $result['reason'], array( 'not-smaller', 'versions-only' ), true ) ? FileSet::file( (int) $item['attachment_id'], (string) $item['file_key'], false ) : null;
			if ( $file ) {
				$outcome['source_bytes'] = Replacer::source_bytes( $file );
			}
		}
		if ( 'skipped' === $outcome['status'] && 'not-smaller' === ( $outcome['reason'] ?? '' ) ) {
			self::remember_declined( $item, $job, $result['encoding'] );
		}
		$result = array_merge( $result, $outcome );
		// Settled after the file; a rejected version leaves the file's outcome alone.
		$result['versions'] = Versions::settle( $item, Versions::targets_for( $job['options'], (int) $item['attachment_id'], (string) $item['file_key'] ), $result, $versions, $job['options'], $outcome['invalidated_versions'] ?? array() );
		unset( $result['invalidated_versions'] );
		if ( ! $result['versions'] ) {
			unset( $result['versions'] );
		} elseif ( $versions_only && $file && ! $file['original'] ) {
			// No original to start from: made from the optimized file.
			foreach ( array_keys( $result['versions'] ) as $format ) {
				$result['versions'][ $format ]['notes'][] = 'made from the optimized file: no original kept';
			}
		}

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
		return self::locked_change(
			$job_id,
			static function ( array $job ) use ( $job_id ): void {
				if ( in_array( $job['status'], JobRepository::JOB_ACTIVE, true ) ) {
					JobRepository::cancel_items( $job_id );
					self::finish( $job_id, 'cancelled' );
				}
			}
		);
	}

	/**
	 * Pauses a job: nothing new is claimed; leased items may still finish.
	 *
	 * @param int $job_id Job ID.
	 * @return WP_Error|null Error when the job can't be paused now.
	 */
	public static function pause( int $job_id ): ?WP_Error {
		return self::locked_change(
			$job_id,
			static function () use ( $job_id ): ?WP_Error {
				if ( ! JobRepository::transition( $job_id, JobRepository::JOB_CLAIMABLE, 'paused' ) ) {
					return self::not_changed();
				}
				/**
				 * Fires after a job was paused.
				 *
				 * @param int $job_id Job ID.
				 */
				do_action( 'open_optimizer_job_paused', $job_id );
				return null;
			}
		);
	}

	/**
	 * Resumes a paused job.
	 *
	 * @param int $job_id Job ID.
	 * @return WP_Error|null Error when the job isn't paused.
	 */
	public static function resume( int $job_id ): ?WP_Error {
		return self::locked_change(
			$job_id,
			static function () use ( $job_id ): ?WP_Error {
				if ( ! JobRepository::transition( $job_id, array( 'paused' ), 'queued' ) ) {
					return self::not_changed();
				}
				/**
				 * Fires after a paused job was resumed.
				 *
				 * @param int $job_id Job ID.
				 */
				do_action( 'open_optimizer_job_resumed', $job_id );
				return null;
			}
		);
	}

	/**
	 * Cancels held (preview) jobs left behind by a closed or crashed tab, so
	 * their images don't stay busy. A preview that's still open renews its
	 * lease, which keeps its job.
	 */
	public static function expire_held(): void {
		foreach ( JobRepository::abandoned_held( JobRepository::now( -self::HELD_SECONDS ) ) as $job_id ) {
			self::cancel( $job_id );
		}
	}

	/**
	 * Hands a held (preview) job to the queue.
	 *
	 * @param int $job_id Job ID.
	 * @return WP_Error|null Error when the job isn't held.
	 */
	public static function release_held( int $job_id ): ?WP_Error {
		return self::locked_change(
			$job_id,
			static function ( array $job ) use ( $job_id ): ?WP_Error {
				if ( 'done' === $job['status'] ) {
					return null; // The preview was its only file.
				}
				return JobRepository::transition( $job_id, array( 'held' ), 'queued' ) ? null : self::not_changed();
			}
		);
	}

	/**
	 * Sets the qualities of a held (preview) job: chosen in the compare view,
	 * they apply to this run only.
	 * Only its owner, whose compare view is open, may: the file shown there is
	 * posted with these qualities, and the run's other files must match it.
	 *
	 * @param int                $job_id  Job ID.
	 * @param array<string, int> $quality Any of jpeg, webp, png_lossy: 1 to 100.
	 * @return array<string, mixed>|WP_Error The job's options, or an error when it isn't held or isn't the user's.
	 */
	public static function set_quality( int $job_id, array $quality ) {
		$options = null;
		$error   = self::locked_change(
			$job_id,
			static function ( array $job ) use ( $job_id, $quality, &$options ): ?WP_Error {
				$user_id = get_current_user_id();
				if ( $user_id <= 0 || $user_id !== $job['owner_id'] ) {
					return new WP_Error( 'open_optimizer_not_owner', __( 'Only the user previewing this image can change its qualities.', 'open-optimizer' ), array( 'status' => 403 ) );
				}
				if ( 'held' !== $job['status'] ) {
					return self::not_changed();
				}
				$options = $job['options'];
				foreach ( array_intersect_key( $quality, array_flip( array( 'jpeg', 'webp', 'png_lossy' ) ) ) as $format => $value ) {
					$options['quality'][ $format ] = max( 1, min( 100, (int) $value ) );
				}
				return JobRepository::set_held_options( $job_id, $options ) ? null : self::not_changed();
			}
		);
		return $error ?? (array) $options;
	}

	/**
	 * Gives an active job to the current user. Live leases are revoked, so
	 * the previous owner's runner drops its items.
	 *
	 * @param int $job_id Job ID.
	 * @return WP_Error|null Error when the job isn't active.
	 */
	public static function take_over( int $job_id ): ?WP_Error {
		$user_id = get_current_user_id();
		return self::locked_change(
			$job_id,
			static function ( array $job ) use ( $job_id, $user_id ): ?WP_Error {
				if ( ! in_array( $job['status'], JobRepository::JOB_ACTIVE, true ) ) {
					return self::not_changed();
				}
				if ( $job['owner_id'] === $user_id ) {
					return null;
				}
				JobRepository::reassign( $job_id, $user_id );
				// Nobody would release a preview taken from someone else: queue it.
				JobRepository::transition( $job_id, array( 'held' ), 'queued' );
				/**
				 * Fires after a manager took over another user's job.
				 *
				 * @param int $job_id    Job ID.
				 * @param int $from_user Previous owner (0 for none).
				 * @param int $to_user   New owner.
				 */
				do_action( 'open_optimizer_job_taken_over', $job_id, $job['owner_id'], $user_id );
				return null;
			}
		);
	}

	/**
	 * Marks the queued items of an attachment being deleted as skipped and
	 * finishes their jobs (delete_attachment).
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function on_delete_attachment( int $attachment_id ): void {
		foreach ( JobRepository::active_job_ids( $attachment_id ) as $job_id ) {
			Lock::with(
				$attachment_id,
				static function () use ( $job_id, $attachment_id ): void {
					foreach ( JobRepository::items( $job_id ) as $item ) {
						if ( 'queued' === $item['status'] && $attachment_id === $item['attachment_id'] ) {
							JobRepository::update_item(
								$item['id'],
								array(
									'status' => 'skipped',
									'result' => array(
										'outcome' => 'skipped',
										'reason'  => 'deleted',
									),
								)
							);
						}
					}
					self::maybe_complete( $job_id );
				}
			);
		}
	}

	/**
	 * Runs a change to a job under its attachment's lock, with the job read
	 * fresh inside it.
	 *
	 * @param int                                                  $job_id Job ID.
	 * @param callable(array<string, mixed>): (WP_Error|null|void) $change Change.
	 * @return WP_Error|null
	 */
	private static function locked_change( int $job_id, callable $change ): ?WP_Error {
		$job = JobRepository::job( $job_id );
		if ( ! $job ) {
			return new WP_Error( 'open_optimizer_no_job', __( 'This job does not exist.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		$lock_id = $job['attachment_id'] ? $job['attachment_id'] : (int) ( JobRepository::items( $job_id )[0]['attachment_id'] ?? 0 );
		$result  = Lock::with(
			$lock_id,
			static function () use ( $job_id, $change ) {
				$job = JobRepository::job( $job_id );
				return $job ? $change( $job ) : null;
			}
		);
		return $result instanceof WP_Error ? $result : null;
	}

	/**
	 * The error for a pause, resume, release or takeover that doesn't apply
	 * to the job's current status.
	 */
	private static function not_changed(): WP_Error {
		return new WP_Error( 'open_optimizer_job_state', __( 'This job has changed meanwhile. Reload to see its current state.', 'open-optimizer' ), array( 'status' => 409 ) );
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
			// Versions written or deleted.
			foreach ( array_keys( (array) ( $item['result']['versions'] ?? array() ) ) as $format ) {
				$changed[ $item['attachment_id'] ][] = $item['file_key'] . '.' . $format;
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
}
