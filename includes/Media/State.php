<?php
/**
 * Per-attachment optimization state.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's attachment post meta.
 *
 * `_open_optimizer`: `{ files: { key: { optimized_at, source_bytes,
 * optimized_bytes, settings_hash } }, last_job_id }`.
 * `_open_optimizer_backups`: the backup manifest, `{ key: { file, bytes,
 * sha1, created } }`, written by the backup store.
 */
final class State {

	public const META = '_open_optimizer';

	public const BACKUPS_META = '_open_optimizer_backups';

	/**
	 * Optimization state of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{files: array<string, array<string, mixed>>, last_job_id: int}
	 */
	public static function get( int $attachment_id ): array {
		$state = get_post_meta( $attachment_id, self::META, true );
		$state = is_array( $state ) ? $state : array();
		return array(
			'files'       => isset( $state['files'] ) && is_array( $state['files'] ) ? $state['files'] : array(),
			'last_job_id' => (int) ( $state['last_job_id'] ?? 0 ),
		);
	}

	/**
	 * Records that a file was replaced with an optimized version.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $key           File key.
	 * @param array<string, mixed> $record        { source_bytes, optimized_bytes, settings_hash }.
	 */
	public static function record_file( int $attachment_id, string $key, array $record ): void {
		$state                  = self::get( $attachment_id );
		$state['files'][ $key ] = array( 'optimized_at' => time() ) + $record;
		update_post_meta( $attachment_id, self::META, $state );
	}

	/**
	 * Forgets every file's optimization record (after a restore).
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function clear_files( int $attachment_id ): void {
		$state          = self::get( $attachment_id );
		$state['files'] = array();
		update_post_meta( $attachment_id, self::META, $state );
	}

	/**
	 * Remembers the attachment's most recent job.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $job_id        Job ID.
	 */
	public static function set_last_job( int $attachment_id, int $job_id ): void {
		$state                = self::get( $attachment_id );
		$state['last_job_id'] = $job_id;
		update_post_meta( $attachment_id, self::META, $state );
	}

	/**
	 * The backup manifest.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, array<string, mixed>>
	 */
	public static function backups( int $attachment_id ): array {
		$manifest = get_post_meta( $attachment_id, self::BACKUPS_META, true );
		return is_array( $manifest ) ? $manifest : array();
	}
}
