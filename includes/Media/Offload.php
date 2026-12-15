<?php
/**
 * Working with WP Offload Media.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * WP Offload Media uploads an image's files to the bucket whenever its
 * metadata is saved, and with "Remove local media" on deletes the local files
 * right after. Unchecked, that means:
 *
 * - every replaced file of a job re-uploads every file of the image (the
 *   plugin saves the file sizes once per file);
 * - a new upload's files are removed before its job runs, so nothing is
 *   optimized and the bucket keeps the originals.
 *
 * So while an image has an unfinished job, Offload Media skips its metadata
 * saves and keeps its local files; an image that automatic optimization is
 * about to queue (supported, never queued) keeps its local files too. When the
 * job finishes, one metadata save uploads the result, after which Offload
 * Media removes the local files if it is set to.
 */
final class Offload {

	/**
	 * Hooks Offload Media's filters and the end of a job.
	 */
	public static function register(): void {
		add_filter( 'as3cf_pre_update_attachment_metadata', array( self::class, 'defer_upload' ), 10, 3 );
		add_filter( 'as3cf_remove_local_files', array( self::class, 'hold_removal' ), 10, 3 );
		add_action( 'open_optimizer_job_completed', array( self::class, 'upload_result' ) );
		// Before JobService finishes the deleted image's jobs (priority 10).
		add_action( 'delete_attachment', array( self::class, 'on_delete_attachment' ), 5 );
	}

	/**
	 * Attachments being deleted in this request.
	 *
	 * @var int[]
	 */
	private static array $deleting = array();

	/**
	 * Notes an attachment being deleted: its jobs finish during the deletion,
	 * and uploading it then would only send files Offload Media is about to
	 * remove.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function on_delete_attachment( int $attachment_id ): void {
		self::$deleting[] = $attachment_id;
	}

	/**
	 * Cancels Offload Media's handling of a metadata save while the image has
	 * an unfinished job.
	 *
	 * @param mixed $cancel        Whether to cancel.
	 * @param mixed $data          Metadata being saved.
	 * @param mixed $attachment_id Attachment ID.
	 * @return mixed
	 */
	public static function defer_upload( $cancel, $data, $attachment_id ) {
		if ( false === $cancel && is_numeric( $attachment_id ) && JobRepository::active_job_for( (int) $attachment_id ) ) {
			return true;
		}
		return $cancel;
	}

	/**
	 * Keeps the local files of an image the plugin hasn't optimized yet.
	 *
	 * @param mixed $files  Paths Offload Media is about to delete.
	 * @param mixed $item   Offload Media's item.
	 * @param mixed $source { id, source_type }.
	 * @return mixed
	 */
	public static function hold_removal( $files, $item, $source ) {
		if ( ! is_array( $source ) || 'media-library' !== ( $source['source_type'] ?? '' ) || empty( $source['id'] ) ) {
			return $files;
		}
		return self::pending( (int) $source['id'] ) ? array() : $files;
	}

	/**
	 * Saves the metadata of a finished job's image once, so Offload Media
	 * uploads its files (and removes them locally if set to).
	 *
	 * @param int $job_id Job ID.
	 */
	public static function upload_result( int $job_id ): void {
		if ( ! class_exists( 'Amazon_S3_And_CloudFront', false ) ) {
			return;
		}
		$job = JobRepository::job( $job_id );
		if ( ! $job ) {
			return;
		}
		$attachment_id = (int) $job['attachment_id'];
		if ( ! in_array( $attachment_id, self::$deleting, true ) && ! JobRepository::active_job_for( $attachment_id ) ) {
			// No files changed here: the save only hands the result to Offload Media.
			Disk::update_filesizes( $attachment_id, array() );
		}
	}

	/**
	 * Whether Offload Media puts this image's files in its bucket: the image
	 * is already there, or every upload is copied there (`copy-to-s3`).
	 * Versions in other formats stay local and its URLs point to the bucket,
	 * so such an image gets no versions and none are served. Checked against
	 * Offload Media 3.4.4 (`$as3cf`).
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function offloads( int $attachment_id ): bool {
		global $as3cf;
		if ( ! class_exists( 'Amazon_S3_And_CloudFront', false ) || ! is_object( $as3cf ) ) {
			return false;
		}
		if ( method_exists( $as3cf, 'get_setting' ) && $as3cf->get_setting( 'copy-to-s3' ) ) {
			return true;
		}
		// Offloaded, whether or not its URLs are rewritten right now.
		return method_exists( $as3cf, 'is_attachment_served_by_provider' )
			&& (bool) $as3cf->is_attachment_served_by_provider( $attachment_id, true );
	}

	/**
	 * Whether an image has an unfinished job, or is about to get one from
	 * automatic optimization.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function pending( int $attachment_id ): bool {
		if ( JobRepository::active_job_for( $attachment_id ) ) {
			return true;
		}
		return Settings::get()['automatic']
			&& Settings::is_setup_complete()
			&& 0 === State::get( $attachment_id )['last_job_id']
			&& Support::is_supported( $attachment_id );
	}
}
