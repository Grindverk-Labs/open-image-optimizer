<?php
/**
 * Attachments that share their files.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Some plugins give several attachments the same files: Polylang's media
 * translations, Real Media Library's shortcuts, duplicators. Records are
 * kept per attachment but original copies per file, so only one of them,
 * the owner, optimizes the files and keeps their copies: the oldest
 * attachment with the same `_wp_attached_file`.
 *
 * The lookup reads an unindexed meta value (as core's
 * attachment_url_to_postid() does), so it runs when work starts or an
 * attachment is deleted, not when status is shown.
 */
final class SharedFiles {

	/**
	 * The attachment that optimizes this attachment's files: itself, unless
	 * an older attachment has the same file.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function owner( int $attachment_id ): int {
		$others = self::others( $attachment_id );
		return $others ? min( min( $others ), $attachment_id ) : $attachment_id;
	}

	/**
	 * The attachment that takes over a deleted attachment's records and
	 * copies: the oldest other one with the same file, or 0.
	 *
	 * @param int   $attachment_id Attachment being deleted.
	 * @param int[] $excluding     Attachments also being deleted.
	 */
	public static function heir( int $attachment_id, array $excluding = array() ): int {
		$others = array_diff( self::others( $attachment_id ), $excluding );
		return $others ? (int) min( $others ) : 0;
	}

	/**
	 * Other attachments whose stored attached file is this attachment's.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[]
	 */
	private static function others( int $attachment_id ): array {
		global $wpdb;
		// Read through filters: Real Media Library reports its source's file for a shortcut.
		// The candidates are raw rows, so a shortcut (which has no row of its own) finds its
		// source but not the reverse. That is safe: RML deletes a source's shortcuts with it,
		// so a shortcut never needs to inherit.
		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $file ) {
			return array();
		}
		// BINARY: the default collations ignore case, but Photo.jpg and photo.jpg are different files on most servers.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Changes with every upload; read when work starts.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE m.meta_key = '_wp_attached_file' AND m.meta_value = BINARY %s AND p.post_type = 'attachment' AND p.ID <> %d",
				$file,
				$attachment_id
			)
		);
		return array_map( 'intval', $ids );
	}
}
