<?php
/**
 * WP Offload Media's uploads and local removal around the plugin's jobs.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Integrations\WpOffloadMedia;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

require_once __DIR__ . '/stubs/OffloadMedia.php';

/**
 * @covers \OpenOptimizer\Integrations\WpOffloadMedia
 */
class WpOffloadMediaTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * Attachments Offload Media would have uploaded, once per metadata save.
	 *
	 * @var int[]
	 */
	private array $uploads = array();

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// Offload Media handles every metadata save at priority 110, unless cancelled.
		add_filter(
			'wp_update_attachment_metadata',
			function ( $data, $attachment_id ) {
				if ( false === apply_filters( 'as3cf_pre_update_attachment_metadata', false, $data, $attachment_id, null ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Offload Media's filter.
					$this->uploads[] = (int) $attachment_id;
				}
				return $data;
			},
			110,
			2
		);
	}

	/**
	 * Sets the two settings that gate automatic optimization.
	 *
	 * @param bool $automatic Automatic optimization on (setup confirmed).
	 */
	private function automatic( bool $automatic ): void {
		Settings::update(
			array_merge(
				Settings::get(),
				array(
					'setup_complete' => true,
					'automatic'      => $automatic,
				)
			)
		);
	}

	/**
	 * What Offload Media would remove for an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return mixed
	 */
	private function removal( int $id ) {
		$source = array(
			'id'          => $id,
			'source_type' => 'media-library',
		);
		return apply_filters( 'as3cf_remove_local_files', array( '/uploads/a.jpg' ), null, $source ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Offload Media's filter.
	}

	/**
	 * Optimizes every file of an attachment with recompressed copies.
	 *
	 * @param int $id Attachment ID.
	 */
	private function optimize_all( int $id ): void {
		$job = JobService::start( $id, get_current_user_id() );
		$this->assertIsArray( $job );
		foreach ( $job['items'] as $item ) {
			$item = (array) JobRepository::item( $item['id'] );
			$this->assertIsArray( JobService::claim_item( $item ) );
			$item   = (array) JobRepository::item( $item['id'] );
			$path   = (string) FileSet::path_for( $item['file_key'] );
			$editor = wp_get_image_editor( $path );
			$editor->set_quality( 30 );
			$saved = $editor->save( $this->temp_path( 'optimized.jpg' ), 'image/jpeg' );
			$this->assertIsArray( $saved );
			$report = array(
				'outcome'   => 'optimized',
				'elapsedMs' => 5,
			);
			$result = JobService::record( $item, $report, $saved['path'] );
			$this->assertSame( 'done', $result['status'] );
		}
	}

	public function test_a_job_uploads_once_when_it_finishes(): void {
		$this->automatic( false );
		$id = $this->upload( 'photo.jpg' );
		$this->assertGreaterThan( 1, count( FileSet::for_attachment( $id ) ) );
		$this->uploads = array();

		$this->optimize_all( $id );

		$this->assertSame( array( $id ), $this->uploads, 'Per-file saves are skipped; the finished job saves once.' );
	}

	public function test_deleting_an_image_with_a_job_does_not_upload_it(): void {
		// Deleting the image finishes its job inside delete_attachment, before Offload Media removes its objects.
		$this->automatic( false );
		$id = $this->upload( 'photo.jpg' );
		$this->assertIsArray( JobService::start( $id, get_current_user_id() ) );
		$this->uploads = array();

		wp_delete_attachment( $id, true );

		$this->assertNull( JobRepository::active_job_for( $id ), 'The job finished.' );
		$this->assertSame( array(), $this->uploads );
	}

	public function test_deleting_a_parked_image_with_a_job_does_not_upload_it(): void {
		// Media Cleaner's trash changes the post type, so WordPress fires before_delete_post but not delete_attachment.
		$this->automatic( false );
		$id = $this->upload( 'photo.jpg' );
		$this->assertIsArray( JobService::start( $id, get_current_user_id() ) );
		$this->assertSame(
			$id,
			wp_update_post(
				array(
					'ID'        => $id,
					'post_type' => 'wmpc-trash',
				),
				true
			)
		);
		$this->uploads = array();

		wp_delete_post( $id, true );

		$this->assertNull( JobRepository::active_job_for( $id ), 'The job finished.' );
		$this->assertSame( array(), $this->uploads );
	}

	public function test_saves_outside_a_job_are_left_to_offload_media(): void {
		$this->automatic( false );
		$id            = $this->upload( 'photo.jpg' );
		$this->uploads = array();

		wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $id, true ) );

		$this->assertSame( array( $id ), $this->uploads );
	}

	public function test_a_new_upload_keeps_its_files_until_its_job_finishes(): void {
		$this->automatic( true );
		$id = $this->upload( 'photo.jpg' );
		$this->assertNotNull( JobRepository::active_job_for( $id ), 'Automatic optimization queued it.' );
		$this->assertSame( array(), $this->removal( $id ) );

		JobService::cancel( (int) JobRepository::active_job_for( $id )['id'] );

		$this->assertSame( array( '/uploads/a.jpg' ), $this->removal( $id ), 'A finished job releases the files.' );
	}

	public function test_files_are_kept_before_the_upload_job_exists(): void {
		// Offload Media removes files inside the metadata pass, before the plugin queues the job.
		$this->automatic( true );
		add_filter( 'open_optimizer_enqueue_upload', '__return_false' );
		$id = $this->upload( 'photo.jpg' );

		$this->assertNull( JobRepository::active_job_for( $id ) );
		$this->assertSame( array(), $this->removal( $id ) );
	}

	public function test_files_are_removed_when_nothing_will_optimize_them(): void {
		$this->automatic( false );
		$id = $this->upload( 'photo.jpg' );
		$this->assertSame( array( '/uploads/a.jpg' ), $this->removal( $id ), 'Automatic optimization off.' );

		$this->automatic( true );
		$pdf = self::factory()->attachment->create( array( 'post_mime_type' => 'application/pdf' ) );
		$this->assertSame( array( '/uploads/a.jpg' ), $this->removal( $pdf ), 'Unsupported.' );

		$source = array(
			'id'          => $id,
			'source_type' => 'other',
		);
		$other  = apply_filters( 'as3cf_remove_local_files', array( '/uploads/b.jpg' ), null, $source ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Offload Media's filter.
		$this->assertSame( array( '/uploads/b.jpg' ), $other, 'Not a media library item.' );
	}

	public function test_the_filters_are_hooked(): void {
		$this->assertSame( 10, has_filter( 'as3cf_pre_update_attachment_metadata', array( WpOffloadMedia::class, 'defer_upload' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Offload Media's filter.
		$this->assertSame( 10, has_filter( 'as3cf_remove_local_files', array( WpOffloadMedia::class, 'hold_removal' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Offload Media's filter.
		$this->assertSame( 10, has_action( 'open_optimizer_job_completed', array( WpOffloadMedia::class, 'upload_result' ) ) );
		$this->assertSame( 10, has_filter( 'open_optimizer_is_offloaded', array( WpOffloadMedia::class, 'is_offloaded' ) ) );
		foreach ( array( 'delete_attachment', 'before_delete_post' ) as $hook ) {
			$this->assertSame( 5, has_action( $hook, array( WpOffloadMedia::class, 'note_deletion' ) ), 'Before the jobs are finished (10).' );
		}
	}
}
