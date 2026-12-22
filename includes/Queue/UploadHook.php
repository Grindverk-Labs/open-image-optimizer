<?php
/**
 * Automatic optimization of new uploads.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Queue;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Install\Migrations;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\Support;
use OpenOptimizer\Settings\Settings;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Queues a priority-1 job for each new supported upload once WordPress has
 * made its sizes:
 *
 * - Server pipeline (classic uploader, REST, WP-CLI, apps): at
 *   `wp_generate_attachment_metadata` with context `create`.
 * - Block editor with client-side processing: the upload request sets
 *   `generate_sub_sizes=false` and has no sizes yet, so wait; the sizes are
 *   sideloaded, then `/finalize` runs the filter with context `update`.
 * - An upload whose sizes failed (the server ran out of memory or time) is
 *   finished by the client's retry, REST `/post-process` or admin-ajax
 *   `media-create-image-subsizes`, again with context `update`. It is
 *   queued then, unless the first pass already got that far.
 *
 * The filter runs before the metadata is saved, so the job is built from
 * the metadata it passes.
 */
final class UploadHook {

	/** Errors from JobService::start() that are no problem. */
	private const NOTHING_TO_QUEUE = array(
		'open_optimizer_busy',
		'open_optimizer_nothing_to_do',
		'open_optimizer_unsupported',
		'open_optimizer_shared',
	);

	/**
	 * The REST request being dispatched, if any.
	 *
	 * @var WP_REST_Request|null
	 */
	private static ?WP_REST_Request $request = null;

	/**
	 * Hooks the upload filter and tracks the current REST request.
	 */
	public static function register(): void {
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'on_metadata' ), 1000, 3 );
		add_filter( 'rest_pre_dispatch', array( self::class, 'remember_request' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'forget_request' ) );
	}

	/**
	 * Remembers the REST request (rest_pre_dispatch).
	 *
	 * @param mixed $result  Short-circuit value, passed through.
	 * @param mixed $server  REST server.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public static function remember_request( $result, $server, $request ) {
		if ( $request instanceof WP_REST_Request ) {
			self::$request = $request;
		}
		return $result;
	}

	/**
	 * Forgets the REST request (rest_post_dispatch).
	 *
	 * @param mixed $response Response, passed through.
	 * @return mixed
	 */
	public static function forget_request( $response ) {
		self::$request = null;
		return $response;
	}

	/**
	 * Filter callback for wp_generate_attachment_metadata.
	 *
	 * @param mixed  $metadata      Attachment metadata, passed through.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $context       create or update.
	 * @return mixed
	 */
	public static function on_metadata( $metadata, $attachment_id = 0, $context = 'create' ) {
		if ( is_array( $metadata ) && self::ends_upload( (string) $context, (int) $attachment_id ) ) {
			self::enqueue( (int) $attachment_id, $metadata );
		}
		return $metadata;
	}

	/**
	 * Whether this metadata pass is the end of an upload: its sizes are made.
	 *
	 * @param string $context       create or update.
	 * @param int    $attachment_id Attachment ID.
	 */
	private static function ends_upload( string $context, int $attachment_id ): bool {
		$request = self::$request;
		$route   = $request ? $request->get_route() : '';
		if ( 'create' === $context ) {
			// The block editor makes the sizes itself and finalizes later.
			return ! ( $request && 'POST' === $request->get_method() && '/wp/v2/media' === $route && false === $request['generate_sub_sizes'] );
		}
		if ( 'update' !== $context ) {
			return false;
		}
		// Finalize (idempotent on retry, or after a client-side conversion
		// that already created sizes) and post-processing retries only queue
		// when no job has run for this attachment yet.
		if ( ! empty( State::get( $attachment_id )['last_job_id'] ) ) {
			return false;
		}
		if ( 1 === preg_match( '#^/wp/v2/media/\d+/finalize$#', $route ) ) {
			return true;
		}
		return self::is_retry( $route );
	}

	/**
	 * Whether this request finishes the sizes of an upload that failed
	 * part-way (core's post-processing retry).
	 *
	 * @param string $route Current REST route, or ''.
	 */
	private static function is_retry( string $route ): bool {
		if ( 1 === preg_match( '#^/wp/v2/media/\d+/post-process$#', $route ) ) {
			return true;
		}
		// Core checks the nonce before it calls wp_update_image_subsizes().
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return wp_doing_ajax() && 'media-create-image-subsizes' === $action;
	}

	/**
	 * Queues an upload job, if automatic optimization applies.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $metadata      The metadata about to be saved.
	 */
	public static function enqueue( int $attachment_id, array $metadata ): void {
		// Uploads that arrive while the site is paused are queued when it ends.
		if ( Migrations::paused() ) {
			return;
		}
		$settings = Settings::get();
		if ( ! $settings['automatic'] || ! Settings::is_setup_complete() ) {
			return;
		}

		/**
		 * Filters whether a new upload is queued for automatic optimization.
		 *
		 * @param bool $enqueue       Whether to queue it. Default true.
		 * @param int  $attachment_id Attachment ID.
		 */
		if ( ! apply_filters( 'open_optimizer_enqueue_upload', true, $attachment_id ) ) {
			return;
		}

		$owner = self::owner( $attachment_id );
		// The saved metadata doesn't have the new sizes yet.
		$job = FileSet::with_metadata( $attachment_id, $metadata, static fn() => JobService::start( $attachment_id, $owner, false, 'upload' ) );
		// Nobody sees this error. Those not logged mean there is nothing to queue.
		if ( is_wp_error( $job ) && ! in_array( $job->get_error_code(), self::NOTHING_TO_QUEUE, true ) && Support::is_supported( $attachment_id ) ) {
			$reason = JobService::REFUSALS[ $job->get_error_code() ] ?? 'not-queued';
			Logger::log_skip( $attachment_id, $owner, $reason, $job->get_error_data()['files'] ?? array() );
		}
	}

	/**
	 * Who owns an upload job: the uploader, else the attachment's author,
	 * when they may optimize it; otherwise nobody (any manager's runner).
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function owner( int $attachment_id ): int {
		$candidates = array( get_current_user_id(), (int) get_post_field( 'post_author', $attachment_id ) );
		foreach ( $candidates as $user_id ) {
			if ( $user_id && user_can( $user_id, Capabilities::OPTIMIZE, $attachment_id ) ) {
				return $user_id;
			}
		}
		return 0;
	}
}
