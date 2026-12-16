<?php
/**
 * Operations on one attachment's files and records.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\Reconciler;
use OpenOptimizer\Queue\Lock;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * An attachment while its file operations are protected by its lock.
 */
final class ManagedImage {

	/**
	 * Attachment ID.
	 *
	 * @var int
	 */
	private int $attachment_id;

	/**
	 * Whether the attachment lock is still held.
	 *
	 * @var bool
	 */
	private bool $locked = true;

	/**
	 * Creates an image for a locked operation.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function __construct( int $attachment_id ) {
		$this->attachment_id = $attachment_id;
	}

	/**
	 * Runs work on an attachment while holding its lock.
	 *
	 * @template T
	 * @param int                       $attachment_id Attachment ID.
	 * @param callable(ManagedImage): T $work          Work on the image.
	 * @return T|WP_Error The result, or a lock error.
	 */
	public static function with_lock( int $attachment_id, callable $work ) {
		return Lock::with(
			$attachment_id,
			static function () use ( $attachment_id, $work ) {
				$image = new self( $attachment_id );
				try {
					return $work( $image );
				} finally {
					$image->locked = false;
				}
			}
		);
	}

	/**
	 * Restores an image from its media panel.
	 *
	 * @return array{restored: string[], failed: string[], skipped: string[]}|WP_Error
	 */
	public function restore() {
		return $this->restore_locked( true, true );
	}

	/**
	 * Restores an image selected by the site-wide restore.
	 *
	 * @param bool $check_busy Check for an active job; false during uninstall.
	 * @return array{restored: string[], failed: string[], skipped: string[]}|WP_Error
	 */
	public function restore_for_batch( bool $check_busy ) {
		return $this->restore_locked( $check_busy, false );
	}

	/**
	 * Restores the image while its attachment lock is held.
	 *
	 * @param bool $check_busy        Check for an active job.
	 * @param bool $require_original Report an error if no current file has an original.
	 * @return array{restored: string[], failed: string[], skipped: string[]}|WP_Error
	 * @throws \LogicException If the attachment lock is no longer held.
	 */
	private function restore_locked( bool $check_busy, bool $require_original ) {
		if ( ! $this->locked ) {
			throw new \LogicException( 'The image lock is no longer held.' );
		}
		if ( $check_busy ) {
			$busy = FilePolicy::restore_error( $this->attachment_id );
			if ( $busy ) {
				return $busy;
			}
		}
		Reconciler::reconcile( $this->attachment_id );
		if ( $require_original && ! array_filter( FileSet::with_backups( $this->attachment_id ), static fn( array $file ): bool => (bool) $file['original'] ) ) {
			return new WP_Error( 'open_optimizer_no_originals', __( 'This image has no originals to restore.', 'open-optimizer' ), array( 'status' => 400 ) );
		}
		return OriginalStore::restore( $this->attachment_id );
	}
}
