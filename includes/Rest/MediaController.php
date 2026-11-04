<?php
/**
 * Media, job, item and backup REST endpoints.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use OpenOptimizer\Backup\BackupStore;
use OpenOptimizer\Capabilities;
use OpenOptimizer\Media\FileSet;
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
			'/media/' . self::ID . '/backups',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'purge' ),
				'permission_callback' => array( $this, 'can_manage' ),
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
			'/backups',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'purge_all' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/backups/usage',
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
		return $job && ( get_current_user_id() === $job['owner_id'] || current_user_can( Capabilities::MANAGE ) );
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
		$job = JobService::start( (int) $request['id'], get_current_user_id(), (bool) $request['pngLossy'] );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		return new WP_REST_Response( self::job_payload( $job, true ), 201 );
	}

	/**
	 * GET /items/{id}/source: the bytes to optimize (the backup if there is one).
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
		// Re-checked here: backups may have been deleted since the job started.
		if ( ! $file['eligible'] ) {
			return new WP_Error(
				'open_optimizer_ineligible',
				__( 'This file can no longer be optimized.', 'open-optimizer' ),
				array(
					'status' => 404,
					'reason' => $file['reason'],
				)
			);
		}
		// Never fall back to the current file: it may already be optimized.
		$path = BackupStore::source_for( $file );
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'open_optimizer_backup_missing', __( 'The backup of this file is missing.', 'open-optimizer' ), array( 'status' => 404 ) );
		}
		return new FileResponse( $path, $file['mime'] );
	}

	/**
	 * POST /items/{id}/result (multipart): `leaseToken`, `report` (JSON) and,
	 * when optimized, `file`.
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

		$result = JobService::record( $item, $report, $upload );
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
				if ( ! State::backups( $id ) ) {
					return new WP_Error( 'open_optimizer_no_backup', __( 'This image has no backups to restore.', 'open-optimizer' ), array( 'status' => 400 ) );
				}
				$result = BackupStore::restore( $id );
				return new WP_REST_Response( $result + array( 'media' => self::status( $id ) ) );
			}
		);
	}

	/**
	 * DELETE /media/{id}/backups.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function purge( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		// Held throughout, so no job can start and back up meanwhile.
		return Lock::with(
			$id,
			static function () use ( $id ) {
				$busy = self::busy( $id );
				if ( $busy ) {
					return $busy;
				}
				$purged = BackupStore::purge( $id );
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
	 * DELETE /backups.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function purge_all() {
		if ( JobRepository::has_active_jobs() ) {
			// A running job may be about to read a backup as its source.
			return new WP_Error( 'open_optimizer_busy', __( 'Wait for running optimizations to finish or cancel them first.', 'open-optimizer' ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response(
			array(
				'purged' => BackupStore::purge_all(),
				'bytes'  => BackupStore::usage(),
			)
		);
	}

	/**
	 * GET /backups/usage[?check=1]. With `check`, also tests whether backups
	 * can be downloaded (a loopback request).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function usage( WP_REST_Request $request ): WP_REST_Response {
		$data = array( 'bytes' => BackupStore::usage() );
		if ( $request['check'] ) {
			$data['exposure']  = BackupStore::exposure()['status'];
			$data['nginxRule'] = BackupStore::nginx_rule();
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
			'backupBytes'    => 0,
			'backups'        => 0,
		);
		$list      = array();
		foreach ( $files as $file ) {
			$totals['eligible'] += $file['eligible'] ? 1 : 0;
			if ( $file['optimized'] ) {
				++$totals['optimized'];
				$totals['sourceBytes']    += (int) $file['optimized']['source_bytes'];
				$totals['optimizedBytes'] += (int) $file['optimized']['optimized_bytes'];
			}
			if ( $file['backup'] ) {
				++$totals['backups'];
				$totals['backupBytes'] += (int) $file['backup']['bytes'];
			}
			$list[] = array(
				'key'       => $file['key'],
				'sizeNames' => $file['size_names'],
				'mime'      => $file['mime'],
				'bytes'     => $file['bytes'],
				'width'     => $file['width'],
				'height'    => $file['height'],
				'eligible'  => $file['eligible'],
				'reason'    => $file['reason'],
				'optimized' => $file['optimized'],
				'hasBackup' => (bool) $file['backup'],
			);
		}

		$job    = $supported ? JobRepository::active_job_for( $attachment_id ) : null;
		$active = null;
		if ( $job ) {
			$owner  = get_userdata( $job['owner_id'] );
			$mine   = get_current_user_id() === $job['owner_id'] || current_user_can( Capabilities::MANAGE );
			$active = array(
				'id'        => $job['id'],
				'ownerName' => $owner ? $owner->display_name : '',
				'mine'      => get_current_user_id() === $job['owner_id'],
				'canCancel' => $mine,
			);
			if ( $mine ) {
				$active += self::job_payload( JobService::describe( $job['id'] ), get_current_user_id() === $job['owner_id'] );
			}
		}

		return array(
			'id'        => $attachment_id,
			'supported' => $supported,
			'files'     => $list,
			'totals'    => $totals,
			'hasPng'    => in_array( 'image/png', array_column( $list, 'mime' ), true ),
			'activeJob' => $active,
			'canManage' => current_user_can( Capabilities::MANAGE ),
		);
	}

	/**
	 * A job as sent to the browser.
	 *
	 * @param array<string, mixed> $job   From JobService::describe().
	 * @param bool                 $lease Lease the queued items to the owner, for the page runner.
	 * @return array<string, mixed>
	 */
	private static function job_payload( array $job, bool $lease = false ): array {
		if ( $lease ) {
			JobRepository::lease_all( (int) $job['id'], JobService::lease_seconds() );
			$tokens        = array_column( JobRepository::items( (int) $job['id'] ), 'lease_token', 'id' );
			$job['items']  = array_map(
				static fn( array $item ): array => $item + array( 'leaseToken' => (string) ( $tokens[ $item['id'] ] ?? '' ) ),
				$job['items']
			);
			$job['status'] = JobRepository::job( (int) $job['id'] )['status'] ?? $job['status'];
		}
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
