<?php
/**
 * Attachments deleted as another post type, without delete_attachment.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Plugin
 */
class DeletedPostsTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	/**
	 * Records every file of an attachment as optimized, with its original kept.
	 *
	 * @param int $id Attachment ID.
	 * @return string[] Paths of its originals.
	 */
	private function optimize( int $id ): array {
		$copies = array();
		foreach ( FileSet::for_attachment( $id ) as $file ) {
			$this->assertTrue( OriginalStore::keep( $id, $file ) );
			State::record_file( $id, $file['key'], array( 'optimized_sha1' => $file['fingerprint'] ) );
			$copies[] = OriginalStore::path( $file['key'] );
		}
		return $copies;
	}

	/**
	 * Moves an attachment to Media Cleaner's trash: its post type changes,
	 * its meta stays.
	 *
	 * @param int $id Attachment ID.
	 */
	private function park( int $id ): void {
		$parked = wp_update_post(
			array(
				'ID'        => $id,
				'post_type' => 'wmpc-trash',
			),
			true
		);
		$this->assertSame( $id, $parked );
	}

	public function test_a_parked_attachment_keeps_its_copies_until_it_is_deleted(): void {
		$id     = $this->upload( 'photo.jpg' );
		$copies = $this->optimize( $id );
		$usage  = OriginalStore::usage();
		$bytes  = array_sum( array_column( State::originals( $id ), 'bytes' ) );

		$this->park( $id );
		foreach ( $copies as $copy ) {
			$this->assertFileExists( $copy, 'Media Cleaner can still restore it.' );
		}

		wp_delete_post( $id, true );
		foreach ( $copies as $copy ) {
			$this->assertFileDoesNotExist( $copy );
		}
		$this->assertSame( $usage - $bytes, OriginalStore::usage() );
	}

	public function test_a_parked_attachment_hands_shared_copies_over(): void {
		$id    = $this->upload( 'photo.jpg' );
		$heir  = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Translation',
				'post_status'    => 'inherit',
			),
			(string) get_attached_file( $id )
		);
		$keys  = array_keys( FileSet::for_attachment( $id ) );
		$files = $this->optimize( $id );

		$this->park( $id );
		wp_delete_post( $id, true );

		$this->assertSame( $keys, array_keys( State::originals( $heir ) ) );
		foreach ( $files as $copy ) {
			$this->assertFileExists( $copy );
		}
	}

	public function test_deleting_a_parked_attachment_settles_its_job_and_bulk_run(): void {
		$queued = $this->upload( 'photo.jpg' );
		$job    = JobService::start( $queued, $this->admin );
		$this->assertIsArray( $job );
		$waiting = $this->upload( 'photo.webp' );
		$run     = BulkService::start( $this->admin, 'selected', array( $waiting ), array() );
		$this->assertIsArray( $run );

		foreach ( array( $queued, $waiting ) as $id ) {
			$this->park( $id );
			wp_delete_post( $id, true );
		}

		$this->assertSame( array( 'deleted' ), array_unique( array_map( static fn( $i ) => $i['result']['reason'] ?? null, JobRepository::items( $job['id'] ) ) ) );
		$this->assertSame( 'done', JobRepository::job( $job['id'] )['status'] );
		$this->assertSame( 1, BulkRepository::counts( $run['id'] )['skipped'] );
		$this->assertSame( 'done', BulkRepository::run( $run['id'] )['status'] );
	}

	public function test_a_post_that_was_never_an_attachment_is_left_alone(): void {
		$id     = $this->upload( 'photo.jpg' );
		$copies = $this->optimize( $id );
		$post   = self::factory()->post->create();
		// Our meta without an attached file: deleting it must not purge the keys it names.
		update_post_meta( $post, State::ORIGINALS_META, State::originals( $id ) );

		wp_delete_post( $post, true );

		foreach ( $copies as $copy ) {
			$this->assertFileExists( $copy );
		}
	}
}
