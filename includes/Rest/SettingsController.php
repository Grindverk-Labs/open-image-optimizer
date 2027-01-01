<?php
/**
 * Settings REST endpoints.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Plugin;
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

	/**
	 * Core meta capabilities that require an object ID (plus do_not_allow) and
	 * cannot be used as primitive capability targets.
	 */
	private const DISALLOWED_CAPS = array(
		'do_not_allow',
		'edit_post',
		'delete_post',
		'read_post',
		'publish_post',
		'edit_page',
		'delete_page',
		'read_page',
		'edit_comment',
		'edit_user',
		'delete_user',
		'promote_user',
		'remove_user',
		'edit_term',
		'delete_term',
		'assign_term',
		'delete_site',
		'edit_post_meta',
		'delete_post_meta',
		'add_post_meta',
		'edit_comment_meta',
		'delete_comment_meta',
		'add_comment_meta',
		'edit_term_meta',
		'delete_term_meta',
		'add_term_meta',
		'edit_user_meta',
		'delete_user_meta',
		'add_user_meta',
	);

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			Plugin::REST_NAMESPACE,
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
			Plugin::REST_NAMESPACE,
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
	 * Returns the saved settings, before the filter: what a client edits and
	 * sends back, so values a filter adds aren't saved with them.
	 */
	public function get_settings(): WP_REST_Response {
		return new WP_REST_Response( Settings::stored() );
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
	 * saving them. Only a change to the manage capability is checked: a user
	 * who manages the plugin through a filter can save the rest as stored.
	 *
	 * @param array<string, mixed> $changes Changes.
	 * @return WP_REST_Response|WP_Error
	 */
	private function save( array $changes ) {
		$capabilities = $changes['capabilities'] ?? array();
		// The plugin's own capabilities map to these, so they can't be targets;
		// object-scoped meta capabilities and do_not_allow can't either.
		$disallowed = array_merge(
			array( Capabilities::MANAGE, Capabilities::OPTIMIZE, Capabilities::VIEW_ALL_LOGS ),
			self::DISALLOWED_CAPS
		);
		$valid      = static fn( $cap ): bool => is_string( $cap ) && '' !== sanitize_key( $cap ) && ! in_array( sanitize_key( $cap ), $disallowed, true );
		if ( ! is_array( $capabilities ) || count( array_filter( $capabilities, $valid ) ) !== count( $capabilities ) ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'Each capability must be the name of a WordPress capability, not one of the plugin\'s own.', 'open-image-optimizer' ),
				array( 'status' => 400 )
			);
		}
		$manage = isset( $capabilities['manage'] ) ? sanitize_key( $capabilities['manage'] ) : null;
		if ( null !== $manage && Settings::stored()['capabilities']['manage'] !== $manage && ! current_user_can( $manage ) ) {
			return new WP_Error(
				'open_optimizer_lockout',
				__( 'You cannot choose a capability for managing the plugin that you do not have yourself.', 'open-image-optimizer' ),
				array( 'status' => 400 )
			);
		}
		Settings::update( $changes );
		return new WP_REST_Response( Settings::stored() );
	}
}
