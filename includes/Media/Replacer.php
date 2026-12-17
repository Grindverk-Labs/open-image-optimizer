<?php
/**
 * Validates optimized uploads and swaps them in place.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Checks an optimized file from the browser against the file it replaces,
 * then backs up the original and writes the new file atomically. Nothing is
 * written unless every check passes. The caller has already checked the
 * user, job and lease.
 */
final class Replacer {

	/**
	 * Accepts or rejects an optimized file.
	 *
	 * @param array<string, mixed> $item          Job item.
	 * @param string               $upload        Path of the uploaded optimized file.
	 * @param array<string, mixed> $options       Worker options used.
	 * @param array<string, mixed> $encoding      How the browser encoded it ({ mime, lossy, quality }), if it said.
	 * @param bool                 $may_grow      Whether other settings may make an optimized file bigger: in runs a user started.
	 * @return array{status: string, reason?: string, source_bytes?: int, optimized_bytes?: int, invalidated_versions?: string[]} Item outcome.
	 */
	public static function accept( array $item, string $upload, array $options, ?array $encoding = null, bool $may_grow = false ): array {
		$attachment_id = (int) $item['attachment_id'];
		$file          = get_post( $attachment_id ) ? FileSet::file( $attachment_id, (string) $item['file_key'] ) : null;

		// The file must be unchanged since the job started.
		if ( ! $file || $file['fingerprint'] !== $item['fingerprint'] ) {
			return FilePolicy::outcome( 'skipped', 'stale' );
		}
		// Still allowed? Originals may have been deleted since the job started.
		if ( ! $file['eligible'] ) {
			return FilePolicy::outcome( 'skipped', (string) $file['reason'] );
		}

		$source_bytes  = self::source_bytes( $file );
		$lossy         = $encoding['lossy'] ?? true;
		$settings_hash = JobService::settings_hash( $options, (string) $file['mime'], null, ! $lossy );
		// Optimized again with other settings, it may grow (a higher quality),
		// but stays smaller than its original.
		$other     = $may_grow && $file['original'] && $file['optimized'] && ( $file['optimized']['settings_hash'] ?? null ) !== $settings_hash;
		$max_bytes = $other ? $source_bytes : min( $source_bytes, (int) $file['bytes'] );
		$check     = FilePolicy::validate_upload( $file, $upload, (string) $file['mime'], $max_bytes );
		if ( 'ok' !== $check['status'] ) {
			if ( 'not-smaller' === ( $check['reason'] ?? '' ) ) {
				// The size a version beside the kept file is measured against.
				return $check + array( 'source_bytes' => $source_bytes );
			}
			return $check;
		}
		$bytes = (int) $check['bytes'];
		$mime  = (string) $check['mime'];

		$result = array(
			'source_bytes'    => $source_bytes,
			'optimized_bytes' => $bytes,
		);

		/**
		 * Filters whether an optimized file replaces the current one.
		 *
		 * @param bool                 $replace       Whether to replace.
		 * @param int                  $attachment_id Attachment ID.
		 * @param array<string, mixed> $file          FileSet record of the file being replaced.
		 * @param array<string, int>   $result        { source_bytes, optimized_bytes }.
		 */
		if ( ! apply_filters( 'open_optimizer_should_replace', true, $attachment_id, $file, $result ) ) {
			return FilePolicy::outcome( 'skipped', 'vetoed' );
		}

		if ( Settings::get()['keep_originals'] && ! OriginalStore::keep( $attachment_id, $file ) ) {
			return FilePolicy::outcome( 'failed', 'original-failed' );
		}
		$sha1 = (string) sha1_file( $upload );
		// The checksum lets Restore tell our file from a later edit of the same size.
		$record = $result + array(
			'optimized_sha1' => $sha1,
			'settings_hash'  => $settings_hash,
		);
		// Only an encoding of the file that was written describes it.
		if ( $encoding && $encoding['mime'] === $mime ) {
			$record['encoding'] = $encoding;
		}
		$invalidated = array();
		if ( ! FileStore::replace_optimized( $attachment_id, $file, $upload, $sha1, $record, $invalidated ) ) {
			return FilePolicy::outcome( 'failed', 'write-failed' );
		}

		/**
		 * Fires after a file was replaced with its optimized version.
		 *
		 * @param int                  $attachment_id Attachment ID.
		 * @param array<string, mixed> $file          FileSet record (before replacement).
		 * @param array<string, int>   $result        { source_bytes, optimized_bytes }.
		 */
		do_action( 'open_optimizer_file_replaced', $attachment_id, $file, $result );

		return array(
			'status'               => 'done',
			'invalidated_versions' => $invalidated,
		) + $result;
	}

	/**
	 * The size a file's optimization is measured against: its kept
	 * original's, or its own when there is none.
	 *
	 * @param array<string, mixed> $file From FileSet::file().
	 */
	public static function source_bytes( array $file ): int {
		return $file['original'] ? (int) $file['original']['bytes'] : (int) $file['bytes'];
	}
}
