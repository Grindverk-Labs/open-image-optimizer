<?php
/**
 * The row under Image sizes on Settings › Media.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\BulkPage;
use OpenOptimizer\Admin\MediaSettings;
use OpenOptimizer\Admin\Setup;
use OpenOptimizer\Capabilities;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Admin\MediaSettings
 */
class MediaSettingsTest extends WP_UnitTestCase {

	public function tear_down(): void {
		global $wp_settings_fields;
		unset( $wp_settings_fields['media']['default']['open-optimizer-image-sizes'] );
		parent::tear_down();
	}

	/**
	 * Whether the row is registered after add_field() for the current user.
	 */
	private function added(): bool {
		global $wp_settings_fields;
		unset( $wp_settings_fields['media']['default']['open-optimizer-image-sizes'] );
		MediaSettings::add_field();
		return isset( $wp_settings_fields['media']['default']['open-optimizer-image-sizes'] );
	}

	public function test_the_row_is_for_users_who_can_run_bulk(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $this->added() );

		$map = static function ( $map ) {
			$map[ Capabilities::OPTIMIZE ] = 'do_not_allow';
			return $map;
		};
		add_filter( 'open_optimizer_capability_map', $map );
		try {
			$this->assertFalse( $this->added() );
		} finally {
			remove_filter( 'open_optimizer_capability_map', $map );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertFalse( $this->added() );
	}

	public function test_the_row_links_to_bulk_and_settings(): void {
		ob_start();
		MediaSettings::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Changing the dimensions of a size above applies only to new uploads.', $html );
		$this->assertStringContainsString( '<a href="' . esc_url( BulkPage::url() ) . '">Bulk Optimize</a>', $html );
		$this->assertStringContainsString( '<a href="' . esc_url( Setup::url() ) . '">Settings › Image Optimizer</a>', $html );
	}
}
