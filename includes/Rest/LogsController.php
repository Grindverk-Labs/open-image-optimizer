<?php
/**
 * Log REST endpoints.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Log\LogRepository;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes for the Logs page: list records (own or all, filtered, paged) and
 * delete them all.
 */
final class LogsController {

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			Plugin::REST_NAMESPACE,
			'/logs',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_logs' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'page'       => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 50,
						),
						'outcome'    => array(
							'type'    => 'string',
							'enum'    => array_merge( array( '' ), LogRepository::OUTCOMES ),
							'default' => '',
						),
						'user'       => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'attachment' => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'run'        => array(
							'type'    => 'integer',
							'default' => 0,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_logs' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
	}

	/**
	 * Permission: anyone who may optimize media reads their own records; anyone
	 * who may view all logs reads everyone's.
	 */
	public function can_read(): bool {
		return current_user_can( Capabilities::OPTIMIZE ) || current_user_can( Capabilities::VIEW_ALL_LOGS );
	}

	/**
	 * Permission: deleting records is for managers.
	 */
	public function can_manage(): bool {
		return current_user_can( Capabilities::MANAGE );
	}

	/**
	 * GET /logs.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function list_logs( WP_REST_Request $request ): WP_REST_Response {
		$per_page = (int) $request['per_page'];
		$result   = LogRepository::query(
			get_current_user_id(),
			current_user_can( Capabilities::VIEW_ALL_LOGS ),
			array(
				'outcome'    => (string) $request['outcome'],
				'user'       => (int) $request['user'],
				'attachment' => (int) $request['attachment'],
				'run'        => (int) $request['run'],
			),
			(int) $request['page'],
			$per_page
		);
		return new WP_REST_Response(
			array(
				'rows'  => array_map( array( self::class, 'describe' ), $result['rows'] ),
				'total' => $result['total'],
				'pages' => (int) ceil( $result['total'] / $per_page ),
			)
		);
	}

	/**
	 * DELETE /logs.
	 */
	public function delete_logs(): WP_REST_Response {
		return new WP_REST_Response( array( 'deleted' => LogRepository::delete_all() ) );
	}

	/**
	 * A record as the Logs page shows it.
	 *
	 * @param array<string, mixed> $row Decoded record.
	 * @return array<string, mixed>
	 */
	private static function describe( array $row ): array {
		$id       = $row['attachment_id'];
		$exists   = 'attachment' === get_post_type( $id );
		$names    = $exists ? FileSet::size_names( $id ) : array();
		$settings = is_array( $row['settings'] ) ? $row['settings'] : array();
		$files    = array();
		foreach ( $row['files'] as $file ) {
			$key     = (string) ( $file['key'] ?? '' );
			$files[] = array(
				'key'            => $key,
				'sizeNames'      => $names[ $key ] ?? array(),
				'status'         => (string) ( $file['status'] ?? '' ),
				'reason'         => (string) ( $file['reason'] ?? '' ),
				'detail'         => (string) ( $file['detail'] ?? '' ),
				'sourceBytes'    => (int) ( $file['source_bytes'] ?? 0 ),
				'optimizedBytes' => (int) ( $file['optimized_bytes'] ?? 0 ),
				'elapsedMs'      => (int) ( $file['elapsed_ms'] ?? 0 ),
				'metadata'       => array(
					'kept'         => (array) ( $file['metadata']['kept'] ?? array() ),
					'dropped'      => (array) ( $file['metadata']['dropped'] ?? array() ),
					'unretainable' => (array) ( $file['metadata']['unretainable'] ?? array() ),
				),
				'versions'       => (object) array_map(
					static fn( $version ): array => array(
						'status'       => (string) ( $version['status'] ?? '' ),
						'reason'       => (string) ( $version['reason'] ?? '' ),
						'detail'       => (string) ( $version['detail'] ?? '' ),
						'bytes'        => (int) ( $version['bytes'] ?? 0 ),
						'unretainable' => (array) ( $version['metadata']['unretainable'] ?? array() ),
					),
					array_filter( is_array( $file['versions'] ?? null ) ? $file['versions'] : array(), 'is_array' )
				),
			);
		}
		$thumb = $exists ? wp_get_attachment_image_src( $id, 'thumbnail', true ) : false;
		$time  = (int) strtotime( $row['created_at'] . ' UTC' );
		return array(
			'id'             => $row['id'],
			'createdAt'      => gmdate( 'c', $time ),
			// In the site's time zone and formats.
			'date'           => (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ),
			'jobId'          => $row['job_id'],
			'runId'          => $row['run_id'],
			'attachment'     => array(
				'id'      => $id,
				'exists'  => $exists,
				'title'   => $exists ? get_the_title( $id ) : '',
				'editUrl' => $exists ? get_edit_post_link( $id, 'raw' ) : '',
				'thumb'   => $thumb ? $thumb[0] : '',
				// A deleted image is named by its first file.
				'file'    => wp_basename( (string) ( $row['files'][0]['key'] ?? '' ) ),
			),
			'user'           => self::user( $row['user_id'] ),
			'takenOverFrom'  => $row['taken_over_from'] ? self::user( $row['taken_over_from'] ) : null,
			'outcome'        => $row['outcome'],
			'reason'         => $row['reason'],
			'sourceBytes'    => $row['source_bytes'],
			'optimizedBytes' => $row['optimized_bytes'],
			'elapsedMs'      => $row['elapsed_ms'],
			'settings'       => is_array( $row['settings'] ) ? array(
				'jpeg'     => (int) ( $settings['quality']['jpeg'] ?? 0 ),
				'webp'     => (int) ( $settings['quality']['webp'] ?? 0 ),
				'pngLossy' => ! empty( $settings['pngLossy'] ),
				'metadata' => (string) ( $settings['metadata']['mode'] ?? '' ),
				// The version formats the job asked for.
				'versions' => array_values( array_filter( is_array( $settings['targets'] ?? null ) ? $settings['targets'] : array(), 'is_string' ) ),
			) : null,
			'files'          => $files,
		);
	}

	/**
	 * A user's ID and display name (empty for none or a deleted user).
	 *
	 * @param int $user_id User ID.
	 * @return array{id: int, name: string}
	 */
	private static function user( int $user_id ): array {
		$user = $user_id ? get_userdata( $user_id ) : false;
		return array(
			'id'   => $user_id,
			'name' => $user ? $user->display_name : '',
		);
	}
}
