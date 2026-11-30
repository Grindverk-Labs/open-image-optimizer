<?php
/**
 * Validates optimized uploads and swaps them in place.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Replace;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Media\Disk;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\Support;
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
	 * @param string               $settings_hash Hash of the worker options used.
	 * @param array<string, mixed> $encoding      How the browser encoded it ({ mime, lossy, quality }), if it said.
	 * @return array{status: string, reason?: string, source_bytes?: int, optimized_bytes?: int} Item outcome.
	 */
	public static function accept( array $item, string $upload, string $settings_hash, ?array $encoding = null ): array {
		$attachment_id = (int) $item['attachment_id'];
		$file          = get_post( $attachment_id ) ? FileSet::file( $attachment_id, (string) $item['file_key'] ) : null;

		// The file must be unchanged since the job started.
		if ( ! $file || $file['fingerprint'] !== $item['fingerprint'] ) {
			return self::outcome( 'skipped', 'stale' );
		}
		// Still allowed? Original copies may have been deleted since the job started.
		if ( ! $file['eligible'] ) {
			return self::outcome( 'skipped', (string) $file['reason'] );
		}

		$source_bytes = self::source_bytes( $file );
		$bytes        = (int) filesize( $upload );
		$mime         = (string) wp_get_image_mime( $upload );
		$size         = '' === $mime ? false : wp_getimagesize( $upload );

		if ( $mime !== $file['mime'] ) {
			return self::outcome( 'failed', 'mime-mismatch' );
		}
		if ( ! $size || (int) $size[0] !== $file['width'] || (int) $size[1] !== $file['height'] ) {
			return self::outcome( 'failed', 'dimensions-changed' );
		}
		if ( Support::is_animated( $upload, $mime ) ) {
			return self::outcome( 'failed', 'animated' );
		}
		if ( $bytes <= 0 || $bytes >= $source_bytes || $bytes >= (int) $file['bytes'] ) {
			// The size a copy beside the kept file is measured against.
			return self::outcome( 'skipped', 'not-smaller' ) + array( 'source_bytes' => $source_bytes );
		}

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
			return self::outcome( 'skipped', 'vetoed' );
		}

		if ( Settings::get()['keep_originals'] && ! OriginalStore::keep( $attachment_id, $file ) ) {
			return self::outcome( 'failed', 'original-failed' );
		}
		$sha1 = (string) sha1_file( $upload );
		if ( ! Disk::replace( $upload, $file['path'], $sha1 ) ) {
			return self::outcome( 'failed', 'write-failed' );
		}

		Disk::update_filesizes( $attachment_id, array( $file['key'] ) );
		// The checksum lets Restore tell our file from a later edit of the same size.
		$record = $result + array(
			'optimized_sha1' => $sha1,
			'settings_hash'  => $settings_hash,
		);
		// Only an encoding of the file that was written describes it.
		if ( $encoding && $encoding['mime'] === $mime ) {
			$record['encoding'] = $encoding;
		}
		State::record_file( $attachment_id, $file['key'], $record );

		/**
		 * Fires after a file was replaced with its optimized version.
		 *
		 * @param int                  $attachment_id Attachment ID.
		 * @param array<string, mixed> $file          FileSet record (before replacement).
		 * @param array<string, int>   $result        { source_bytes, optimized_bytes }.
		 */
		do_action( 'open_optimizer_file_replaced', $attachment_id, $file, $result );

		return array( 'status' => 'done' ) + $result;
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

	/**
	 * An item outcome without a replacement.
	 *
	 * @param string $status Item status.
	 * @param string $reason Reason code.
	 * @return array{status: string, reason: string}
	 */
	private static function outcome( string $status, string $reason ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
		);
	}
}
