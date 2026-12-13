<?php
/**
 * Diagnostics REST endpoint.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use OpenOptimizer\Admin\Diagnostics;
use OpenOptimizer\Capabilities;
use OpenOptimizer\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * POST open-optimizer/v1/diagnostics/browser: the runner's capability check
 * for the current user, shown in Site Health › Info.
 */
final class DiagnosticsController {

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			Plugin::REST_NAMESPACE,
			'/diagnostics/browser',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save_browser' ),
				'permission_callback' => static fn(): bool => current_user_can( Capabilities::OPTIMIZE ),
				'args'                => array(
					'supported' => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'missing'   => array(
						'type'     => 'array',
						'items'    => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'maxItems' => 20,
						'default'  => array(),
					),
					'cores'     => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Saves the report; the user agent comes from the request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_browser( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			Diagnostics::save_browser(
				get_current_user_id(),
				array(
					'supported'  => $request['supported'],
					'missing'    => $request['missing'],
					'cores'      => $request['cores'],
					'user_agent' => (string) $request->get_header( 'user_agent' ),
				)
			)
		);
	}
}
