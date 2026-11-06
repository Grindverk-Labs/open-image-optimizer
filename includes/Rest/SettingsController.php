<?php
/**
 * Settings REST endpoints.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Settings\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * GET/POST open-optimizer/v1/settings and POST open-optimizer/v1/setup.
 */
final class SettingsController {

	public const NAMESPACE = 'open-optimizer/v1';

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/setup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'complete_setup' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Permission callback.
	 */
	public function can_manage(): bool {
		return current_user_can( Capabilities::MANAGE );
	}

	/**
	 * Returns current settings.
	 */
	public function get_settings(): WP_REST_Response {
		return new WP_REST_Response( Settings::get() );
	}

	/**
	 * Saves a partial settings update. setup_complete can only be set through
	 * the setup endpoint.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error The saved settings, before the filter.
	 */
	public function update_settings( WP_REST_Request $request ) {
		$changes = (array) $request->get_json_params();
		unset( $changes['setup_complete'] );
		return $this->save( $changes );
	}

	/**
	 * Saves the confirmed setup choices and enables automatic processing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error The saved settings, before the filter.
	 */
	public function complete_setup( WP_REST_Request $request ) {
		$changes                   = (array) $request->get_json_params();
		$changes['setup_complete'] = true;
		return $this->save( $changes );
	}

	/**
	 * Saves changes unless they would take managing away from the user
	 * saving them.
	 *
	 * @param array<string, mixed> $changes Changes.
	 * @return WP_REST_Response|WP_Error
	 */
	private function save( array $changes ) {
		$manage = $changes['capabilities']['manage'] ?? null;
		if ( is_string( $manage ) && ! current_user_can( sanitize_key( $manage ) ) ) {
			return new WP_Error(
				'open_optimizer_lockout',
				__( 'You cannot choose a capability for managing the plugin that you do not have yourself.', 'open-optimizer' ),
				array( 'status' => 400 )
			);
		}
		Settings::update( $changes );
		return new WP_REST_Response( Settings::stored() );
	}
}
