<?php
/**
 * Working with Super Page Cache.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Super Page Cache sends a one-year `immutable` header for images, which its
 * Cloudflare rule respects, so files changed at the same URLs are purged. Its
 * `swcfpc_purge_cache` action purges the URLs it is given from Cloudflare and
 * its other caches, and drops URLs on other hosts.
 *
 * Other cache plugins cache pages only (LiteSpeed Cache's purge tags pages,
 * not files) or can listen to `open_optimizer_purge_cache` themselves.
 */
final class SuperPageCache implements Integration {

	/**
	 * Hooks the plugin's purge action.
	 */
	public static function register(): void {
		add_action( 'open_optimizer_purge_cache', array( self::class, 'purge' ), 10, 2 );
	}

	/**
	 * Asks Super Page Cache to purge the changed files.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $urls          Changed file URLs.
	 */
	public static function purge( int $attachment_id, array $urls ): void {
		// An empty list would purge the whole site.
		if ( ! $urls || ! has_action( 'swcfpc_purge_cache' ) ) {
			return;
		}
		do_action( 'swcfpc_purge_cache', array_values( $urls ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Super Page Cache's action.
	}
}
