<?php
/**
 * Media, job, item and original-copy REST endpoints.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Capabilities;
use OpenOptimizer\Media\Copies;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\FullSize;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\Support;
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

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$ns = SettingsController::NAMESPACE;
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
				'permission_callback' => array( $this, 'can_manage' ),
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
						'description' => 'Send the original copy instead of the current file.',
						'type'        => 'boolean',
						'default'     => false,
					),
					'format'   => array(
						'description' => 'Send the file\'s version in this format (a WebP version) instead.',
						'type'        => 'string',
						'enum'        => array_keys( Copies::FORMATS ),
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
			'/full-size',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'full_size_usage' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/full-size/delete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'delete_full_size' ),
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
			'/copies',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'copies_usage' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_copies' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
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
	 * Permission: manage the plugin.
	 */
	public function can_manage(): bool {
		return current_user_can( Capabilities::MANAGE );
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
	 * Permission: the job's owner or a manager.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function can_cancel_job( WP_REST_Request $request ): bool {
		$job = JobRepository::job( (int) $request['id'] );
		return $job && JobService::may_run( $job );
	}

	/**
	 * GET /media/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_media( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( self::status( (int) $request['id'] ) );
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
	 * attachment's files, its original copy or its version in another format,
	 * for comparing an optimized image with its original. Served here rather
	 * than from its URL, which a cache may answer with an older file.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return FileResponse|WP_Error
	 */
	public function get_file( WP_REST_Request $request ) {
		$file   = FileSet::file( (int) $request['id'], (string) $request['key'], false );
		$path   = null;
		$format = (string) $request['format'];
		if ( $file && '' !== $format ) {
			// Only a version the file's record lists (and that is on disk).
			$path = isset( $file['copies'][ $format ] ) ? Copies::path( $file['path'], $format ) : null;
		} elseif ( $file ) {
			$path = $request['original']
				? ( $file['original'] ? OriginalStore::path( $file['key'] ) : null )
				: $file['path'];
		}
		if ( ! $path || ! is_readable( $path ) ) {
			return new WP_Error( 'open_optimizer_missing', __( 'The file no longer exists.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		return new FileResponse( $path, (string) wp_get_image_mime( $path ) );
	}

	/**
	 * GET /items/{id}/source: the bytes to optimize (the original copy if there is one).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return FileResponse|WP_Error
	 */
	public function get_source( WP_REST_Request $request ) {
		$item = (array) JobRepository::item( (int) $request['id'] );
		$file = FileSet::file( $item['attachment_id'], (string) $item['file_key'], false );
		if ( ! $file || ! is_file( $file['path'] ) ) {
			return new WP_Error( 'open_optimizer_missing', __( 'The file no longer exists.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		// Re-checked here: original copies may have been deleted since the job
		// started. Copies alone can still be made from the file itself.
		$copies_only = 'no-original' === $file['reason'] && JobService::copies_only_item( $item );
		if ( ! $file['eligible'] && ! $copies_only ) {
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
		// (except for copies, from a file whose original isn't kept).
		$path = OriginalStore::source_for( $file );
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'open_optimizer_original_missing', __( 'The original of this file is missing.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		return new FileResponse( $path, $file['mime'] );
	}

	/**
	 * POST /items/{id}/result (multipart): `leaseToken`, `report` (JSON) and,
	 * when optimized, `file`; copies in other formats under their format
	 * (`webp`), with their reports in `report.copies`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function post_result( WP_REST_Request $request ) {
		$item  = (array) JobRepository::item( (int) $request['id'] );
		$error = JobService::authorize( $item, (string) $request['leaseToken'] );
		if ( $error ) {
			return $error;
		}
		$report = json_decode( (string) $request['report'], true );
		if ( ! is_array( $report ) ) {
			return new WP_Error( 'open_optimizer_bad_report', __( 'The result report is not valid JSON.', 'open-optimizer' ), array( 'status' => 400 ) );
		}
		$files  = $request->get_file_params();
		$upload = null;
		$status = $files['file']['error'] ?? null;
		if ( UPLOAD_ERR_OK === $status && is_readable( (string) $files['file']['tmp_name'] ) ) {
			$upload = (string) $files['file']['tmp_name'];
		} elseif ( in_array( $status, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			// PHP refused the file; don't retry what can't fit.
			$report = array(
				'outcome' => 'skipped',
				'reason'  => 'upload-too-large',
			) + $report;
		}

		// Copies in other formats, one field per format ("webp").
		$copies = array();
		foreach ( array_keys( Copies::FORMATS ) as $format ) {
			$copy = $files[ $format ] ?? null;
			if ( UPLOAD_ERR_OK === ( $copy['error'] ?? null ) && is_readable( (string) $copy['tmp_name'] ) ) {
				$copies[ $format ] = (string) $copy['tmp_name'];
			}
		}

		$result = JobService::record( $item, $report, $upload, $copies );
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
				$busy = self::busy( $id );
				if ( $busy ) {
					return $busy;
				}
				OriginalStore::reconcile( $id );
				if ( ! array_filter( FileSet::for_attachment( $id, false ), static fn( array $file ): bool => (bool) $file['original'] ) ) {
					return new WP_Error( 'open_optimizer_no_originals', __( 'This image has no originals to restore.', 'open-optimizer' ), array( 'status' => 400 ) );
				}
				$result = OriginalStore::restore( $id );
				return new WP_REST_Response( $result + array( 'media' => self::status( $id ) ) );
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
				$busy = self::busy( $id );
				if ( $busy ) {
					return $busy;
				}
				$purged = OriginalStore::purge( $id );
				return new WP_REST_Response(
					array(
						'freedBytes' => $purged['freed'],
						'failed'     => $purged['kept'],
						'media'      => self::status( $id ),
					)
				);
			}
		);
	}

	/**
	 * DELETE /originals.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function purge_all() {
		if ( JobRepository::has_active_jobs() ) {
			// A running job may be about to read an original copy as its source.
			return new WP_Error( 'open_optimizer_busy', __( 'Wait for running optimizations to finish or cancel them first.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response(
			array(
				'purged' => OriginalStore::purge_all(),
				'bytes'  => OriginalStore::usage(),
			)
		);
	}

	/**
	 * GET /copies: the space the copies in other formats use.
	 */
	public function copies_usage(): WP_REST_Response {
		return new WP_REST_Response( Copies::usage() );
	}

	/**
	 * DELETE /copies: deletes every image's copies in other formats. The
	 * files themselves stay as they are. Answers with the number of images
	 * whose copies were deleted and the usage left.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_copies() {
		if ( JobRepository::has_active_jobs() ) {
			// A running job would write new copies behind the deletion.
			return new WP_Error( 'open_optimizer_busy', __( 'Wait for running optimizations to finish or cancel them first.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		$deleted = Copies::delete_everywhere();
		return new WP_REST_Response( array( 'deleted' => $deleted ) + Copies::usage() );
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
		if ( JobRepository::has_active_jobs() ) {
			// A running job would optimize an image again behind the restore.
			return new WP_Error( 'open_optimizer_busy', __( 'Wait for running optimizations to finish or cancel them first.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response( RestoreAll::batch( (int) $request['after'] ) );
	}

	/**
	 * GET /full-size: how many images have a full-size upload WordPress keeps
	 * beside their scaled image, and the space those take.
	 */
	public function full_size_usage(): WP_REST_Response {
		return new WP_REST_Response( FullSize::usage() );
	}

	/**
	 * POST /full-size/delete: deletes the next batch of full-size uploads,
	 * after the attachment ID `after` (0 to start). The answer says where to
	 * carry on, whether that was the last batch, and how many were deleted,
	 * kept or not deleted, with the bytes freed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_full_size( WP_REST_Request $request ) {
		if ( JobRepository::has_active_jobs() ) {
			// A running job may be optimizing a full-size upload.
			return new WP_Error( 'open_optimizer_busy', __( 'Wait for running optimizations to finish or cancel them first.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response( FullSize::batch( (int) $request['after'] ) );
	}

	/**
	 * GET /originals/usage[?check=1]: bytes used, how many images are still
	 * optimized and have originals (`restorable`), where the folder is set,
	 * the folder and multisite subfolder for moving the copies, and the old
	 * default folder while it still holds copies ('' otherwise).
	 * With `check`, also tests whether
	 * original copies can be downloaded (a loopback request).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function usage( WP_REST_Request $request ): WP_REST_Response {
		$data = array(
			'bytes'      => OriginalStore::usage(),
			'restorable' => RestoreAll::remaining(),
			'location'   => OriginalStore::location(),
			// For the instructions on moving the copies (admins only).
			'folder'     => OriginalStore::display_dir(),
			'subfolder'  => OriginalStore::site_subfolder(),
			'leftover'   => OriginalStore::leftover_dir(),
		);
		if ( $request['check'] ) {
			$data['exposure']  = OriginalStore::exposure()['status'];
			$data['nginxRule'] = OriginalStore::nginx_rule();
		}
		return new WP_REST_Response( $data );
	}

	/**
	 * Everything the media panel shows for one attachment. No absolute paths.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, mixed>
	 */
	public static function status( int $attachment_id ): array {
		$supported = Support::is_supported( $attachment_id );
		$files     = $supported ? FileSet::for_attachment( $attachment_id, false ) : array();
		$totals    = array(
			'files'          => count( $files ),
			'eligible'       => 0,
			'optimized'      => 0,
			'sourceBytes'    => 0,
			'optimizedBytes' => 0,
			'originalBytes'  => 0,
			'originals'      => 0,
		);
		$list      = array();
		foreach ( $files as $file ) {
			$totals['eligible'] += $file['eligible'] ? 1 : 0;
			if ( $file['optimized'] ) {
				++$totals['optimized'];
				$totals['sourceBytes']    += (int) $file['optimized']['source_bytes'];
				$totals['optimizedBytes'] += (int) $file['optimized']['optimized_bytes'];
			}
			if ( $file['original'] ) {
				++$totals['originals'];
				$totals['originalBytes'] += (int) $file['original']['bytes'];
			}
			$list[] = array(
				'key'         => $file['key'],
				'sizeNames'   => $file['size_names'],
				'mime'        => $file['mime'],
				'bytes'       => $file['bytes'],
				'width'       => $file['width'],
				'height'      => $file['height'],
				'eligible'    => $file['eligible'],
				'reason'      => $file['reason'],
				'optimized'   => $file['optimized'],
				'hasOriginal' => (bool) $file['original'],
				'copies'      => (object) array_map(
					static fn( array $copy ): array => array_intersect_key( $copy, array_flip( array( 'bytes', 'lossy', 'quality' ) ) ),
					$file['copies']
				),
			);
		}

		$job    = $supported ? JobRepository::active_job_for( $attachment_id ) : null;
		$active = $job ? QueueController::job_summary( (array) JobRepository::job_with_counts( $job['id'] ) ) : null;
		if ( $active ) {
			$active['files'] = self::file_states( $job['id'], $attachment_id );
		}

		// Per-file outcomes of the last finished job, e.g. "file is missing".
		$last_id  = State::get( $attachment_id )['last_job_id'];
		$last_run = array();
		if ( $last_id && ! $job ) {
			foreach ( JobRepository::items( $last_id ) as $item ) {
				$last_run[ $item['file_key'] ] = self::item_state( $item, $item['status'] );
			}
		}

		return array(
			'id'        => $attachment_id,
			'supported' => $supported,
			'files'     => $list,
			'totals'    => $totals,
			'hasPng'    => in_array( 'image/png', array_column( $list, 'mime' ), true ),
			'activeJob' => $active,
			'lastRun'   => (object) $last_run,
			'canManage' => current_user_can( Capabilities::MANAGE ),
		);
	}

	/**
	 * Where each of an attachment's files is in a job, for the panel's list:
	 * waiting, working (leased) or the item's final status. No lease tokens.
	 *
	 * @param int $job_id        Job ID.
	 * @param int $attachment_id Attachment ID.
	 * @return object File key => { status, reason }.
	 */
	private static function file_states( int $job_id, int $attachment_id ): object {
		$now    = JobRepository::now();
		$states = array();
		foreach ( JobRepository::items( $job_id ) as $item ) {
			if ( $item['attachment_id'] !== $attachment_id ) {
				continue;
			}
			$status = $item['status'];
			if ( 'queued' === $status ) {
				$leased = '' !== $item['lease_token'] && (string) $item['lease_expires'] >= $now;
				$status = $leased ? 'working' : 'waiting';
			}
			$states[ $item['file_key'] ] = self::item_state( $item, $status );
		}
		return (object) $states;
	}

	/**
	 * A file's state in a job for the panel: its status and reason, and its
	 * copies' (by format) once it has them.
	 *
	 * @param array<string, mixed> $item   Job item.
	 * @param string               $status Status to show.
	 * @return array<string, mixed>
	 */
	private static function item_state( array $item, string $status ): array {
		$result = is_array( $item['result'] ) ? $item['result'] : array();
		$state  = array(
			'status' => $status,
			'reason' => (string) ( $result['reason'] ?? '' ),
		);
		$copies = array();
		foreach ( is_array( $result['copies'] ?? null ) ? $result['copies'] : array() as $format => $copy ) {
			$copies[ $format ] = array(
				'status' => (string) ( $copy['status'] ?? '' ),
				'reason' => (string) ( $copy['reason'] ?? '' ),
			);
		}
		if ( $copies ) {
			$state['copies'] = $copies;
		}
		return $state;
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

	/**
	 * A 409 when a job is running for the attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function busy( int $attachment_id ): ?WP_Error {
		if ( ! JobRepository::active_job_for( $attachment_id ) ) {
			return null;
		}
		return new WP_Error( 'open_optimizer_busy', __( 'Wait for the running optimization to finish or cancel it first.', 'open-optimizer' ), array( 'status' => 409 ) );
	}
}
