<?php
/**
 * The Bulk page's bulk action and selection.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\BulkPage;
use OpenOptimizer\Capabilities;
use OpenOptimizer\Install\Installer;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Admin\BulkPage
 */
class BulkPageTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
	}

	public function test_the_media_list_action_is_for_managers_and_carries_the_selection(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertArrayNotHasKey( BulkPage::ACTION, BulkPage::add_bulk_action( array() ) );
		$this->assertSame( 'core', BulkPage::handle_bulk_action( 'core', BulkPage::ACTION, array( 1 ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertArrayHasKey( BulkPage::ACTION, BulkPage::add_bulk_action( array() ) );
		$this->assertSame( 'core', BulkPage::handle_bulk_action( 'core', 'delete', array( 1 ) ) );
		$this->assertSame( BulkPage::url() . '&ids=4,7', BulkPage::handle_bulk_action( 'core', BulkPage::ACTION, array( 4, 7 ) ) );
	}

	public function test_managers_who_cannot_optimize_get_no_page_or_action(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$map = static function ( $map ) {
			$map[ Capabilities::OPTIMIZE ] = 'do_not_allow';
			return $map;
		};
		add_filter( 'open_optimizer_capability_map', $map );
		try {
			$this->assertFalse( BulkPage::allowed() );
			$this->assertArrayNotHasKey( BulkPage::ACTION, BulkPage::add_bulk_action( array() ) );
			$this->assertSame( 'core', BulkPage::handle_bulk_action( 'core', BulkPage::ACTION, array( 1 ) ) );
		} finally {
			remove_filter( 'open_optimizer_capability_map', $map );
		}
		$this->assertTrue( BulkPage::allowed() );
	}

	public function test_the_selection_keeps_supported_images_only(): void {
		$jpeg        = $this->upload( 'photo.jpg' );
		$text        = self::factory()->attachment->create( array( 'post_mime_type' => 'text/plain' ) );
		$_GET['ids'] = "$jpeg,$text,$jpeg,abc";
		try {
			$this->assertSame( array( $jpeg ), BulkPage::selection() );
		} finally {
			unset( $_GET['ids'] );
		}
	}
}
