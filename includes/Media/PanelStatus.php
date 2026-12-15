<?php
/**
 * What the optimization panel shows for one attachment.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Rest\QueueController;

defined( 'ABSPATH' ) || exit;

/**
 * The attachment's files and byte totals, its active job's progress, and
 * how each file fared in the last job, for GET /media/{id} and the page the
 * panel first renders on. No absolute paths or lease tokens.
 */
final class PanelStatus {

	/**
	 * Everything the media panel shows for one attachment. No absolute paths.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, mixed>
	 */
	public static function for_attachment( int $attachment_id ): array {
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
			'restorable'     => 0,
		);
		$list      = array();
		foreach ( $files as $file ) {
			$totals['eligible'] += $file['eligible'] ? 1 : 0;
			if ( $file['optimized'] ) {
				++$totals['optimized'];
				$totals['sourceBytes']    += (int) $file['optimized']['source_bytes'];
				$totals['optimizedBytes'] += (int) $file['optimized']['optimized_bytes'];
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
				'versions'    => (object) array_map(
					static fn( array $version ): array => array_intersect_key( $version, array_flip( array( 'bytes', 'lossy', 'quality' ) ) ),
					$file['versions']
				),
			);
		}

		// Originals count those of files kept from before an edit too: Restore
		// and Delete originals reach them, though they aren't listed.
		foreach ( $files + ( $supported ? FileSet::backups( $attachment_id ) : array() ) as $file ) {
			if ( $file['original'] ) {
				++$totals['originals'];
				$totals['originalBytes'] += (int) $file['original']['bytes'];
				$totals['restorable']    += $file['optimized'] ? 1 : 0;
			}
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
	 * versions' (by format) once it has them.
	 *
	 * @param array<string, mixed> $item   Job item.
	 * @param string               $status Status to show.
	 * @return array<string, mixed>
	 */
	private static function item_state( array $item, string $status ): array {
		$result   = is_array( $item['result'] ) ? $item['result'] : array();
		$state    = array(
			'status' => $status,
			'reason' => (string) ( $result['reason'] ?? '' ),
		);
		$versions = array();
		foreach ( is_array( $result['versions'] ?? null ) ? $result['versions'] : array() as $format => $version ) {
			$versions[ $format ] = array(
				'status' => (string) ( $version['status'] ?? '' ),
				'reason' => (string) ( $version['reason'] ?? '' ),
			);
		}
		if ( $versions ) {
			$state['versions'] = $versions;
		}
		return $state;
	}
}
