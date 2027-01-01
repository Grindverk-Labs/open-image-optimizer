<?php
/**
 * How the integrations with other plugins are put together.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Integrations\Integration;
use OpenOptimizer\Integrations\LiteSpeedCache;
use OpenOptimizer\Integrations\ModernImageFormats;
use OpenOptimizer\Integrations\Registry;
use OpenOptimizer\Integrations\SuperPageCache;
use OpenOptimizer\Integrations\WooCommerce;
use OpenOptimizer\Integrations\WpOffloadMedia;
use OpenOptimizer\Media\Versions;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Integrations\Registry
 * @covers \OpenOptimizer\Integrations\ModernImageFormats
 * @covers \OpenOptimizer\Integrations\WooCommerce
 */
class IntegrationsTest extends WP_UnitTestCase {

	public function test_every_integration_is_listed_once(): void {
		$classes = array();
		foreach ( (array) glob( OPEN_OPTIMIZER_DIR . 'includes/Integrations/*.php' ) as $file ) {
			$class = 'OpenOptimizer\\Integrations\\' . basename( (string) $file, '.php' );
			if ( is_subclass_of( $class, Integration::class ) ) {
				$classes[] = $class;
			}
		}
		$this->assertNotEmpty( $classes );
		$this->assertEqualsCanonicalizing( $classes, array_merge( Registry::AT_LOAD, Registry::AT_BOOT ) );
	}

	public function test_the_first_list_is_hooked_as_the_plugin_file_loads(): void {
		// Media Cleaner reads its list in a plugins_loaded callback that runs
		// before ours, and uninstall.php loads the file without booting.
		$source = (string) file_get_contents( OPEN_OPTIMIZER_DIR . 'open-image-optimizer.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$this->assertStringContainsString( "\nOpenOptimizer\\Integrations\\Registry::load();", $source );
	}

	public function test_uninstalling_purges_and_keeps_rescaling_out_but_leaves_offloading_alone(): void {
		// Putting originals back during uninstall saves metadata. LiteSpeed's
		// filter would move files then; and WpOffloadMedia would hold the
		// upload back for an image with an unfinished job.
		$this->assertContains( LiteSpeedCache::class, Registry::AT_LOAD );
		$this->assertContains( SuperPageCache::class, Registry::AT_LOAD );
		$this->assertContains( WpOffloadMedia::class, Registry::AT_BOOT );
	}

	public function test_a_site_can_change_what_modern_image_formats_answers(): void {
		$this->assertSame( 1, has_filter( 'open_optimizer_versions_blocked', array( ModernImageFormats::class, 'block_versions' ) ) );
		$this->assertFalse( ModernImageFormats::block_versions( false ), 'Not active.' );
		$this->assertTrue( ModernImageFormats::block_versions( true ), 'Another answer stands.' );

		add_filter( 'open_optimizer_versions_blocked', '__return_true', 1 );
		$this->assertTrue( Versions::blocked() );
		add_filter( 'open_optimizer_versions_blocked', '__return_false' );
		$this->assertFalse( Versions::blocked() );
	}

	public function test_nothing_turns_webp_on_inside_an_order_email(): void {
		$ask    = static fn(): bool => (bool) apply_filters( 'open_optimizer_deliver_versions', true, 1, '<img>', 'the_content' );
		$inside = null;
		add_filter( 'open_optimizer_deliver_versions', '__return_true', 100 );
		add_action(
			'woocommerce_email_order_details', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's action.
			static function () use ( $ask, &$inside ): void {
				$inside = $ask();
			}
		);

		do_action( 'woocommerce_email_order_details' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's action.

		$this->assertFalse( $inside );
		$this->assertTrue( $ask(), 'Elsewhere the answer stands.' );
		$this->assertSame( PHP_INT_MAX, has_filter( 'open_optimizer_deliver_versions', array( WooCommerce::class, 'leave_out_emails' ) ) );
	}
}
