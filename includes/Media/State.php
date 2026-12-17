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
 * optimized_bytes, optimized_sha1, settings_hash, encoding? } }, versions: { key:
 * { format: { created, bytes, sha1, source_sha1, source_bytes, settings_hash,
 * deliverable, lossy?, quality? } } }, last_job_id }`. A version's `source_sha1` and
 * `source_bytes` are the checksum and size of the file it was made from.
 * A non-deliverable version retains its identity for a user-initiated cleanup.
 * `settings_hash` covers the settings that can change that file or version
 * (JobService::settings_hash()); bulk runs do it again when they differ.
 * `encoding` is `{ mime, lossy, quality }`: the format written and whether
 * (and at what quality) it was lossy; quality is null when lossless.
 * `versions` lists the versions in other formats beside each file (see Versions),
 * apart from `files`: a file kept as it was can still have a version.
 * `declined`: `{ key: { format: { reason, source_sha1, settings_hash, at } } }`,
 * versions a run made but didn't keep (not smaller than the file), so bulk runs
 * don't make them again while the file and the settings stay the same (see
 * JobService::misses_versions). The format `file` is the file itself, whose
 * result wasn't smaller; its entry also has `lossy`, how that was encoded. An
 * entry that no longer matches is ignored.
 * `_open_optimizer_originals`: the manifest of originals, `{ key: { file, bytes,
 * sha1, created, stale? } }`, written by the originals store. A stale entry is
 * an original that no longer matches its file but couldn't be deleted yet.
 */
final class State {

	public const META = '_open_optimizer';

	public const ORIGINALS_META = '_open_optimizer_originals';

	/** In `declined`: the file itself, not a version of it. */
	public const FILE = 'file';

	/**
	 * Optimization state of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{files: array<string, array<string, mixed>>, versions: array<string, array<string, array<string, mixed>>>, declined: array<string, array<string, array<string, mixed>>>, last_job_id: int}
	 */
	public static function get( int $attachment_id ): array {
		$state = get_post_meta( $attachment_id, self::META, true );
		$state = is_array( $state ) ? $state : array();
		return array(
			'files'       => isset( $state['files'] ) && is_array( $state['files'] ) ? $state['files'] : array(),
			'versions'    => isset( $state['versions'] ) && is_array( $state['versions'] ) ? $state['versions'] : array(),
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
		unset( $state['declined'][ $key ][ self::FILE ] );
		if ( empty( $state['declined'][ $key ] ) ) {
			unset( $state['declined'][ $key ] );
		}
		update_post_meta( $attachment_id, self::META, $state );
	}

	/**
	 * Records a file's version in another format.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $key           File key.
	 * @param string               $format        Version format.
	 * @param array<string, mixed> $record        { bytes, sha1, lossy?, quality?, created?, deliverable? }.
	 * @return bool Whether the record was saved.
	 */
	public static function record_version( int $attachment_id, string $key, string $format, array $record ): bool {
		$state                                = self::get( $attachment_id );
		$deliverable                          = is_string( $record['sha1'] ?? null ) && '' !== $record['sha1'];
		$state['versions'][ $key ][ $format ] = $record + array(
			'created'     => time(),
			'deliverable' => $deliverable,
		);
		if ( ! $deliverable ) {
			$state['versions'][ $key ][ $format ]['deliverable'] = false;
		}
		update_post_meta( $attachment_id, self::META, $state );
		return ( self::get( $attachment_id )['versions'][ $key ][ $format ] ?? null ) === $state['versions'][ $key ][ $format ];
	}

	/**
	 * Drops the records of a file's versions, in one format or all.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string      $key           File key.
	 * @param string|null $format        Version format, or null for all.
	 * @return bool Whether the requested records are gone.
	 */
	public static function forget_versions( int $attachment_id, string $key, ?string $format = null ): bool {
		$state = self::get( $attachment_id );
		if ( ! isset( $state['versions'][ $key ] ) || ( null !== $format && ! isset( $state['versions'][ $key ][ $format ] ) ) ) {
			return true;
		}
		if ( null === $format ) {
			unset( $state['versions'][ $key ] );
		} else {
			unset( $state['versions'][ $key ][ $format ] );
			if ( ! $state['versions'][ $key ] ) {
				unset( $state['versions'][ $key ] );
			}
		}
		update_post_meta( $attachment_id, self::META, $state );
		$versions = self::get( $attachment_id )['versions'];
		return null === $format ? ! isset( $versions[ $key ] ) : ! isset( $versions[ $key ][ $format ] );
	}

	/**
	 * Makes currently deliverable versions unavailable before their source changes.
	 *
	 * @param int           $attachment_id Attachment ID.
	 * @param string        $key           File key.
	 * @param string[]|null $formats       Formats to invalidate, or all.
	 * @return string[]|false Formats invalidated, or false if they could not be saved.
	 */
	public static function invalidate_versions( int $attachment_id, string $key, ?array $formats = null ) {
		$state   = self::get( $attachment_id );
		$changed = array();
		foreach ( $state['versions'][ $key ] ?? array() as $format => $record ) {
			if ( ( null === $formats || in_array( (string) $format, $formats, true ) ) && true === ( $record['deliverable'] ?? null ) ) {
				$state['versions'][ $key ][ $format ]['deliverable'] = false;
				$changed[] = (string) $format;
			}
		}
		if ( ! $changed ) {
			return array();
		}
		update_post_meta( $attachment_id, self::META, $state );
		return self::get( $attachment_id )['versions'] === $state['versions'] ? $changed : false;
	}

	/**
	 * Records that a version of a file, or a smaller file, was made but not kept.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $key           File key.
	 * @param string               $format        Version format, or FILE.
	 * @param array<string, mixed> $record        { reason, source_sha1, settings_hash }.
	 */
	public static function record_declined( int $attachment_id, string $key, string $format, array $record ): void {
		$state                                = self::get( $attachment_id );
		$state['declined'][ $key ][ $format ] = $record + array( 'at' => time() );
		update_post_meta( $attachment_id, self::META, $state );
	}

	/**
	 * Drops the record of a version not kept, once one is.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           File key.
	 * @param string $format        Version format.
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
	 * The manifest of originals.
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

	/**
	 * Saves or deletes an attachment's originals manifest.
	 *
	 * @param int                                 $attachment_id Attachment ID.
	 * @param array<string, array<string, mixed>> $manifest      Manifest entries keyed by file key.
	 * @return bool Whether the requested manifest is stored.
	 */
	public static function save_originals( int $attachment_id, array $manifest ): bool {
		if ( $manifest ) {
			update_post_meta( $attachment_id, self::ORIGINALS_META, $manifest );
		} else {
			delete_post_meta( $attachment_id, self::ORIGINALS_META );
		}
		return self::originals( $attachment_id, true ) === $manifest;
	}

	/**
	 * Drops the optimization records for the listed file keys.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $keys          File keys to drop.
	 */
	public static function forget_files( int $attachment_id, array $keys ): void {
		$state   = self::get( $attachment_id );
		$changed = false;
		foreach ( $keys as $key ) {
			if ( isset( $state['files'][ $key ] ) ) {
				unset( $state['files'][ $key ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			update_post_meta( $attachment_id, self::META, $state );
		}
	}

	/**
	 * Drops a file's optimization record and any declined-version records.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           File key.
	 * @return bool Whether the records are gone.
	 */
	public static function forget_file_records( int $attachment_id, string $key ): bool {
		$state      = self::get( $attachment_id );
		$had_file   = isset( $state['files'][ $key ] );
		$had_change = $had_file || isset( $state['declined'][ $key ] );
		if ( $had_change ) {
			unset( $state['files'][ $key ], $state['declined'][ $key ] );
			update_post_meta( $attachment_id, self::META, $state );
		}
		$state = self::get( $attachment_id );
		return ! isset( $state['files'][ $key ] ) && ! isset( $state['declined'][ $key ] );
	}

	/**
	 * Moves a file's optimization and declined-version records to a renamed key.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Old file key.
	 * @param string $to            New file key.
	 */
	public static function move_file_records( int $attachment_id, string $from, string $to ): void {
		$state = self::get( $attachment_id );
		$moved = false;
		foreach ( array( 'files', 'declined' ) as $part ) {
			if ( isset( $state[ $part ][ $from ] ) ) {
				$state[ $part ][ $to ] = $state[ $part ][ $from ];
				unset( $state[ $part ][ $from ] );
				$moved = true;
			}
		}
		if ( $moved ) {
			update_post_meta( $attachment_id, self::META, $state );
		}
	}

	/**
	 * Transfers an attachment's optimization records, last job, and originals
	 * manifest to an heir attachment sharing the same files. The giver's
	 * entries win because only the owner has any.
	 *
	 * @param int $from Attachment being deleted.
	 * @param int $to   Attachment that keeps the files.
	 */
	public static function hand_over( int $from, int $to ): void {
		$giver    = self::get( $from );
		$manifest = self::originals( $from, true );
		$before   = self::get( $to );
		$state    = array(
			'files'       => $giver['files'] + $before['files'],
			'versions'    => $giver['versions'] + $before['versions'],
			'declined'    => $giver['declined'] + $before['declined'],
			'last_job_id' => max( $giver['last_job_id'], $before['last_job_id'] ),
		);
		if ( $state !== $before ) {
			update_post_meta( $to, self::META, $state );
		}
		if ( $manifest ) {
			self::save_originals( $to, $manifest + self::originals( $to, true ) );
		}
	}
}
