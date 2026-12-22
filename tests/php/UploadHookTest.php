<?php
/**
 * Automatic upload queueing tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\UploadHook;
use OpenOptimizer\Settings\Settings;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Queue\UploadHook
 */
class UploadHookTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
		tear_down as uploads_tear_down;
	}

	/**
	 * Author uploading.
	 *
	 * @var int
	 */
	private int $author;

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $this->author );
		$this->configure( true, true );
	}

	public function tear_down(): void {
		UploadHook::forget_request( null );
		$this->uploads_tear_down();
	}

	/**
	 * Sets the two settings that gate automatic optimization.
	 *
	 * @param bool $setup     Setup confirmed.
	 * @param bool $automatic Automatic optimization on.
	 */
	private function configure( bool $setup, bool $automatic ): void {
		Settings::update(
			array_merge(
				Settings::get(),
				array(
					'setup_complete' => $setup,
					'automatic'      => $automatic,
				)
			)
		);
	}

	/**
	 * The attachment's active job, if any.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>|null
	 */
	private function job( int $id ): ?array {
		return JobRepository::active_job_for( $id );
	}

	public function test_server_pipeline_uploads_are_queued_at_priority_one(): void {
		$id  = $this->upload( 'photo.jpg' );
		$job = $this->job( $id );
		$this->assertNotNull( $job );
		$this->assertSame( 'upload', $job['type'] );
		$this->assertSame( 1, $job['priority'] );
		$this->assertSame( 'queued', $job['status'] );
		$this->assertSame( $this->author, $job['owner_id'] );
		$this->assertFalse( $job['options']['pngLossy'], 'Automatic uploads are lossless for PNG.' );
		$this->assertSame( array_keys( FileSet::for_attachment( $id ) ), array_column( JobRepository::items( $job['id'] ), 'file_key' ) );
	}

	public function test_nothing_is_queued_before_setup_or_when_manual(): void {
		$this->configure( false, true );
		$this->assertNull( $this->job( $this->upload( 'photo.jpg' ) ) );
		$this->configure( true, false );
		$this->assertNull( $this->job( $this->upload( 'photo.jpg' ) ) );
	}

	public function test_a_filter_can_skip_an_upload(): void {
		add_filter( 'open_optimizer_enqueue_upload', '__return_false' );
		$this->assertNull( $this->job( $this->upload( 'photo.jpg' ) ) );
	}

	public function test_block_editor_uploads_wait_for_finalize(): void {
		$this->configure( false, false );
		$id   = $this->upload( 'photo.jpg' );
		$meta = wp_get_attachment_metadata( $id );
		$this->configure( true, true );

		// The upload request: sizes come later from the browser.
		$create = new WP_REST_Request( 'POST', '/wp/v2/media' );
		$create->set_param( 'generate_sub_sizes', false );
		UploadHook::remember_request( null, null, $create );
		$saved = $meta;
		unset( $saved['sizes'] );
		UploadHook::on_metadata( $saved, $id, 'create' );
		$this->assertNull( $this->job( $id ) );

		// Finalize: the filter sees every size before core saves them.
		wp_update_attachment_metadata( $id, $saved );
		UploadHook::remember_request( null, null, new WP_REST_Request( 'POST', "/wp/v2/media/$id/finalize" ) );
		UploadHook::on_metadata( $meta, $id, 'update' );
		$job = $this->job( $id );
		$this->assertNotNull( $job );
		$this->assertCount( 1 + count( $meta['sizes'] ), JobRepository::items( $job['id'] ), 'The full file and every new size.' );
	}

	public function test_finalize_does_not_queue_a_duplicate_job(): void {
		$this->configure( false, false );
		$id   = $this->upload( 'photo.jpg' );
		$meta = wp_get_attachment_metadata( $id );
		$this->configure( true, true );

		// Initial upload already queued a job (e.g. generate_sub_sizes=true or first finalize).
		UploadHook::remember_request( null, null, new WP_REST_Request( 'POST', "/wp/v2/media/$id/finalize" ) );
		UploadHook::on_metadata( $meta, $id, 'update' );
		$job = $this->job( $id );
		$this->assertNotNull( $job );

		// A retried /finalize after the first job finished must not queue another job.
		JobService::cancel( $job['id'] );
		UploadHook::on_metadata( $meta, $id, 'update' );
		$this->assertNull( $this->job( $id ) );
	}

	public function test_rest_media_edit_queues_the_new_attachment(): void {
		$this->configure( false, false );
		$source = $this->upload( 'photo.jpg' );
		$edited = $this->upload( 'photo.jpg' );
		$meta   = wp_get_attachment_metadata( $edited );
		$this->configure( true, true );

		UploadHook::remember_request( null, null, new WP_REST_Request( 'POST', "/wp/v2/media/$source/edit" ) );
		UploadHook::on_metadata( $meta, $edited, 'create' );
		$job = $this->job( $edited );
		$this->assertNotNull( $job );
		$this->assertSame( 'upload', $job['type'] );
	}

	public function test_uploads_finished_by_a_post_process_retry_are_queued_once(): void {
		$this->configure( false, false );
		$id   = $this->upload( 'photo.jpg' );
		$meta = wp_get_attachment_metadata( $id );
		$this->configure( true, true );

		// The first pass died before the create filter; the client retries.
		UploadHook::remember_request( null, null, new WP_REST_Request( 'POST', "/wp/v2/media/$id/post-process" ) );
		UploadHook::on_metadata( $meta, $id, 'update' );
		$job = $this->job( $id );
		$this->assertNotNull( $job );

		// Another retry after that job finished doesn't queue it again.
		JobService::cancel( $job['id'] );
		UploadHook::on_metadata( $meta, $id, 'update' );
		$this->assertNull( $this->job( $id ) );
	}

	public function test_admin_ajax_retries_are_queued(): void {
		$this->configure( false, false );
		$id = $this->upload( 'photo.jpg' );
		$this->configure( true, true );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_REQUEST['action'] = 'media-create-image-subsizes';
		try {
			UploadHook::on_metadata( wp_get_attachment_metadata( $id ), $id, 'update' );
		} finally {
			unset( $_REQUEST['action'] );
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
		$this->assertNotNull( $this->job( $id ) );
	}

	public function test_other_metadata_updates_are_ignored(): void {
		$this->configure( false, false );
		$id = $this->upload( 'photo.jpg' );
		$this->configure( true, true );
		UploadHook::on_metadata( wp_get_attachment_metadata( $id ), $id, 'update' );
		$this->assertNull( $this->job( $id ) );
	}

	/**
	 * Applies core's filter as at the end of a full rebuild of the sizes.
	 *
	 * @param int $id Attachment ID.
	 */
	private function rebuilt( int $id ): void {
		apply_filters( 'wp_generate_attachment_metadata', wp_get_attachment_metadata( $id ), $id, 'create' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
	}

	public function test_a_refused_job_is_logged(): void {
		$this->configure( true, false );
		$id   = $this->upload( 'photo.jpg' );
		$path = (string) get_attached_file( $id );
		$file = (array) FileSet::file( $id, (string) FileSet::key_for( $path ) );
		// An interrupted second optimization: the file is older than its record.
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		State::record_file( $id, $file['key'], array( 'optimized_sha1' => sha1( 'unpublished' ) ) );
		file_put_contents( $path, file_get_contents( $path ) . 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file on local disk.
		touch( $path, time() - HOUR_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file on local disk.

		$this->configure( true, true );
		$this->rebuilt( $id );
		$this->assertNull( $this->job( $id ) );
		$rows = Logger::for_attachment( $id );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'skipped', $rows[0]['outcome'] );
		$this->assertSame( 'original-conflict', $rows[0]['reason'] );
		$this->assertSame( $file['key'], $rows[0]['files'][0]['key'] );
		$this->assertSame( $this->author, $rows[0]['user_id'] );
	}

	public function test_a_job_that_cannot_be_queued_now_is_logged(): void {
		set_transient( RestoreAll::RUNNING, 1, MINUTE_IN_SECONDS );
		$id = $this->upload( 'photo.jpg' );
		delete_transient( RestoreAll::RUNNING );
		$this->assertNull( $this->job( $id ) );
		$this->assertSame( array( 'not-queued' ), array_column( Logger::for_attachment( $id ), 'reason' ) );
	}

	public function test_a_job_that_is_not_needed_is_not_logged(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->assertNotNull( $this->job( $id ) );
		$this->rebuilt( $id );
		$this->assertSame( array(), Logger::for_attachment( $id ), 'Its job is still waiting.' );
	}

	public function test_owner_is_the_uploader_else_the_author_else_nobody(): void {
		$this->configure( false, false );
		$id = $this->upload( 'photo.jpg' );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_author' => $this->author,
			)
		);
		$this->configure( true, true );

		wp_set_current_user( 0 ); // E.g. WP-CLI without --user.
		UploadHook::enqueue( $id, wp_get_attachment_metadata( $id ) );
		$this->assertSame( $this->author, $this->job( $id )['owner_id'] );

		$other = $this->upload( 'photo.jpg' );
		wp_update_post(
			array(
				'ID'          => $other,
				'post_author' => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			)
		);
		$this->assertNotNull( $this->job( $other ) );
		$this->assertSame( 0, $this->job( $other )['owner_id'], 'No one who may optimize it: any manager\'s runner.' );
	}
}
