<?php
/**
 * Settings REST endpoint tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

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
				$settings['metadata']['embedded'][] = 'xmp:filtered';
				return $settings;
			}
		);

		$response = $this->request( 'POST', '/settings', array( 'metadata' => array( 'embedded' => array( 'exif:Copyright', ' bad key!', '' ) ) ) );

		$this->assertSame( array( 'exif:Copyright', 'badkey' ), $response->get_data()['metadata']['embedded'] );
		$this->assertContains( 'xmp:filtered', Settings::get()['metadata']['embedded'], 'The filter still applies.' );
	}
}
