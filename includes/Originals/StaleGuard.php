<?php
/**
 * Drops originals that no longer match their file.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Originals;

use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\Disk;
use OpenOptimizer\Media\State;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Queue\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * When WordPress writes a size file (a bulk run generating sizes, WP-CLI
 * `media regenerate`, another plugin) over one the plugin optimized, the
 * original belongs to a file that no longer exists, and the record
 * describes the wrong file. Both are dropped for that file.
 *
 * WordPress names the attachment before making its sizes, in
 * `intermediate_image_sizes_advanced` (new uploads, full regeneration) or
 * `wp_get_missing_image_subsizes` (`wp_update_image_subsizes()`, which
 * skips the first filter), and each new file in
 * `image_make_intermediate_size`. The attachment is forgotten again once
 * its metadata is generated. The plugin's own size generation names it
 * explicitly with during().
 */
final class StaleGuard {

	public const META = '_open_optimizer_rewritten';

	/**
	 * The attachment whose sizes WordPress is making, if any.
	 *
	 * @var int
	 */
	private static int $attachment_id = 0;

	/**
	 * Hooks the size-generation filters.
	 */
	public static function register(): void {
		add_filter( 'intermediate_image_sizes_advanced', array( self::class, 'remember' ), PHP_INT_MAX, 3 );
		add_filter( 'wp_get_missing_image_subsizes', array( self::class, 'remember' ), PHP_INT_MAX, 3 );
		add_filter( 'image_make_intermediate_size', array( self::class, 'on_size_written' ) );
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'clear' ), PHP_INT_MAX );
	}

	/**
	 * Runs size generation for an attachment with it named, whatever the
	 * filters report meanwhile.
	 *
	 * @template T
	 * @param int           $attachment_id Attachment ID.
	 * @param callable(): T $work          Generation.
	 * @return T
	 */
	public static function during( int $attachment_id, callable $work ) {
		self::$attachment_id = $attachment_id;
		try {
			return $work();
		} finally {
			self::$attachment_id = 0;
		}
	}

	/**
	 * Forgets the attachment once its metadata is generated.
	 *
	 * @param mixed $meta Image metadata.
	 * @return mixed
	 */
	public static function clear( $meta ) {
		self::$attachment_id = 0;
		return $meta;
	}

	/**
	 * Remembers which attachment the sizes are for.
	 *
	 * @param mixed $sizes         Sizes to make.
	 * @param mixed $meta          Image metadata.
	 * @param mixed $attachment_id Attachment ID.
	 * @return mixed
	 */
	public static function remember( $sizes, $meta = array(), $attachment_id = 0 ) {
		self::$attachment_id = (int) $attachment_id;
		return $sizes;
	}

	/**
	 * Marks a rewritten file before waiting for its attachment's lock.
	 *
	 * @param mixed $filename Path of the new size file.
	 * @return mixed
	 */
	public static function on_size_written( $filename ) {
		$attachment_id = self::$attachment_id;
		if ( $attachment_id && is_string( $filename ) ) {
			$key = FileSet::key_for( $filename );
			if ( null !== $key ) {
				if ( ! self::mark( $attachment_id, $key ) ) {
					self::log_failure( $attachment_id, $key, true );
					return $filename;
				}
				if ( isset( State::get( $attachment_id )['versions'][ $key ]['webp'] ) ) {
					Disk::purge_cache( $attachment_id, array( $key . '.webp' ) );
				}
				$result = Lock::with( $attachment_id, static fn(): bool => self::reconcile( $attachment_id ) );
				if ( is_wp_error( $result ) || ! $result ) {
					self::log_failure( $attachment_id, $key, false );
				}
			}
		}
		return $filename;
	}

	/**
	 * Records one rewrite independently of the attachment's other state.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           Uploads-relative file key.
	 */
	private static function mark( int $attachment_id, string $key ): bool {
		return false !== add_post_meta(
			$attachment_id,
			self::META,
			wp_slash(
				array(
					'key'   => $key,
					'token' => wp_generate_uuid4(),
				)
			)
		);
	}

	/**
	 * The file keys awaiting reconciliation.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, true>
	 */
	public static function marked( int $attachment_id ): array {
		$keys = array();
		foreach ( get_post_meta( $attachment_id, self::META, false ) as $marker ) {
			if ( is_array( $marker ) && is_string( $marker['key'] ?? null ) ) {
				$keys[ $marker['key'] ] = true;
			}
		}
		return $keys;
	}

	/**
	 * Reconciles markers observed while holding the attachment's lock.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool Whether all observed markers were reconciled.
	 */
	public static function reconcile( int $attachment_id ): bool {
		$markers = get_post_meta( $attachment_id, self::META, false );
		$done    = array();
		foreach ( $markers as $marker ) {
			if ( ! is_array( $marker ) || ! is_string( $marker['key'] ?? null ) || ! is_string( $marker['token'] ?? null ) ) {
				return false;
			}
			$key = $marker['key'];
			if ( ! isset( $done[ $key ] ) ) {
				if ( ! OriginalStore::forget_file( $attachment_id, $key ) ) {
					return false;
				}
				$done[ $key ] = true;
			}
			delete_post_meta( $attachment_id, self::META, wp_slash( $marker ) );
			if ( in_array( $marker, get_post_meta( $attachment_id, self::META, false ), true ) ) {
				return false;
			}
		}
		return ! get_post_meta( $attachment_id, self::META, false );
	}

	/**
	 * Copies pending markers to an attachment inheriting shared files.
	 *
	 * @param int $from Attachment being deleted.
	 * @param int $to   Attachment inheriting the files.
	 */
	public static function hand_over( int $from, int $to ): void {
		foreach ( array_keys( self::marked( $from ) ) as $key ) {
			if ( ! self::mark( $to, $key ) ) {
				self::log_failure( $to, $key, true );
			}
		}
	}

	/**
	 * Reports a marker or reconciliation failure.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           Uploads-relative file key.
	 * @param bool   $unmarked      The marker could not be saved.
	 */
	private static function log_failure( int $attachment_id, string $key, bool $unmarked ): void {
		if ( ! Logger::log_rewrite_failure( $attachment_id, $key, $unmarked ) ) {
			$message = $unmarked ? 'could not mark' : 'could not reconcile';
			error_log( 'Open Image Optimizer ' . $message . ' a size rewrite for attachment ' . $attachment_id . ': ' . $key ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last resort when the plugin log cannot be written.
		}
	}
}
