<?php
/**
 * The setup page's notices after saving.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\Setup;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Admin\Setup
 */
class SetupTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		unset( $_GET[ Setup::CONFIRMED_ARG ] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * The notices the page prints.
	 */
	private function notices(): string {
		ob_start();
		Setup::notice();
		return (string) ob_get_clean();
	}

	public function test_the_first_confirmation_is_confirmed_on_the_page_only(): void {
		Settings::update( array( 'setup_complete' => true ) );
		$_GET[ Setup::CONFIRMED_ARG ] = '1';

		set_current_screen( 'settings_page_' . Setup::PAGE );
		$html = $this->notices();
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'is-dismissible', $html );
		$this->assertStringContainsString( 'Settings confirmed. New uploads will be optimized as configured.', $html );
		$this->assertStringContainsString( '<a href="' . esc_url( admin_url( 'upload.php' ) ) . '">Go to the Media Library</a>', $html );

		set_current_screen( 'dashboard' );
		$this->assertSame( '', $this->notices() );
	}

	public function test_a_visit_without_the_arg_shows_nothing(): void {
		Settings::update( array( 'setup_complete' => true ) );
		set_current_screen( 'settings_page_' . Setup::PAGE );
		$this->assertSame( '', $this->notices() );
	}

	public function test_the_arg_alone_does_not_confirm_unconfirmed_settings(): void {
		$_GET[ Setup::CONFIRMED_ARG ] = '1';
		set_current_screen( 'settings_page_' . Setup::PAGE );
		$this->assertSame( '', $this->notices() );

		// Elsewhere the reminder stays.
		set_current_screen( 'dashboard' );
		$this->assertStringContainsString( 'will not optimize anything until its settings are confirmed', $this->notices() );
	}

	public function test_core_removes_the_arg_from_the_address(): void {
		// Registered for admin requests only; WordPress restores hooks after each test.
		Setup::register();
		$this->assertContains( Setup::CONFIRMED_ARG, wp_removable_query_args() );
		$this->assertContains( 'updated', wp_removable_query_args() );
	}
}
