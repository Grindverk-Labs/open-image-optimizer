<?php
/**
 * Purging other plugins' caches after files change.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Integrations\SuperPageCache;
use OpenOptimizer\Media\Disk;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Integrations\SuperPageCache
 */
class SuperPageCacheTest extends WP_UnitTestCase {

	/**
	 * What Super Page Cache's action was given, per call.
	 *
	 * @var array<int, mixed>
	 */
	private array $purged = array();

	/**
	 * Listens to Super Page Cache's action as the plugin does.
	 */
	private function listen(): void {
		add_action(
			'swcfpc_purge_cache', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Super Page Cache's action.
			function ( $urls ): void {
				$this->purged[] = $urls;
			},
			PHP_INT_MAX
		);
	}

	public function test_the_listener_is_hooked(): void {
		$this->assertSame( 10, has_action( 'open_optimizer_purge_cache', array( SuperPageCache::class, 'purge' ) ) );
	}

	public function test_super_page_cache_purges_the_changed_urls(): void {
		$this->listen();

		Disk::purge_cache( 7, array( '2026/11/a.jpg', '2026/11/a-300x200.jpg' ) );

		$base = wp_get_upload_dir()['baseurl'];
		$this->assertSame( array( array( "$base/2026/11/a.jpg", "$base/2026/11/a-300x200.jpg" ) ), $this->purged );
	}

	public function test_an_empty_list_is_never_passed_on(): void {
		// Super Page Cache purges the whole site for an empty list.
		$this->listen();

		SuperPageCache::purge( 7, array() );

		$this->assertSame( array(), $this->purged );
	}

	public function test_nothing_is_fired_without_super_page_cache(): void {
		$fired = did_action( 'swcfpc_purge_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Super Page Cache's action.

		SuperPageCache::purge( 7, array( 'https://example.org/a.jpg' ) );

		$this->assertSame( $fired, did_action( 'swcfpc_purge_cache' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Super Page Cache's action.
	}
}
