<?php
/**
 * Capability mapping tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Capabilities
 */
class CapabilitiesTest extends WP_UnitTestCase {

	public function test_administrator_has_all_plugin_capabilities(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( current_user_can( Capabilities::MANAGE ) );
		$this->assertTrue( current_user_can( Capabilities::OPTIMIZE ) );
		$this->assertTrue( current_user_can( Capabilities::VIEW_ALL_LOGS ) );
	}

	public function test_author_optimizes_only_own_media(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$own    = self::factory()->attachment->create( array( 'post_author' => $author ) );
		$theirs = self::factory()->attachment->create( array( 'post_author' => $other ) );
		wp_set_current_user( $author );

		$this->assertFalse( current_user_can( Capabilities::MANAGE ) );
		$this->assertFalse( current_user_can( Capabilities::VIEW_ALL_LOGS ) );
		$this->assertTrue( current_user_can( Capabilities::OPTIMIZE ) );
		$this->assertTrue( current_user_can( Capabilities::OPTIMIZE, $own ) );
		$this->assertFalse( current_user_can( Capabilities::OPTIMIZE, $theirs ) );
	}

	public function test_subscriber_cannot_optimize(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( current_user_can( Capabilities::OPTIMIZE ) );
	}

	public function test_mapping_is_configurable(): void {
		Settings::update( array( 'capabilities' => array( 'optimize' => 'edit_others_posts' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertFalse( current_user_can( Capabilities::OPTIMIZE ) );
	}
}
