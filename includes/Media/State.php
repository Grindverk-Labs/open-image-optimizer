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
 * optimized_bytes, optimized_sha1, settings_hash, encoding? } }, copies: { key:
 * { format: { created, bytes, sha1, source_sha1, source_bytes, lossy?,
 * quality? } } }, last_job_id }`. A copy's `source_sha1` and `source_bytes`
 * are the checksum and size of the file it was made from.
 * `encoding` is `{ mime, lossy, quality }`: the format written and whether
 * (and at what quality) it was lossy; quality is null when lossless.
 * `copies` lists the copies in other formats beside each file (see Copies),
 * apart from `files`: a file kept as it was can still have a copy.
 * `declined`: `{ key: { format: { reason, source_sha1, settings_hash, at } } }`,
 * copies a run made but didn't keep (not smaller than the file), so bulk runs
 * don't make them again while the file and the settings stay the same (see
 * JobService::misses_copies). An entry that no longer matches is ignored.
 * `_open_optimizer_originals`: the manifest of original copies, `{ key: { file, bytes,
 * sha1, created, stale? } }`, written by the originals store. A stale entry is
 * a copy that no longer matches its file but couldn't be deleted yet.
 */
final class State {

	public const META = '_open_optimizer';

	public const ORIGINALS_META = '_open_optimizer_originals';

	/**
	 * Optimization state of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{files: array<string, array<string, mixed>>, copies: array<string, array<string, array<string, mixed>>>, declined: array<string, array<string, array<string, mixed>>>, last_job_id: int}
	 */
	public static function get( int $attachment_id ): array {
		$state = get_post_meta( $attachment_id, self::META, true );
		$state = is_array( $state ) ? $state : array();
		return array(
			'files'       => isset( $state['files'] ) && is_array( $state['files'] ) ? $state['files'] : array(),
			'copies'      => isset( $state['copies'] ) && is_array( $state['copies'] ) ? $state['copies'] : array(),
			'declined'    => isset( $state['declined'] ) && is_array( $state['declined'] ) ? $state['declined'] : array(),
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
	 * Records a file's copy in another format.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $key           File key.
	 * @param string               $format        Copy format.
	 * @param array<string, mixed> $record        { bytes, sha1, lossy?, quality?, created? } (created defaults to now).
	 */
	public static function record_copy( int $attachment_id, string $key, string $format, array $record ): void {
		$state                              = self::get( $attachment_id );
		$state['copies'][ $key ][ $format ] = $record + array( 'created' => time() );
		update_post_meta( $attachment_id, self::META, $state );
	}

	/**
	 * Drops the records of a file's copies, in one format or all.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string      $key           File key.
	 * @param string|null $format        Copy format, or null for all.
	 */
	public static function forget_copies( int $attachment_id, string $key, ?string $format = null ): void {
		$state = self::get( $attachment_id );
		if ( ! isset( $state['copies'][ $key ] ) || ( null !== $format && ! isset( $state['copies'][ $key ][ $format ] ) ) ) {
			return;
		}
		if ( null === $format ) {
			unset( $state['copies'][ $key ] );
		} else {
			unset( $state['copies'][ $key ][ $format ] );
			if ( ! $state['copies'][ $key ] ) {
				unset( $state['copies'][ $key ] );
			}
		}
		update_post_meta( $attachment_id, self::META, $state );
	}

	/**
	 * Records that a copy of a file was made but not kept.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $key           File key.
	 * @param string               $format        Copy format.
	 * @param array<string, mixed> $record        { reason, source_sha1, settings_hash }.
	 */
	public static function record_declined( int $attachment_id, string $key, string $format, array $record ): void {
		$state                                = self::get( $attachment_id );
		$state['declined'][ $key ][ $format ] = $record + array( 'at' => time() );
		update_post_meta( $attachment_id, self::META, $state );
	}

	/**
	 * Drops the record of a copy not kept, once one is.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           File key.
	 * @param string $format        Copy format.
	 */
	public static function forget_declined( int $attachment_id, string $key, string $format ): void {
		$state = self::get( $attachment_id );
		if ( ! isset( $state['declined'][ $key ][ $format ] ) ) {
			return;
		}
		unset( $state['declined'][ $key ][ $format ] );
		if ( ! $state['declined'][ $key ] ) {
			unset( $state['declined'][ $key ] );
		}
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
	 * The manifest of original copies.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $with_stale    Include stale entries (only the originals store needs them).
	 * @return array<string, array<string, mixed>>
	 */
	public static function originals( int $attachment_id, bool $with_stale = false ): array {
		$manifest = get_post_meta( $attachment_id, self::ORIGINALS_META, true );
		$manifest = is_array( $manifest ) ? $manifest : array();
		return $with_stale ? $manifest : array_filter( $manifest, static fn( $entry ): bool => empty( $entry['stale'] ) );
	}
}
