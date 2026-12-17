<?php
/**
 * Site-wide originals and format-versions REST endpoints.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\FilePolicy;
use OpenOptimizer\Originals\ExposureProbe;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Manager-only routes under open-optimizer/v1 for site-wide originals
 * and WebP versions: usage reporting, exposure check, batch restore, and
 * site-wide deletion.
 */
final class StorageController {

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$ns = Plugin::REST_NAMESPACE;
		register_rest_route(
			$ns,
			'/originals',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'purge_all' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/originals/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'restore_all' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'after' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/originals/usage',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'usage' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'check' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/versions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'versions_usage' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_versions' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
	}

	/**
	 * Permission: manage the plugin.
	 */
	public function can_manage(): bool {
		return current_user_can( Capabilities::MANAGE );
	}

	/**
	 * DELETE /originals.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function purge_all() {
		$error = FilePolicy::site_action_error( FilePolicy::SITE_PURGE_ORIGINALS );
		if ( $error ) {
			return $error;
		}
		return new WP_REST_Response(
			array(
				'purged' => OriginalStore::purge_all(),
				'bytes'  => OriginalStore::usage(),
			)
		);
	}

	/**
	 * GET /versions: the space the versions in other formats use.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function versions_usage() {
		$usage = Versions::usage();
		return is_wp_error( $usage ) ? $usage : new WP_REST_Response( $usage );
	}

	/**
	 * DELETE /versions: deletes every image's versions in other formats. The
	 * files themselves stay as they are. Answers with the number of images
	 * whose versions were deleted and the usage left.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_versions() {
		$error = FilePolicy::site_action_error( FilePolicy::SITE_DELETE_VERSIONS );
		if ( $error ) {
			return $error;
		}
		$deleted = Versions::delete_everywhere();
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}
		$usage = Versions::usage();
		return is_wp_error( $usage ) ? $usage : new WP_REST_Response( $deleted + $usage );
	}

	/**
	 * POST /originals/restore: puts the next batch of images' originals back,
	 * after the attachment ID `after` (0 to start). The answer says where to
	 * carry on, whether that was the last batch, and how many images were
	 * restored, left as they were or failed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore_all( WP_REST_Request $request ) {
		$gate = FilePolicy::with_restore_gate(
			static function (): ?WP_Error {
				$error = FilePolicy::site_action_error( FilePolicy::SITE_RESTORE_ALL );
				if ( $error ) {
					return $error;
				}
				// Keeps the originals until the last batch (purge_all(), JobService::start()).
				set_transient( RestoreAll::RUNNING, 1, 2 * MINUTE_IN_SECONDS );
				return null;
			}
		);
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		$batch = RestoreAll::batch( (int) $request['after'] );
		if ( $batch['done'] ) {
			delete_transient( RestoreAll::RUNNING );
		} else {
			set_transient( RestoreAll::RUNNING, 1, 2 * MINUTE_IN_SECONDS );
		}
		return new WP_REST_Response( $batch );
	}

	/**
	 * GET /originals/usage[?check=1]: bytes used, how many images are still
	 * optimized and have originals (`restorable`), where the folder is set,
	 * the folder and multisite subfolder for moving the originals, and the old
	 * default folder while it still holds originals ('' otherwise).
	 * With `check`, also tests whether originals can be downloaded
	 * (a loopback request).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function usage( WP_REST_Request $request ): WP_REST_Response {
		$data = array(
			'bytes'      => OriginalStore::usage(),
			'restorable' => RestoreAll::remaining(),
			'location'   => OriginalStore::location(),
			// For the instructions on moving the originals (admins only).
			'folder'     => OriginalStore::display_dir(),
			'subfolder'  => OriginalStore::site_subfolder(),
			'leftover'   => OriginalStore::leftover_dir(),
		);
		if ( $request['check'] ) {
			$data['exposure']  = ExposureProbe::check()['status'];
			$data['nginxRule'] = ExposureProbe::nginx_rule();
		}
		return new WP_REST_Response( $data );
	}
}
