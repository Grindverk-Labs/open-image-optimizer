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
 * MySQL named lock. Bulk runs use the same mechanism with their own keys.
 */
final class Lock {

	/**
	 * The lock's name. Named locks are server-wide, so it includes the table
	 * prefix (database and site) and stays under MySQL's 64 characters.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function name( int $attachment_id ): string {
		return self::key_name( (string) $attachment_id );
	}

	/**
	 * A lock name for any key (an attachment ID, or e.g. `run-3`).
	 *
	 * @param string $key Key, short.
	 */
	private static function key_name( string $key ): string {
		global $wpdb;
		$prefix = 'oo_' . md5( $wpdb->dbname . $wpdb->prefix ) . '_';
		if ( strlen( $key ) > 64 - strlen( $prefix ) ) {
			$key = substr( md5( $key ), 0, 64 - strlen( $prefix ) );
		}
		return $prefix . $key;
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
		return self::with_key( (string) $attachment_id, $work );
	}

	/**
	 * Runs `$work` while holding the lock for a key other than an attachment
	 * (a bulk run, the migration steps).
	 *
	 * @template T
	 * @param string        $key     Key, short.
	 * @param callable(): T $work    Work to do.
	 * @param int|null      $timeout Seconds to wait for another request holding it; 0 to give up at once. Default: the filtered timeout.
	 * @return T|WP_Error The work's result, or an error when the lock wasn't acquired.
	 */
	public static function with_key( string $key, callable $work, ?int $timeout = null ) {
		global $wpdb;
		$name = self::key_name( $key );

		/**
		 * Filters how many seconds a request waits for another one working on
		 * the same attachment.
		 *
		 * @param int $seconds Timeout.
		 */
		$timeout = $timeout ?? (int) apply_filters( 'open_optimizer_lock_timeout', 10 );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) ) ) {
			return new WP_Error( 'open_optimizer_locked', __( 'This image is busy. Try again in a moment.', 'open-image-optimizer' ), array( 'status' => 409 ) );
		}
		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}
}
