<?php
/**
 * Purging other plugins' caches after files change at the same URLs.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to `open_optimizer_purge_cache` for cache plugins that keep image
 * files and have a public way to purge them by URL. Others cache pages only
 * (LiteSpeed Cache's purge tags pages, not files) or can listen to the
 * action themselves.
 *
 * Super Page Cache sends a one-year `immutable` header for images, which its
 * Cloudflare rule respects. Its `swcfpc_purge_cache` action purges the URLs
 * it is given from Cloudflare and its other caches, and drops URLs on other
 * hosts.
 */
final class Caches {

	/**
	 * Hooks the listeners.
	 */
	public static function register(): void {
		add_action( 'open_optimizer_purge_cache', array( self::class, 'super_page_cache' ), 10, 2 );
	}

	/**
	 * Asks Super Page Cache to purge the changed files.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $urls          Changed file URLs.
	 */
	public static function super_page_cache( int $attachment_id, array $urls ): void {
		// An empty list would purge the whole site.
		if ( ! $urls || ! has_action( 'swcfpc_purge_cache' ) ) {
			return;
		}
		do_action( 'swcfpc_purge_cache', array_values( $urls ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Super Page Cache's action.
	}
}
