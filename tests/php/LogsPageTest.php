<?php
/**
 * The Log page's records per page (Screen Options).
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\LogsPage;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Admin\LogsPage
 */
class LogsPageTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
	}

	public function test_saving_keeps_the_value_within_what_the_log_serves(): void {
		$this->assertSame( 20, LogsPage::save_per_page( false, LogsPage::PER_PAGE, '20' ) );
		$this->assertSame( 100, LogsPage::save_per_page( false, LogsPage::PER_PAGE, '500' ) );
		$this->assertFalse( LogsPage::save_per_page( false, LogsPage::PER_PAGE, '0' ) );
		$this->assertFalse( LogsPage::save_per_page( false, LogsPage::PER_PAGE, 'abc' ) );
	}

	public function test_the_page_size_is_the_users_choice_or_50(): void {
		$this->assertSame( 50, LogsPage::per_page() );

		update_user_meta( get_current_user_id(), LogsPage::PER_PAGE, 20 );
		$this->assertSame( 20, LogsPage::per_page() );

		$filter = static fn() => 1000;
		add_filter( LogsPage::PER_PAGE, $filter );
		$this->assertSame( 100, LogsPage::per_page(), 'The filter is limited to what the log serves.' );
		remove_filter( LogsPage::PER_PAGE, $filter );
	}

	public function test_the_screen_options_field_shows_the_same_bounded_value(): void {
		LogsPage::register();
		// What WP_Screen::render_per_page_options() applies to fill the field.
		$filter = static fn() => 1000;
		add_filter( LogsPage::PER_PAGE, $filter, 99 );
		$this->assertSame( 100, apply_filters( 'open_optimizer_logs_per_page', 50 ) );
		remove_filter( LogsPage::PER_PAGE, $filter, 99 );
		$this->assertSame( 1, apply_filters( 'open_optimizer_logs_per_page', 0 ) );
	}
}
