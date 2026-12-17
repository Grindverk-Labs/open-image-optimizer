<?php
/**
 * Media, job, item and original REST endpoints.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Capabilities;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\FilePolicy;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\PanelStatus;
use OpenOptimizer\Media\Support;
use OpenOptimizer\Plugin;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\Lock;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under open-optimizer/v1 for optimizing, restoring and purging one
 * attachment. Every route checks the plugin capability and, for an
 * attachment, edit_post on it.
 */
final class MediaController {

	private const ID = '(?P<id>\d+)';

	/** Maximum byte length of a worker JSON report posted to /items/{id}/result. */
	private const MAX_REPORT_BYTES = 65536;

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$ns = Plugin::REST_NAMESPACE;
		register_rest_route(
			$ns,
			'/media/' . self::ID,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_media' ),
				'permission_callback' => array( $this, 'can_optimize' ),
			)
		);
		register_rest_route(
			$ns,
			'/media/' . self::ID . '/jobs',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_job' ),
				'permission_callback' => array( $this, 'can_optimize' ),
				'args'                => array(
					'pngLossy' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'preview'  => array(
						'description' => 'Hold the job for a before/after preview: nothing is claimed until it is released.',
						'type'        => 'boolean',
						'default'     => false,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/media/' . self::ID . '/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => array( $this, 'can_optimize' ),
			)
		);
		register_rest_route(
			$ns,
			'/media/' . self::ID . '/originals',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'purge' ),
				'permission_callback' => array( $this, 'can_purge_media' ),
			)
		);
		register_rest_route(
			$ns,
			'/media/' . self::ID . '/file',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_file' ),
				'permission_callback' => array( $this, 'can_optimize' ),
				'args'                => array(
					'key'      => array(
						'description' => 'File key, as in GET /media/{id}.',
						'type'        => 'string',
						'required'    => true,
					),
					'original' => array(
						'description' => 'Send the original instead of the current file.',
						'type'        => 'boolean',
						'default'     => false,
					),
					'format'   => array(
						'description' => 'Send the file\'s version in this format (a WebP version) instead.',
						'type'        => 'string',
						'enum'        => array_keys( Versions::FORMATS ),
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/items/' . self::ID . '/source',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_source' ),
				'permission_callback' => array( $this, 'can_work_on_item' ),
				'args'                => array(
					'leaseToken' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/items/' . self::ID . '/result',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'post_result' ),
				'permission_callback' => array( $this, 'can_work_on_item' ),
				'args'                => array(
					'leaseToken' => array(
						'type'     => 'string',
						'required' => true,
					),
					'report'     => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/jobs/' . self::ID . '/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel_job' ),
				'permission_callback' => array( $this, 'can_cancel_job' ),
			)
		);
	}

	/**
	 * Permission: optimize this attachment.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function can_optimize( WP_REST_Request $request ): bool {
		$id = (int) $request['id'];
		return 'attachment' === get_post_type( $id ) && current_user_can( Capabilities::OPTIMIZE, $id );
	}

	/**
	 * Permission: manage the plugin and edit this attachment.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function can_purge_media( WP_REST_Request $request ): bool {
		$id = (int) $request['id'];
		return 'attachment' === get_post_type( $id ) && current_user_can( Capabilities::MANAGE ) && current_user_can( 'edit_post', $id );
	}

	/**
	 * Permission: the item's attachment may be edited and the item belongs to
	 * the user's job (or the user can manage).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_work_on_item( WP_REST_Request $request ) {
		$item = JobRepository::item( (int) $request['id'] );
		if ( ! $item || ! current_user_can( Capabilities::OPTIMIZE, $item['attachment_id'] ) ) {
			return false;
		}
		$error = JobService::authorize( $item, null === $request['leaseToken'] ? null : (string) $request['leaseToken'] );
		return $error ? $error : true;
	}

	/**
	 * Permission: the job's owner (with OPTIMIZE) or a manager.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function can_cancel_job( WP_REST_Request $request ): bool {
		$job = JobRepository::job( (int) $request['id'] );
		return $job
			&& ( current_user_can( Capabilities::OPTIMIZE ) || current_user_can( Capabilities::MANAGE ) )
			&& JobService::may_run( $job );
	}

	/**
	 * GET /media/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_media( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( PanelStatus::for_attachment( (int) $request['id'] ) );
	}

	/**
	 * POST /media/{id}/jobs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_job( WP_REST_Request $request ) {
		$job = JobService::start( (int) $request['id'], get_current_user_id(), (bool) $request['pngLossy'], 'manual', $request['preview'] ? 'held' : 'queued' );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		return new WP_REST_Response( self::job_payload( $job ), 201 );
	}

	/**
	 * GET /media/{id}/file?key=…[&original=1|&format=webp]: one of the
	 * attachment's files, its original or its version in another format,
	 * for comparing an optimized image with its original. Served here rather
	 * than from its URL, which a cache may answer with an older file.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return FileResponse|WP_Error
	 */
	public function get_file( WP_REST_Request $request ) {
		if ( ( $request['original'] || $request['format'] ) && isset( StaleGuard::marked( (int) $request['id'] )[ (string) $request['key'] ] ) ) {
			return new WP_Error( 'open_optimizer_missing', __( 'This file has changed. Try optimizing the image again.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		$file        = FileSet::file( (int) $request['id'], (string) $request['key'], false );
		$path        = null;
		$is_original = false;
		$format      = (string) $request['format'];
		if ( $file && '' !== $format ) {
			// Only a version the file's record lists (and that is on disk).
			$path = isset( $file['versions'][ $format ] ) ? Versions::path( $file['path'], $format ) : null;
		} elseif ( $file ) {
			$is_original = (bool) $request['original'];
			$path        = $is_original
				? ( $file['original'] ? OriginalStore::path( $file['key'] ) : null )
				: $file['path'];
		}
		$contained = $path && ( $is_original ? FilePolicy::inside_originals( $path, false ) : FilePolicy::inside_uploads( $path ) );
		if ( ! $contained || is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'open_optimizer_missing', __( 'The file no longer exists.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		$mime    = (string) wp_get_image_mime( $path );
		$allowed = array_merge( Support::DEFAULT_MIME_TYPES, array_values( Versions::FORMATS ) );
		if ( ! in_array( $mime, $allowed, true ) ) {
			return new WP_Error( 'open_optimizer_missing', __( 'The file no longer exists.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		return new FileResponse( $path, $mime );
	}

	/**
	 * GET /items/{id}/source: the bytes to optimize (the original if there is one).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return FileResponse|WP_Error
	 */
	public function get_source( WP_REST_Request $request ) {
		$item = JobRepository::item( (int) $request['id'] );
		if ( ! $item ) {
			return new WP_Error( 'open_optimizer_missing', __( 'The file no longer exists.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		if ( isset( StaleGuard::marked( (int) $item['attachment_id'] )[ $item['file_key'] ] ) ) {
			return new WP_Error(
				'open_optimizer_ineligible',
				__( 'This file has changed. Try optimizing the image again.', 'open-optimizer' ),
				array(
					'status' => 404,
					'reason' => 'stale',
				)
			);
		}
		$file = FileSet::file( $item['attachment_id'], (string) $item['file_key'], false );
		if ( ! $file || ! is_file( $file['path'] ) ) {
			return new WP_Error( 'open_optimizer_missing', __( 'The file no longer exists.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		// Re-checked here: originals may have been deleted since the job
		// started. Versions alone can still be made from the file itself.
		$versions_only = 'no-original' === $file['reason'] && JobService::versions_only_item( $item );
		if ( ! $file['eligible'] && ! $versions_only ) {
			return new WP_Error(
				'open_optimizer_ineligible',
				__( 'This file can no longer be optimized.', 'open-optimizer' ),
				array(
					'status' => 404,
					'reason' => $file['reason'],
				)
			);
		}
		// Never fall back to the current file: it may already be optimized
		// (except for versions, from a file whose original isn't kept).
		$path      = OriginalStore::source_for( $file );
		$contained = $file['original'] ? FilePolicy::inside_originals( $path, false ) : FilePolicy::inside_uploads( $path );
		if ( ! $contained || is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'open_optimizer_original_missing', __( 'The original of this file is missing.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		$mime = (string) wp_get_image_mime( $path );
		if ( ! in_array( $mime, Support::DEFAULT_MIME_TYPES, true ) ) {
			return new WP_Error( 'open_optimizer_original_missing', __( 'The original of this file is missing.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		return new FileResponse( $path, $mime );
	}

	/**
	 * POST /items/{id}/result (multipart): `leaseToken`, `report` (JSON) and,
	 * when optimized, `file`; versions in other formats under their format
	 * (`webp`), with their reports in `report.versions`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function post_result( WP_REST_Request $request ) {
		$item = JobRepository::item( (int) $request['id'] );
		if ( ! $item ) {
			return new WP_Error( 'open_optimizer_not_active', __( 'This item is no longer being processed.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		$error = JobService::authorize( $item, (string) $request['leaseToken'] );
		if ( $error ) {
			return $error;
		}
		$raw_report = (string) $request['report'];
		if ( strlen( $raw_report ) > self::MAX_REPORT_BYTES ) {
			return new WP_Error( 'open_optimizer_bad_report', __( 'The result report is too large.', 'open-optimizer' ), array( 'status' => 400 ) );
		}
		$report = json_decode( $raw_report, true, 16 );
		if ( ! is_array( $report ) ) {
			return new WP_Error( 'open_optimizer_bad_report', __( 'The result report is not valid JSON.', 'open-optimizer' ), array( 'status' => 400 ) );
		}
		$files  = $request->get_file_params();
		$entry  = $files['file'] ?? null;
		$status = self::upload_error( $entry );
		$upload = self::uploaded_file( $entry );
		if ( null === $upload && in_array( $status, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			// PHP refused the file; don't retry what can't fit.
			$report = array(
				'outcome' => 'skipped',
				'reason'  => 'upload-too-large',
			) + $report;
		}

		// Versions in other formats, one field per format ("webp").
		$versions = array();
		foreach ( array_keys( Versions::FORMATS ) as $format ) {
			$version        = $files[ $format ] ?? null;
			$version_status = self::upload_error( $version );
			$version_path   = self::uploaded_file( $version );
			if ( null !== $version_path ) {
				$versions[ $format ] = $version_path;
			} elseif ( in_array( $version_status, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
				if ( ! isset( $report['versions'] ) || ! is_array( $report['versions'] ) ) {
					$report['versions'] = array();
				}
				$existing                      = isset( $report['versions'][ $format ] ) && is_array( $report['versions'][ $format ] ) ? $report['versions'][ $format ] : array();
				$report['versions'][ $format ] = array(
					'outcome' => 'skipped',
					'reason'  => 'upload-too-large',
				) + $existing;
			}
		}

		$result = JobService::record( $item, $report, $upload, $versions );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$job = (array) JobRepository::job( $item['job_id'] );
		return new WP_REST_Response(
			array(
				'item'      => $result,
				'jobStatus' => $job['status'],
			)
		);
	}

	/**
	 * Extracts the integer upload error code from a multipart file entry, or
	 * null when malformed (e.g. nested array input such as `file[]`).
	 *
	 * @param mixed $entry Single entry from get_file_params().
	 */
	private static function upload_error( $entry ): ?int {
		return is_array( $entry ) && isset( $entry['error'] ) && is_int( $entry['error'] ) ? $entry['error'] : null;
	}

	/**
	 * Returns a verified uploaded file's temporary path, or null.
	 *
	 * @param mixed $entry Single entry from get_file_params().
	 */
	private static function uploaded_file( $entry ): ?string {
		if ( ! is_array( $entry ) || UPLOAD_ERR_OK !== ( $entry['error'] ?? null ) || ! is_string( $entry['tmp_name'] ?? null ) ) {
			return null;
		}
		$tmp = $entry['tmp_name'];
		// PHPUnit posts files from the command line, where nothing counts as
		// uploaded; real uploads never arrive there.
		if ( '' === $tmp || ( 'cli' !== PHP_SAPI && ! is_uploaded_file( $tmp ) ) || ! is_readable( $tmp ) ) {
			return null;
		}
		return $tmp;
	}

	/**
	 * POST /jobs/{id}/cancel.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel_job( WP_REST_Request $request ) {
		$id    = (int) $request['id'];
		$error = JobService::cancel( $id );
		if ( $error ) {
			return $error;
		}
		return new WP_REST_Response( array( 'status' => JobRepository::job( $id )['status'] ?? 'cancelled' ) );
	}

	/**
	 * POST /media/{id}/restore.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		// Held throughout, so no job can start or replace a file meanwhile.
		return Lock::with(
			$id,
			static function () use ( $id ) {
				$result = OriginalStore::restore_locked( $id, true, true );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return new WP_REST_Response( $result + array( 'media' => PanelStatus::for_attachment( $id ) ) );
			}
		);
	}

	/**
	 * DELETE /media/{id}/originals.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function purge( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		// Held throughout, so no job can start and copy an original meanwhile.
		return Lock::with(
			$id,
			static function () use ( $id ) {
				$purged = FilePolicy::with_restore_gate(
					static function () use ( $id ) {
						$busy = FilePolicy::purge_error( $id );
						if ( $busy ) {
							return $busy;
						}
						return OriginalStore::purge( $id );
					}
				);
				if ( is_wp_error( $purged ) ) {
					return $purged;
				}
				return new WP_REST_Response(
					array(
						'freedBytes' => $purged['freed'],
						'failed'     => $purged['kept'],
						'media'      => PanelStatus::for_attachment( $id ),
					)
				);
			}
		);
	}

	/**
	 * A job as sent to the browser.
	 *
	 * @param array<string, mixed> $job From JobService::describe().
	 * @return array<string, mixed>
	 */
	private static function job_payload( array $job ): array {
		return array(
			'id'             => $job['id'],
			'status'         => $job['status'],
			'options'        => $job['options'],
			'items'          => $job['items'],
			'maxUploadBytes' => $job['maxUploadBytes'],
		);
	}
}
