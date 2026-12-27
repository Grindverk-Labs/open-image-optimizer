<?php
/**
 * Media Library integration tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\Assets;
use OpenOptimizer\Admin\MediaIntegration;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Admin\MediaIntegration
 * @covers \OpenOptimizer\Admin\Assets::limits
 */
class MediaIntegrationTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_container_embeds_status_without_fingerprints(): void {
		$id   = $this->upload( 'photo.jpg' );
		$html = MediaIntegration::container( $id, 'column' );

		$this->assertMatchesRegularExpression( '/data-attachment-id="' . $id . '"/', $html );
		preg_match( '/data-status="([^"]+)"/', $html, $match );
		$status = json_decode( html_entity_decode( $match[1] ), true );
		$this->assertSame( $id, $status['id'] );
		$this->assertTrue( $status['supported'] );
		$this->assertStringNotContainsString( 'data-status', MediaIntegration::container( $id, 'modal' ), 'The modal fetches fresh status.' );
	}

	public function test_no_container_for_unsupported_or_uneditable_items(): void {
		$gif = self::factory()->attachment->create( array( 'post_mime_type' => 'image/gif' ) );
		$this->assertSame( '', MediaIntegration::container( $gif, 'column' ) );

		$id = $this->upload( 'photo.jpg' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( '', MediaIntegration::container( $id, 'column' ) );
	}

	public function test_modal_field_is_skipped_on_the_edit_screen(): void {
		global $pagenow;
		$id   = $this->upload( 'photo.jpg' );
		$post = get_post( $id );

		$pagenow = 'admin-ajax.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the request.
		$this->assertArrayHasKey( 'open_optimizer', MediaIntegration::add_modal_field( array(), $post ) );

		$pagenow = 'post.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the request.
		$this->assertSame( array(), MediaIntegration::add_modal_field( array(), $post ), 'The meta box covers the edit screen.' );
	}

	public function test_column_is_added_for_users_who_can_optimize(): void {
		$this->assertArrayHasKey( MediaIntegration::COLUMN, MediaIntegration::add_column( array() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( array(), MediaIntegration::add_column( array() ) );
	}

	public function test_cache_notice_shows_once(): void {
		MediaIntegration::remember_cache_notice();

		ob_start();
		MediaIntegration::cache_notice();
		$first = (string) ob_get_clean();
		ob_start();
		MediaIntegration::cache_notice();
		$second = (string) ob_get_clean();

		$this->assertStringContainsString( 'purge it to serve the smaller files', $first );
		$this->assertSame( '', $second );
	}

	public function test_cache_notice_waits_while_the_block_editor_hides_notices(): void {
		MediaIntegration::remember_cache_notice();
		$notice = static function (): string {
			ob_start();
			MediaIntegration::cache_notice();
			return (string) ob_get_clean();
		};

		set_current_screen( 'post' );
		get_current_screen()->is_block_editor( true );
		$editor = $notice();
		get_current_screen()->is_block_editor( false );
		set_current_screen( 'dashboard' );
		$dashboard = $notice();
		set_current_screen( 'front' );

		$this->assertSame( '', $editor );
		$this->assertStringContainsString( 'purge it to serve the smaller files', $dashboard );
	}

	public function test_the_panel_gets_the_limits_it_names(): void {
		Settings::update(
			array(
				'limits' => array(
					'max_bytes'      => 10 * MB_IN_BYTES,
					'max_megapixels' => 30,
				),
			)
		);
		$this->assertSame(
			array(
				'maxBytes'      => 10 * MB_IN_BYTES,
				'maxMegapixels' => 30,
			),
			Assets::limits()
		);

		wp_deregister_script( 'open-optimizer-media' ); // Enqueued once per request.
		MediaIntegration::enqueue();
		$inline = implode( '', (array) wp_scripts()->get_data( 'open-optimizer-media', 'before' ) );
		wp_deregister_script( 'open-optimizer-media' );
		$this->assertStringContainsString( '"limits":{"maxBytes":' . ( 10 * MB_IN_BYTES ) . ',"maxMegapixels":30}', $inline );
		// And the qualities "Compare with original" starts from.
		$this->assertStringContainsString( '"quality":{"jpeg":82,"webp":80,', $inline );
	}

	public function test_grid_support_flag_matches_support_and_requires_bulk_permission(): void {
		$jpeg = $this->upload( 'photo.jpg' );
		$gif  = self::factory()->attachment->create( array( 'post_mime_type' => 'image/gif' ) );
		$copy = $this->upload( 'photo.jpg' );
		update_attached_file( $copy, OriginalStore::dir() . '/photo.jpg' );

		$this->assertTrue( MediaIntegration::add_grid_support_flag( array(), get_post( $jpeg ) )['openOptimizerSupported'] );
		$this->assertFalse( MediaIntegration::add_grid_support_flag( array(), get_post( $gif ) )['openOptimizerSupported'] );
		$this->assertFalse( MediaIntegration::add_grid_support_flag( array(), get_post( $copy ) )['openOptimizerSupported'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertArrayNotHasKey( 'openOptimizerSupported', MediaIntegration::add_grid_support_flag( array(), get_post( $jpeg ) ) );
	}
}
