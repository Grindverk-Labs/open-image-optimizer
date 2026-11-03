<?php
/**
 * Per-attachment lock.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Queue;

use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Named locks are not data; nothing to cache.

/**
 * Serializes the steps that read and change one attachment's job state
 * (starting a job, recording a result, cancelling) across requests, with a
 * MySQL named lock.
 */
final class Lock {

	/**
	 * The lock's name. Named locks are server-wide, so it includes the table
	 * prefix (database and site) and stays under MySQL's 64 characters.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function name( int $attachment_id ): string {
		global $wpdb;
		return 'oo_' . md5( $wpdb->dbname . $wpdb->prefix ) . '_' . $attachment_id;
	}

	/**
	 * Runs `$work` while holding the attachment's lock.
	 *
	 * @template T
	 * @param int           $attachment_id Attachment ID.
	 * @param callable(): T $work          Work to do.
	 * @return T|WP_Error The work's result, or an error when the lock wasn't acquired.
	 */
	public static function with( int $attachment_id, callable $work ) {
		global $wpdb;
		$name = self::name( $attachment_id );

		/**
		 * Filters how many seconds a request waits for another one working on
		 * the same attachment.
		 *
		 * @param int $seconds Timeout.
		 */
		$timeout = (int) apply_filters( 'open_optimizer_lock_timeout', 10 );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) ) ) {
			return new WP_Error( 'open_optimizer_locked', __( 'This image is busy. Try again in a moment.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}
}
