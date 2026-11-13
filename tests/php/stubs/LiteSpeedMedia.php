<?php
/**
 * Stand-in for LiteSpeed Cache's media class, named as LiteSpeed names it.
 *
 * @package OpenOptimizer
 */

namespace LiteSpeed; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- LiteSpeed's own namespace.

/**
 * Records the attachments its rescale filter was asked about.
 */
class Media {

	/**
	 * Attachment IDs the filter ran for.
	 *
	 * @var int[]
	 */
	public array $calls = array();

	/**
	 * Same signature as LiteSpeed's `wp_update_attachment_metadata` filter.
	 *
	 * @param mixed $metadata      Metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return mixed
	 */
	public function rescale_ori( $metadata, $attachment_id ) {
		$this->calls[] = (int) $attachment_id;
		return $metadata;
	}
}
