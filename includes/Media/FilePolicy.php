<?php
/**
 * Rules on which files may be replaced, copied, restored, or deleted, and when.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\Lock;
use OpenOptimizer\Settings\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The checks every file change goes through, for optimizing, making versions
 * in other formats, restoring and deleting:
 *
 * - Where: a path must resolve inside the uploads folder or the originals
 *   folder, after symlinks and `..`.
 * - What: an optimized file or a version must have the expected type and the
 *   same dimensions, not be animated, and be smaller (Replacer, Versions).
 * - Restoring: a file is only overwritten while it is still the one the
 *   plugin wrote.
 * - When: what may run while a job or a site-wide restore is active.
 *
 * A feature that deletes other files (such as WordPress's full-size upload
 * after scaling) adds its checks here, with SharedFiles: other attachments
 * and post content may still use the file.
 */
final class FilePolicy {

	/** Site-wide file actions checked by site_action_error(). */
	public const SITE_PURGE_ORIGINALS = 'purge_originals';
	public const SITE_DELETE_VERSIONS = 'delete_versions';
	public const SITE_RESTORE_ALL     = 'restore_all';

	/** Leaf lock serializing restore activation against new job inserts. */
	public const RESTORE_GATE_LOCK = 'restore-gate';

	/** Decisions returned by restore_decision(). */
	public const RESTORE_APPLY            = 'restore';
	public const RESTORE_ALREADY_ORIGINAL = 'already-original';
	public const RESTORE_MODIFIED         = 'modified';

	/**
	 * A version name is predictable. Only its own recorded checksum
	 * identifies a file we can replace, move or delete.
	 *
	 * @param string $path Version path.
	 * @param string $sha1 Recorded version checksum, empty if unclaimed.
	 * @return 'absent'|'owned'|'conflict'
	 */
	public static function version_status( string $path, string $sha1 ): string {
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! self::inside_uploads( $path ) ) {
			return 'conflict';
		}
		if ( ! file_exists( $path ) ) {
			return 'absent';
		}
		return '' !== $sha1 && is_file( $path ) && is_readable( $path ) && sha1_file( $path ) === $sha1 ? 'owned' : 'conflict';
	}

	/**
	 * Resolves symlinks and `..` / `.` segments in a path, even when the leaf
	 * file or intermediate folders do not exist yet (resolving the nearest
	 * existing ancestor via realpath()). Returns '' when any missing segment
	 * is a broken symlink so broken symlinks never appear inside a root.
	 *
	 * @param string $path Absolute path.
	 */
	public static function resolve_path( string $path ): string {
		if ( '' === trim( $path ) ) {
			return '';
		}
		$normalized = wp_normalize_path( $path );
		$path       = '/' === $normalized ? '/' : untrailingslashit( $normalized );
		$missing    = array();
		while ( false === realpath( $path ) && dirname( $path ) !== $path ) {
			if ( is_link( $path ) ) {
				return '';
			}
			array_unshift( $missing, wp_basename( $path ) );
			$path = dirname( $path );
		}
		if ( is_link( $path ) && false === realpath( $path ) ) {
			return '';
		}
		$real     = realpath( $path );
		$resolved = false === $real ? $path : $real;
		foreach ( $missing as $part ) {
			if ( '..' === $part ) {
				$resolved = dirname( $resolved );
			} elseif ( '.' !== $part && '' !== $part ) {
				$resolved .= '/' . $part;
			}
		}
		return wp_normalize_path( $resolved );
	}

	/**
	 * Whether `$path` resolves inside `$dir` (or equals `$dir` when
	 * `$allow_root` is true).
	 *
	 * @param string $path       Absolute path.
	 * @param string $dir        Root directory.
	 * @param bool   $allow_root Whether `$path === $dir` counts as inside.
	 */
	private static function inside_dir( string $path, string $dir, bool $allow_root = false ): bool {
		$trimmed_dir  = trim( $dir );
		$trimmed_path = trim( $path );
		if ( '' === $trimmed_dir || '' === $trimmed_path || '/' === wp_normalize_path( $trimmed_dir ) ) {
			return false;
		}
		$resolved_dir  = untrailingslashit( self::resolve_path( $dir ) );
		$resolved_path = untrailingslashit( self::resolve_path( $path ) );
		if ( '' === $resolved_dir || '' === $resolved_path ) {
			return false;
		}
		if ( $allow_root && $resolved_path === $resolved_dir ) {
			return true;
		}
		return 0 === strpos( $resolved_path, $resolved_dir . '/' );
	}

	/**
	 * Path relative to the uploads base directory, or null when `$path` lies
	 * outside it (after resolving symlinks and `..`).
	 *
	 * @param string $path Absolute path.
	 */
	public static function uploads_relative_key( string $path ): ?string {
		$basedir = (string) wp_get_upload_dir()['basedir'];
		if ( '' === trim( $basedir ) || '' === trim( $path ) || '/' === wp_normalize_path( trim( $basedir ) ) ) {
			return null;
		}
		$base = untrailingslashit( self::resolve_path( $basedir ) );
		$real = untrailingslashit( self::resolve_path( $path ) );
		if ( '' === $base || '' === $real || 0 !== strpos( $real, $base . '/' ) ) {
			return null;
		}
		return substr( $real, strlen( $base ) + 1 );
	}

	/**
	 * Whether a path resolves strictly inside the uploads directory.
	 *
	 * @param string $path Absolute path.
	 */
	public static function inside_uploads( string $path ): bool {
		return null !== self::uploads_relative_key( $path );
	}

	/**
	 * Whether a path is the originals folder or inside it.
	 *
	 * @param string $path       Absolute path.
	 * @param bool   $allow_root Whether the originals root directory itself matches.
	 */
	public static function inside_originals( string $path, bool $allow_root = true ): bool {
		return self::inside_dir( $path, OriginalStore::dir(), $allow_root );
	}

	/**
	 * Whether a file key is safe to read, move, or delete inside the originals
	 * folder: non-empty, passes WordPress path validation, and resolves
	 * strictly inside the originals directory.
	 *
	 * @param string $key File key (path relative to uploads).
	 */
	public static function is_safe_original_key( string $key ): bool {
		if ( '' === $key || 0 !== validate_file( $key ) ) {
			return false;
		}
		return self::inside_originals( OriginalStore::path( $key ), false );
	}

	/**
	 * Check the saved copy itself, not just its manifest entry.
	 *
	 * @param string $key  File key.
	 * @param string $sha1 Recorded original checksum.
	 */
	public static function matches_original( string $key, string $sha1 ): bool {
		$copy = OriginalStore::path( $key );
		return self::is_safe_original_key( $key ) && ! is_link( $copy ) && is_file( $copy ) && is_readable( $copy ) && sha1_file( $copy ) === $sha1;
	}

	/**
	 * Whether WordPress made a file from another one of the same image: a size,
	 * or a `-scaled` or `-rotated` copy. Its original can be made again, unlike
	 * that of the file it came from. A name alone doesn't say so (an image can
	 * be called `map-10x10.jpg`): the other file must be listed too.
	 *
	 * @param string   $key  File key.
	 * @param string[] $keys File keys of the same attachment, past and present.
	 */
	public static function is_generated( string $key, array $keys ): bool {
		$stem   = static fn( string $name ): string => (string) preg_replace( '/\.[^.\/]+$/', '', $name );
		$name   = $stem( $key );
		$source = (string) preg_replace( '/-\d+x\d+$/', '', $name );
		if ( $source === $name ) {
			$source = (string) preg_replace( '/-(?:scaled|rotated)$/', '', $name );
		}
		if ( $source === $name ) {
			return false;
		}
		$sources = array( $source, $source . '-scaled', $source . '-rotated' );
		foreach ( $keys as $other ) {
			if ( $other !== $key && in_array( $stem( $other ), $sources, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a file that no longer matches its records was written after them.
	 * A record is saved before its file is published, so a file older than its
	 * record is from an optimization that stopped in between: its original is
	 * still the right one. Both times are in whole seconds, so equal ones don't
	 * tell which came first and don't count. Only means something once WordPress
	 * has rebuilt the attachment's files (StaleGuard): a later write alone
	 * doesn't say whose.
	 *
	 * @param array<string, mixed> $file FileSet record, with its fingerprint.
	 */
	public static function is_rewritten( array $file ): bool {
		if ( ! $file['changed'] || ( $file['original'] && $file['original']['sha1'] === $file['fingerprint'] ) ) {
			return false;
		}
		clearstatcache( true, $file['path'] );
		return (int) filemtime( $file['path'] ) > (int) ( $file['optimized']['optimized_at'] ?? 0 );
	}

	/**
	 * Validates an uploaded optimized file or format version against the file it
	 * replaces or stands in for: exact expected MIME, identical dimensions,
	 * not animated, and strictly smaller than `$max_bytes`.
	 *
	 * @param array<string, mixed> $file          FileSet record of the target file.
	 * @param string               $upload        Path of the uploaded candidate file.
	 * @param string               $expected_mime Expected MIME type.
	 * @param int                  $max_bytes     Strict upper byte limit (candidate must be smaller).
	 * @return array{status: string, reason?: string, bytes?: int, mime?: string}
	 *         `status === 'ok'` with `bytes` and `mime` when valid, else a failure/skip outcome.
	 */
	public static function validate_upload( array $file, string $upload, string $expected_mime, int $max_bytes ): array {
		$bytes = (int) filesize( $upload );
		$cap   = max( $max_bytes, (int) Settings::get()['limits']['max_bytes'] );
		if ( $bytes <= 0 || $bytes > $cap ) {
			return self::outcome( 'skipped', 'not-smaller' );
		}
		$mime = (string) wp_get_image_mime( $upload );
		$size = '' === $mime ? false : wp_getimagesize( $upload );

		if ( $mime !== $expected_mime ) {
			return self::outcome( 'failed', 'mime-mismatch' );
		}
		if ( ! $size || (int) $size[0] !== (int) $file['width'] || (int) $size[1] !== (int) $file['height'] ) {
			return self::outcome( 'failed', 'dimensions-changed' );
		}
		if ( Support::is_animated( $upload, $mime ) ) {
			return self::outcome( 'failed', 'animated' );
		}
		if ( $bytes >= $max_bytes ) {
			return self::outcome( 'skipped', 'not-smaller' );
		}
		return array(
			'status' => 'ok',
			'bytes'  => $bytes,
			'mime'   => $mime,
		);
	}

	/**
	 * Decides whether restoring `$file` should write its original back, skip
	 * because the file on disk is already the original, or skip because
	 * another tool modified the file after optimization.
	 *
	 * @param array<string, mixed>      $file             FileSet record with `original`.
	 * @param array<string, mixed>|null $optimized_record Record from `State::get()['files'][$key]`.
	 * @return string One of RESTORE_APPLY, RESTORE_ALREADY_ORIGINAL, RESTORE_MODIFIED.
	 */
	public static function restore_decision( array $file, ?array $optimized_record ): string {
		$dest = (string) $file['path'];
		if ( ! is_file( $dest ) ) {
			return self::RESTORE_APPLY;
		}
		clearstatcache( true, $dest );
		$current = sha1_file( $dest );
		if ( ( $file['original']['sha1'] ?? null ) === $current ) {
			return self::RESTORE_ALREADY_ORIGINAL;
		}
		$written = $optimized_record['optimized_sha1'] ?? null;
		if ( null === $written || $current !== $written ) {
			return self::RESTORE_MODIFIED;
		}
		return self::RESTORE_APPLY;
	}

	/**
	 * Check live bytes again after operations that can invoke other plugins.
	 *
	 * @param string $path Upload path.
	 * @param string $sha1 Expected checksum.
	 */
	public static function matches_upload( string $path, string $sha1 ): bool {
		clearstatcache( true, $path );
		return ! is_link( $path ) && self::inside_uploads( $path ) && is_file( $path ) && is_readable( $path ) && sha1_file( $path ) === $sha1;
	}

	/**
	 * Restore-on-uninstall may purge only after every usable original is
	 * back in the attachment's restore set. A former name may have been reused.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function originals_in_place( int $attachment_id ): bool {
		$files = FileSet::with_backups( $attachment_id );
		foreach ( State::originals( $attachment_id ) as $key => $original ) {
			if ( ! isset( $files[ $key ] ) || ! self::matches_upload( $files[ $key ]['path'], $original['sha1'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Runs `$work` while holding the short-lived restore gate lock. Always a
	 * leaf lock (never acquires an attachment lock), serializing restore
	 * activation (`has_active_jobs()` + setting `RestoreAll::RUNNING`) against
	 * job admission (`restore_conflict()` + inserting into `oo_jobs`) and
	 * per-image original purges (`purge_error()` + `OriginalStore::purge()`).
	 *
	 * @template T
	 * @param callable(): T $work Work to run under the gate lock.
	 * @return T|WP_Error The work's result, or a 409 lock error.
	 */
	public static function with_restore_gate( callable $work ) {
		return Lock::with_key( self::RESTORE_GATE_LOCK, $work );
	}

	/**
	 * Returns a 409 error while a site-wide restore is in progress, or null otherwise.
	 */
	public static function restore_conflict(): ?WP_Error {
		if ( get_transient( RestoreAll::RUNNING ) ) {
			return new WP_Error( 'open_optimizer_restoring', __( 'The original images are being put back. Try again in a few minutes.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Why a job can't be started for an attachment now, or null when it can.
	 * It needs no site-wide restore running, a supported format (and not a
	 * file imported from the originals folder), and to own its shared files.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function optimize_error( int $attachment_id ): ?WP_Error {
		$restoring = self::restore_conflict();
		if ( $restoring ) {
			return $restoring;
		}
		if ( ! Support::is_supported( $attachment_id ) ) {
			return new WP_Error( 'open_optimizer_unsupported', __( 'This file type cannot be optimized.', 'open-optimizer' ), array( 'status' => 400 ) );
		}
		$owner = SharedFiles::owner( $attachment_id );
		if ( $owner !== $attachment_id ) {
			return JobService::shared_error( $owner );
		}
		return null;
	}

	/**
	 * Why an attachment's originals can't be restored now, or null when they
	 * can (called under the attachment's lock). Checks only for an active job on
	 * this attachment so RestoreAll::batch() does not block itself while
	 * RestoreAll::RUNNING is set.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function restore_error( int $attachment_id ): ?WP_Error {
		if ( JobRepository::active_job_for( $attachment_id ) ) {
			return new WP_Error( 'open_optimizer_busy', __( 'Wait for the running optimization to finish or cancel it first.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Why an attachment's originals can't be deleted now, or null when they
	 * can (called under the attachment's lock). Blocked by an active job on the
	 * attachment or an active site-wide restore.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function purge_error( int $attachment_id ): ?WP_Error {
		$error = self::restore_error( $attachment_id );
		if ( $error ) {
			return $error;
		}
		return self::restore_conflict();
	}

	/**
	 * Why a site-wide file action (purge all originals, delete all versions, or
	 * restore all originals) can't run now, or null when it can.
	 *
	 * @param string $action One of SITE_PURGE_ORIGINALS, SITE_DELETE_VERSIONS, SITE_RESTORE_ALL.
	 */
	public static function site_action_error( string $action ): ?WP_Error {
		if ( JobRepository::has_active_jobs() ) {
			return new WP_Error( 'open_optimizer_busy', __( 'Wait for running optimizations to finish or cancel them first.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		if ( self::SITE_PURGE_ORIGINALS === $action ) {
			return self::restore_conflict();
		}
		return null;
	}

	/**
	 * Standard item or version outcome without a write.
	 *
	 * @param string $status Status (`skipped` or `failed`).
	 * @param string $reason Reason code.
	 * @return array{status: string, reason: string}
	 */
	public static function outcome( string $status, string $reason ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
		);
	}
}
