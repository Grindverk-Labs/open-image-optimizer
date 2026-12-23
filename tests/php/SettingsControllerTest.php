<?php
/**
 * Settings REST endpoint tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Settings\Settings;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Rest\SettingsController
 */
class SettingsControllerTest extends WP_UnitTestCase {

	private function request( string $method, string $route, array $body = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/open-optimizer/v1' . $route );
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $body ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_editors_cannot_read_settings(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->request( 'GET', '/settings' )->get_status() );
	}

	public function test_settings_update_cannot_complete_setup(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->request(
			'POST',
			'/settings',
			array(
				'setup_complete' => true,
				'automatic'      => false,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( Settings::is_setup_complete() );
		$this->assertFalse( Settings::get()['automatic'] );
	}

	public function test_setup_endpoint_confirms_settings(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->request( 'POST', '/setup', array( 'quality' => array( 'jpeg' => 70 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( Settings::is_setup_complete() );
		$this->assertSame( 70, Settings::get()['quality']['jpeg'] );
	}

	public function test_managing_cannot_be_given_to_a_capability_the_user_lacks(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->request( 'POST', '/settings', array( 'capabilities' => array( 'manage' => 'open_optimizer_nobody' ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'open_optimizer_lockout', $response->get_data()['code'] );
		$this->assertSame( 'manage_options', Settings::get()['capabilities']['manage'] );

		$response = $this->request(
			'POST',
			'/setup',
			array(
				'capabilities' => array(
					'manage'   => 'edit_others_posts',
					'optimize' => 'edit_posts',
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'edit_others_posts', Settings::get()['capabilities']['manage'] );
		$this->assertSame( 'edit_posts', Settings::get()['capabilities']['optimize'] );
	}

	public function test_saving_answers_with_the_stored_settings_not_the_filtered_ones(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter(
			'open_optimizer_settings',
			static function ( $settings ) {
				$settings['quality']['webp'] = 55;
				return $settings;
			}
		);

		$response = $this->request( 'POST', '/settings', array( 'quality' => array( 'webp' => 70 ) ) );

		$this->assertSame( 70, $response->get_data()['quality']['webp'] );
		$this->assertSame( 55, Settings::get()['quality']['webp'], 'The filter still applies.' );
	}

	public function test_posting_metadata_saves_and_returns_none(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->request(
			'POST',
			'/settings',
			array(
				'metadata' => array(
					'mode'     => 'all',
					'keep_icc' => false,
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'metadata', $response->get_data() );
		$this->assertArrayNotHasKey( 'metadata', get_option( Settings::OPTION ) );
		$this->assertArrayNotHasKey( 'metadata', $this->request( 'GET', '/settings' )->get_data() );
	}

	public function test_a_user_who_manages_through_the_capability_map_can_save(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$map = static function ( $map ) {
			$map[ Capabilities::MANAGE ] = 'edit_others_posts';
			return $map;
		};
		add_filter( 'open_optimizer_capability_map', $map );

		// The screen sends the stored manage capability back unchanged.
		$response = $this->request(
			'POST',
			'/settings',
			array(
				'automatic'    => false,
				'capabilities' => array( 'manage' => 'manage_options' ),
			)
		);
		remove_filter( 'open_optimizer_capability_map', $map );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( Settings::stored()['automatic'] );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public function malformed_capabilities(): array {
		return array(
			'number'            => array( array( 'manage' => 123 ) ),
			'list'              => array( array( 'manage' => array( 1 ) ) ),
			'empty'             => array( array( 'optimize' => '!!' ) ),
			'not a map'         => array( 'manage_options' ),
			'own manage'        => array( array( 'manage' => Capabilities::MANAGE ) ),
			'own optimize'      => array( array( 'optimize' => Capabilities::OPTIMIZE ) ),
			'own view all logs' => array( array( 'view_all_logs' => Capabilities::VIEW_ALL_LOGS ) ),
			'meta edit_post'    => array( array( 'manage' => 'edit_post' ) ),
			'meta do_not_allow' => array( array( 'optimize' => 'do_not_allow' ) ),
		);
	}

	/**
	 * @dataProvider malformed_capabilities
	 *
	 * @param mixed $capabilities Capabilities sent.
	 */
	public function test_capabilities_that_are_not_names_are_refused( $capabilities ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->request( 'POST', '/settings', array( 'capabilities' => $capabilities ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( Settings::defaults()['capabilities'], Settings::stored()['capabilities'] );
	}

	public function test_reading_returns_the_stored_settings_like_saving(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter(
			'open_optimizer_settings',
			static function ( $settings ) {
				$settings['quality']['webp'] = 55;
				return $settings;
			}
		);

		$this->assertSame( 80, $this->request( 'GET', '/settings' )->get_data()['quality']['webp'] );
	}
}
