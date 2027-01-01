<?php
/**
 * Job, replacer and logger tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\Replacer;
use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Queue\Lock;
use OpenOptimizer\Settings\Settings;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test files on local disk.

/**
 * @covers \OpenOptimizer\Queue\JobService
 * @covers \OpenOptimizer\Queue\JobRepository
 * @covers \OpenOptimizer\Media\Replacer
 * @covers \OpenOptimizer\Log\Logger
 */
class JobServiceTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * Author running the jobs.
	 *
	 * @var int
	 */
	private int $author;

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install(); // Temporary tables, dropped after each test.
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $this->author );
	}

	/**
	 * Writes a recompressed copy of a file, standing in for the browser's
	 * output: same format and dimensions, fewer bytes.
	 *
	 * @param string $path Source file.
	 * @return string Temp path.
	 */
	private function optimized_copy( string $path ): string {
		$editor = wp_get_image_editor( $path );
		$this->assertNotWPError( $editor );
		$editor->set_quality( 30 );
		$mime  = (string) wp_get_image_mime( $path );
		$saved = $editor->save( $this->temp_path( 'optimized.' . wp_get_default_extension_for_mime_type( $mime ) ), $mime );
		$this->assertIsArray( $saved );
		return $saved['path'];
	}

	/**
	 * A temp copy of a file.
	 *
	 * @param string $path File.
	 */
	private function copy_of( string $path ): string {
		$tmp = $this->temp_path( wp_basename( $path ) );
		copy( $path, $tmp );
		return $tmp;
	}

	/**
	 * Starts a job and returns it.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	private function start( int $id ): array {
		$job = JobService::start( $id, get_current_user_id() );
		$this->assertIsArray( $job );
		return $job;
	}

	/**
	 * An item, leased by the current user if it isn't yet.
	 *
	 * @param int $item_id Item ID.
	 * @return array<string, mixed>
	 */
	private function leased( int $item_id ): array {
		$item = (array) JobRepository::item( $item_id );
		if ( '' === $item['lease_token'] && 'queued' === $item['status'] ) {
			$this->assertIsArray( JobService::claim_item( $item ) );
			$item = (array) JobRepository::item( $item_id );
		}
		return $item;
	}

	/**
	 * Submits an optimized file for an item.
	 *
	 * @param int         $item_id Item ID.
	 * @param string|null $upload  Optimized file, or null to make one.
	 * @return array<string, mixed>
	 */
	private function submit( int $item_id, ?string $upload = null ): array {
		$item   = $this->leased( $item_id );
		$path   = (string) FileSet::path_for( $item['file_key'] );
		$upload = $upload ?? $this->optimized_copy( $path );
		$this->assertNull( JobService::authorize( $item, $item['lease_token'] ) );
		return JobService::record(
			$item,
			array(
				'outcome'   => 'optimized',
				'elapsedMs' => 5,
			),
			$upload
		);
	}

	public function test_optimizes_every_file_in_place(): void {
		$id      = $this->upload( 'photo.jpg' );
		$before  = FileSet::for_attachment( $id );
		$url     = wp_get_attachment_url( $id );
		$purged  = array();
		$replace = 0;
		add_action(
			'open_optimizer_purge_cache',
			static function ( $attachment_id, $urls ) use ( &$purged ): void {
				$purged[] = $urls;
			},
			10,
			2
		);
		add_action(
			'open_optimizer_file_replaced',
			static function () use ( &$replace ): void {
				++$replace;
			}
		);

		$job = $this->start( $id );
		$this->assertSame( 'queued', $job['status'] );
		$this->assertSame( array_keys( $before ), array_column( $job['items'], 'fileKey' ) );
		$this->assertSame( 'manual', $job['type'] );
		$this->assertFalse( $job['options']['pngLossy'] );

		foreach ( $job['items'] as $item ) {
			$this->assertSame( 'done', $this->submit( $item['id'] )['status'] );
		}

		$after = FileSet::for_attachment( $id );
		foreach ( $before as $key => $file ) {
			$this->assertLessThan( $file['bytes'], $after[ $key ]['bytes'], $key );
			$this->assertSame( array( $file['width'], $file['height'] ), array( $after[ $key ]['width'], $after[ $key ]['height'] ) );
			$this->assertSame( $file['fingerprint'], sha1_file( OriginalStore::path( $key ) ), 'The original is kept.' );
			$this->assertSame( $after[ $key ]['bytes'], $after[ $key ]['optimized']['optimized_bytes'] );
			$this->assertTrue( $after[ $key ]['eligible'], 'Re-optimization from the original is allowed.' );
		}
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( filesize( get_attached_file( $id ) ), wp_get_attachment_metadata( $id )['filesize'] );
		$this->assertSame( count( $before ), $replace );

		$this->assertSame( 'done', JobRepository::job( $job['id'] )['status'] );
		$this->assertCount( 1, $purged, 'Cache hook fires once per attachment.' );
		$this->assertContains( $url, $purged[0] );

		$log = Logger::for_attachment( $id );
		$this->assertCount( 1, $log );
		$this->assertSame( 'optimized', $log[0]['outcome'] );
		$this->assertSame( $this->author, (int) $log[0]['user_id'] );
		$this->assertSame( array_sum( array_column( $before, 'bytes' ) ), (int) $log[0]['source_bytes'] );
		$this->assertCount( count( $before ), $log[0]['files'] );
		$this->assertSame( 82, $log[0]['settings']['quality']['jpeg'] );
	}

	public function test_start_rejects_busy_unsupported_and_finished_items(): void {
		$id  = $this->upload( 'photo.jpg' );
		$job = $this->start( $id );

		$busy = JobService::start( $id, $this->author );
		$this->assertWPError( $busy );
		$this->assertSame( 409, $busy->get_error_data()['status'] );
		$this->assertSame( $job['id'], $busy->get_error_data()['job_id'] );
		$this->assertStringContainsString( get_userdata( $this->author )->display_name, $busy->get_error_message() );

		JobService::cancel( $job['id'] );
		$this->assertSame( 'cancelled', JobRepository::job( $job['id'] )['status'] );
		$this->assertSame( array( 'cancelled' ), array_unique( array_column( JobRepository::items( $job['id'] ), 'status' ) ) );
		$this->assertSame( 'cancelled', Logger::for_attachment( $id )[0]['outcome'] );
		$this->assertIsArray( JobService::start( $id, $this->author ), 'A cancelled job frees the item.' );

		$gif = self::factory()->attachment->create( array( 'post_mime_type' => 'image/gif' ) );
		$this->assertSame( 400, JobService::start( $gif, $this->author )->get_error_data()['status'] );
	}

	public function test_lease_owner_and_token_are_checked(): void {
		$id   = $this->upload( 'photo.jpg' );
		$job  = $this->start( $id );
		$item = $this->leased( $job['items'][0]['id'] );

		$this->assertSame( 'open_optimizer_bad_lease', JobService::authorize( $item, 'wrong' )->get_error_code() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, JobService::authorize( $item, $item['lease_token'] )->get_error_data()['status'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNull( JobService::authorize( $item, $item['lease_token'] ), 'Managers may act on any job.' );

		wp_set_current_user( $this->author );
		$this->submit( $item['id'] );
		$this->assertInstanceOf( WP_Error::class, JobService::authorize( $this->leased( $item['id'] ), $item['lease_token'] ), 'A finished item takes no more results.' );
	}

	/**
	 * @return array<string, array{0: callable(string, callable(string): string): string, 1: string, 2: string}>
	 */
	public function rejected_uploads(): array {
		return array(
			'wrong format' => array(
				static function ( string $path, callable $tmp ): string {
					$editor = wp_get_image_editor( $path );
					return $editor->save( $tmp( 'wrong.png' ), 'image/png' )['path'];
				},
				'failed',
				'mime-mismatch',
			),
			'resized'      => array(
				static function ( string $path, callable $tmp ): string {
					$editor = wp_get_image_editor( $path );
					$editor->resize( 100, 100 );
					$editor->set_quality( 30 );
					return $editor->save( $tmp( 'small.jpg' ), 'image/jpeg' )['path'];
				},
				'failed',
				'dimensions-changed',
			),
			'not smaller'  => array(
				static function ( string $path, callable $tmp ): string {
					$copy = $tmp( 'same.jpg' );
					copy( $path, $copy );
					return $copy;
				},
				'skipped',
				'not-smaller',
			),
			'not an image' => array(
				static function ( string $path, callable $tmp ): string {
					$text = $tmp( 'text.jpg' );
					file_put_contents( $text, 'hello' );
					return $text;
				},
				'failed',
				'mime-mismatch',
			),
		);
	}

	/**
	 * @dataProvider rejected_uploads
	 *
	 * @param callable $make   Builds the upload from the original path and a temp path factory.
	 * @param string   $status Expected item status.
	 * @param string   $reason Expected reason.
	 */
	public function test_rejected_uploads_leave_the_file_alone( callable $make, string $status, string $reason ): void {
		$id   = $this->upload( 'photo.jpg' );
		$job  = $this->start( $id );
		$item = $job['items'][0];
		$path = (string) FileSet::path_for( $item['fileKey'] );
		$sha1 = sha1_file( $path );

		$result = $this->submit( $item['id'], $make( $path, fn( string $name ): string => $this->temp_path( $name ) ) );

		$this->assertSame( $status, $result['status'] );
		$this->assertSame( $reason, $result['reason'] );
		$this->assertSame( $sha1, sha1_file( $path ) );
		$this->assertSame( array(), State::originals( $id ), 'No original without a replacement.' );
		// A kept file says what a version beside it is measured against.
		if ( 'not-smaller' === $reason ) {
			$this->assertSame( filesize( $path ), $result['source_bytes'] );
		} else {
			$this->assertArrayNotHasKey( 'source_bytes', $result );
		}
	}

	public function test_changed_file_is_skipped_as_stale(): void {
		$id   = $this->upload( 'photo.jpg' );
		$job  = $this->start( $id );
		$item = $job['items'][0];
		$path = (string) FileSet::path_for( $item['fileKey'] );
		$opt  = $this->optimized_copy( $path );
		file_put_contents( $path, file_get_contents( $path ) . 'x' );

		$this->assertSame( 'stale', $this->submit( $item['id'], $opt )['reason'] );

		// Leased before the attachment was deleted: its result is refused.
		$leased = $this->leased( $job['items'][1]['id'] );
		wp_delete_attachment( $id, true );
		$this->assertSame( 'open_optimizer_not_active', JobService::record( $leased, array( 'outcome' => 'optimized' ), $opt )->get_error_code() );
		$this->assertSame( array( 'deleted' ), array_unique( array_filter( array_map( static fn( $i ) => $i['result']['reason'] ?? null, array_slice( JobRepository::items( $job['id'] ), 1 ) ) ) ) );
		$this->assertSame( 'done', JobRepository::job( $job['id'] )['status'], 'Deleting the image finishes its job.' );
		$this->assertSame( 'skipped', Logger::for_attachment( $id )[0]['outcome'] );
	}

	/**
	 * Rewrites a file with a different picture of the same type and size,
	 * the way a plugin that replaces or crops files itself does: no size
	 * hooks name the attachment, so StaleGuard can't see it.
	 *
	 * @param string $path File.
	 */
	private function rewrite( string $path ): void {
		$editor = wp_get_image_editor( $path );
		$this->assertNotWPError( $editor );
		$editor->flip( true, false );
		$this->assertIsArray( $editor->save( $path, (string) wp_get_image_mime( $path ) ) );
		clearstatcache();
	}

	/**
	 * Optimizes every file of an attachment.
	 *
	 * @param int $id Attachment ID.
	 */
	private function optimize_all( int $id ): void {
		foreach ( $this->start( $id )['items'] as $item ) {
			$this->assertSame( 'done', $this->submit( $item['id'] )['status'] );
		}
	}

	/**
	 * Optimizes every file of an attachment, dated an hour ago: what rewrites
	 * them next is newer than their records.
	 *
	 * @param int $id Attachment ID.
	 */
	private function optimize_an_hour_ago( int $id ): void {
		$this->optimize_all( $id );
		$state = State::get( $id );
		foreach ( $state['files'] as &$record ) {
			$record['optimized_at'] -= HOUR_IN_SECONDS;
		}
		unset( $record );
		update_post_meta( $id, State::META, $state );
	}

	/**
	 * A mismatch must not start a job or cost the attachment its original.
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $key Affected file.
	 */
	private function assert_original_conflict( int $id, string $key ): void {
		$copies = State::originals( $id );
		$live   = (string) FileSet::path_for( $key );
		$before = sha1_file( $live );
		$job    = JobService::start( $id, get_current_user_id() );
		$this->assertWPError( $job );
		$this->assertSame( 'open_optimizer_original_conflict', $job->get_error_code() );
		$this->assertStringContainsString( $key, $job->get_error_message() );
		$this->assertNull( JobRepository::active_job_for( $id ) );
		$this->assertSame( $before, sha1_file( $live ) );
		$this->assertSame( $copies, State::originals( $id ) );
		$this->assertSame( $copies[ $key ]['sha1'], sha1_file( OriginalStore::path( $key ) ) );
	}

	public function test_retry_after_interrupted_reoptimization_preserves_the_first_optimization_and_original(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize_all( $id );
		$file  = $this->first_file( $id );
		$key   = $file['key'];
		$usage = OriginalStore::usage();

		// The request stopped after recording a second candidate, before publishing it.
		$candidate = $this->optimized_copy( $file['path'] );
		$record    = $file['optimized'];
		unset( $record['optimized_at'] );
		$record['optimized_sha1']  = sha1_file( $candidate );
		$record['optimized_bytes'] = filesize( $candidate );
		$this->assertNotSame( $file['fingerprint'], $record['optimized_sha1'] );
		$saved = State::record_file( $id, $key, $record );
		$this->assertNotNull( $saved );

		$this->assert_original_conflict( $id, $key );
		$this->assert_original_conflict( $id, $key );
		$this->assertSame( $saved, State::get( $id )['files'][ $key ] );
		$this->assertSame( $usage, OriginalStore::usage() );
		$this->assertContains( $key, OriginalStore::restore( $id, FileSet::with_backups( $id ) )['skipped'] );
		$this->assertSame( $file['fingerprint'], sha1_file( $file['path'] ) );
		$this->assertSame( $file['original']['sha1'], sha1_file( OriginalStore::path( $key ) ) );
	}

	public function test_a_vetoed_record_clear_does_not_start_a_job_from_inconsistent_state(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		State::record_file( $id, $file['key'], array( 'optimized_sha1' => sha1( 'unpublished' ) ) );
		$veto = static fn( $check, $object_id, $key ) => $id === $object_id && State::META === $key ? false : $check;
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		try {
			$error = JobService::start( $id, $this->author );
			$this->assertWPError( $error );
			$this->assertSame( 'open_optimizer_db_error', $error->get_error_code() );
			$this->assertNull( JobRepository::active_job_for( $id ) );
		} finally {
			remove_filter( 'update_post_metadata', $veto );
		}
		$this->assertSame( $file['fingerprint'], sha1_file( OriginalStore::path( $file['key'] ) ) );
	}

	public function test_a_missing_local_file_is_not_an_original_conflict(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		wp_delete_file( $file['path'] );

		$job = $this->start( $id );
		$this->assertNotContains( $file['key'], array_column( $job['items'], 'fileKey' ) );
		$this->assertSame( $file['fingerprint'], sha1_file( OriginalStore::path( $file['key'] ) ) );
	}

	public function test_a_file_rewritten_since_it_was_optimized_needs_review(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize_all( $id );
		$copies = State::originals( $id );
		$key    = (string) array_key_first( $copies );
		$path   = (string) FileSet::path_for( $key );

		$this->rewrite( $path );
		$this->assertTrue( FileSet::file( $id, $key )['changed'] );
		$this->assertFalse( FileSet::file( $id, $key, false )['changed'], 'Only known with a fingerprint.' );
		$this->assert_original_conflict( $id, $key );
	}

	public function test_writing_a_refused_file_again_lets_the_image_be_optimized(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize_all( $id );
		$copies = State::originals( $id );
		$key    = (string) array_key_first( $copies );
		$path   = (string) FileSet::path_for( $key );
		$this->rewrite( $path );
		$this->assert_original_conflict( $id, $key );

		// Its plugin says it wrote the file, even with the same contents.
		StaleGuard::on_file_written( $id, $path );

		$this->assertSame( array_diff_key( $copies, array( $key => 1 ) ), State::originals( $id ), 'Other files keep their originals.' );
		$this->assertContains( $key, array_column( $this->start( $id )['items'], 'fileKey' ) );
	}

	public function test_a_restored_file_rewritten_since_needs_review_even_without_an_optimization_record(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize_all( $id );
		OriginalStore::restore( $id, FileSet::with_backups( $id ) );
		$copies = State::originals( $id );
		$key    = (string) array_key_first( $copies );
		$path   = (string) FileSet::path_for( $key );

		$this->rewrite( $path );
		$this->assertTrue( FileSet::file( $id, $key )['changed'] );

		$this->assertArrayNotHasKey( $key, State::get( $id )['files'] );
		$this->assert_original_conflict( $id, $key );
	}

	/**
	 * Makes an attachment's sizes again, as Regenerate Thumbnails, Enable Media
	 * Replace, Phoenix and WP-CLI do.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $file File to make them from.
	 */
	private function regenerate( int $id, string $file ): void {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
		clearstatcache();
	}

	/**
	 * The file starts over from what is there now, in the job queued automatically.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $key  Rewritten file.
	 * @param string $sha1 Its new contents.
	 */
	private function assert_starts_over( int $id, string $key, string $sha1 ): void {
		$path = (string) FileSet::path_for( $key );
		$this->assertArrayNotHasKey( $key, State::originals( $id ) );
		$this->assertArrayNotHasKey( $key, State::get( $id )['files'] );
		$this->assertFileDoesNotExist( OriginalStore::path( $key ) );
		$job = JobRepository::active_job_for( $id );
		$this->assertNotNull( $job, 'Queued automatically.' );
		$this->assertSame( 'upload', $job['type'] );
		$items = array_column( JobRepository::items( $job['id'] ), null, 'file_key' );
		$this->assertSame( $sha1, $items[ $key ]['fingerprint'] );

		$this->assertSame( 'done', $this->submit( $items[ $key ]['id'] )['status'] );
		$this->assertSame( $sha1, State::originals( $id )[ $key ]['sha1'] );
		$this->assertSame( $sha1, sha1_file( OriginalStore::path( $key ) ), 'The new picture is the original now.' );
		$this->assertNotSame( $sha1, sha1_file( $path ) );
	}

	public function test_a_scaled_file_core_regenerates_starts_over(): void {
		add_filter( 'big_image_size_threshold', static fn(): int => 1000 );
		$id = $this->upload( 'photo.jpg' );
		$this->optimize_an_hour_ago( $id );
		$key  = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$path = (string) FileSet::path_for( $key );
		$this->assertStringContainsString( '-scaled.', $key );
		$written = sha1_file( $path );

		// Core writes -scaled before any size filter names the attachment.
		Settings::update(
			array(
				'automatic'      => true,
				'setup_complete' => true,
			)
		);
		$large = (string) FileSet::key_for( (string) wp_get_original_image_path( $id ) );
		$kept  = State::originals( $id )[ $large ];
		$this->regenerate( $id, (string) wp_get_original_image_path( $id ) );
		$new = (string) sha1_file( $path );
		$this->assertNotSame( $written, $new );
		$this->assertSame( $kept, State::originals( $id )[ $large ], 'Not rewritten: its original stays.' );
		$this->assertSame( $kept['sha1'], sha1_file( OriginalStore::path( $large ) ) );
		$this->assert_starts_over( $id, $key, $new );
	}

	/**
	 * @dataProvider data_restored_first
	 * @param bool $restored Whether its originals were put back before.
	 */
	public function test_an_image_replaced_under_the_same_name_starts_over( bool $restored ): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize_an_hour_ago( $id );
		if ( $restored ) {
			OriginalStore::restore( $id, FileSet::with_backups( $id ) );
		}
		Settings::update(
			array(
				'automatic'      => true,
				'setup_complete' => true,
			)
		);
		$path = (string) get_attached_file( $id );
		$this->rewrite( $path );
		$new = (string) sha1_file( $path );
		$this->regenerate( $id, $path );
		$this->assert_starts_over( $id, (string) FileSet::key_for( $path ), $new );
	}

	/**
	 * @return array<string, array{0: bool}>
	 */
	public function data_restored_first(): array {
		return array(
			'optimized' => array( false ),
			'restored'  => array( true ),
		);
	}

	public function test_a_rewritten_file_starts_over_without_automatic_optimization(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize_an_hour_ago( $id );
		$path = (string) get_attached_file( $id );
		$key  = (string) FileSet::key_for( $path );
		$this->rewrite( $path );
		$this->regenerate( $id, $path );

		$this->assertNull( JobRepository::active_job_for( $id ) );
		$this->assertArrayNotHasKey( $key, State::originals( $id ) );
		$this->assertContains( $key, array_column( $this->start( $id )['items'], 'fileKey' ) );
	}

	/**
	 * @dataProvider data_ages
	 * @param int $age Seconds from the live file's last write to the interrupted request's record.
	 */
	public function test_regenerating_after_an_interrupted_reoptimization_keeps_the_original( int $age ): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize_all( $id );
		$path = (string) get_attached_file( $id );
		$key  = (string) FileSet::key_for( $path );

		// The second request recorded its file and stopped before publishing it.
		$record = State::record_file( $id, $key, array( 'optimized_sha1' => sha1( 'unpublished' ) ) );
		$this->assertNotNull( $record );
		touch( $path, $record['optimized_at'] - $age );
		$this->regenerate( $id, $path );
		$this->assert_original_conflict( $id, $key );
	}

	/**
	 * @return array<string, array{0: int}>
	 */
	public function data_ages(): array {
		return array(
			'an hour earlier' => array( HOUR_IN_SECONDS ),
			'the same second' => array( 0 ),
		);
	}

	public function test_adding_missing_sizes_does_not_explain_a_changed_file(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize_all( $id );
		$path = (string) get_attached_file( $id );
		$this->rewrite( $path );
		require_once ABSPATH . 'wp-admin/includes/image.php';
		apply_filters( 'wp_generate_attachment_metadata', wp_get_attachment_metadata( $id ), $id, 'update' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, as wp_update_image_subsizes() applies it.
		$this->assert_original_conflict( $id, (string) FileSet::key_for( $path ) );
	}

	public function test_a_size_written_without_the_attachment_named_needs_review(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->optimize_all( $id );
		$file    = (string) get_attached_file( $id );
		$key     = (string) FileSet::key_for( dirname( $file ) . '/' . wp_get_attachment_metadata( $id )['sizes']['medium']['file'] );
		$path    = (string) FileSet::path_for( $key );
		$written = sha1_file( $path );

		// Simple Image Sizes: the size filter without the attachment, then core's resize under the same name.
		$size = array(
			'width'  => (int) get_option( 'medium_size_w' ),
			'height' => (int) get_option( 'medium_size_h' ),
			'crop'   => false,
		);
		apply_filters( 'intermediate_image_sizes_advanced', array( 'medium' => $size ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, applied as the plugin does.
		$this->assertIsArray( image_make_intermediate_size( $file, $size['width'], $size['height'], $size['crop'] ) );
		clearstatcache();
		$this->assertNotSame( $written, sha1_file( $path ) );
		$this->assertArrayHasKey( $key, State::originals( $id ), 'StaleGuard had no attachment to forget it for.' );
		$this->assertTrue( FileSet::file( $id, $key )['changed'] );

		$this->assert_original_conflict( $id, $key );
	}

	public function test_animated_upload_is_rejected(): void {
		$id   = $this->upload( 'gen/animated.webp' );
		$file = $this->first_file( $id );
		$item = array(
			'attachment_id' => $id,
			'file_key'      => $file['key'],
			'fingerprint'   => $file['fingerprint'],
		);
		$this->assertSame( 'animated', Replacer::accept( $item, $this->copy_of( $file['path'] ), JobService::worker_options() )['reason'] );
	}

	public function test_filter_can_veto_a_replacement(): void {
		add_filter( 'open_optimizer_should_replace', '__return_false' );
		$id   = $this->upload( 'photo.jpg' );
		$job  = $this->start( $id );
		$path = (string) FileSet::path_for( $job['items'][0]['fileKey'] );
		$sha1 = sha1_file( $path );

		$this->assertSame( 'vetoed', $this->submit( $job['items'][0]['id'] )['reason'] );
		$this->assertSame( $sha1, sha1_file( $path ) );
	}

	public function test_without_original_copies_a_file_is_optimized_once(): void {
		Settings::update( array( 'keep_originals' => false ) );
		$id  = $this->upload( 'photo.jpg' );
		$job = $this->start( $id );
		foreach ( $job['items'] as $item ) {
			$this->submit( $item['id'] );
		}

		$this->assertSame( array(), State::originals( $id ) );
		foreach ( FileSet::for_attachment( $id ) as $file ) {
			$this->assertSame( 'no-original', $file['reason'] );
		}
		$this->assertSame( 'open_optimizer_nothing_to_do', JobService::start( $id, $this->author )->get_error_code() );
	}

	public function test_worker_failure_is_retried_once(): void {
		$id     = $this->upload( 'photo.jpg' );
		$job    = $this->start( $id );
		$item   = $job['items'][0];
		$failed = array(
			'outcome' => 'failed',
			'reason'  => 'encode-failed',
		);

		$first = JobService::record( $this->leased( $item['id'] ), $failed, null );
		$this->assertSame( 'queued', $first['status'] );
		$this->assertSame( 1, JobRepository::item( $item['id'] )['attempts'] );

		$second = JobService::record( $this->leased( $item['id'] ), $failed, null );
		$this->assertSame( 'failed', $second['status'] );
		$this->assertSame( 'encode-failed', $second['reason'] );

		foreach ( array_slice( $job['items'], 1 ) as $other ) {
			JobService::record(
				$this->leased( $other['id'] ),
				array(
					'outcome' => 'skipped',
					'reason'  => 'not-smaller',
				),
				null
			);
		}
		$log = Logger::for_attachment( $id )[0];
		$this->assertSame( 'failed', $log['outcome'] );
		$this->assertSame( 'encode-failed', $log['reason'] );
	}

	public function test_report_fields_are_sanitized(): void {
		$id     = $this->upload( 'photo.jpg' );
		$job    = $this->start( $id );
		$result = JobService::record(
			$this->leased( $job['items'][0]['id'] ),
			array(
				'outcome'  => 'skipped',
				'reason'   => 'Not <b>Smaller</b>',
				'metadata' => array( 'kept' => array( '<i>exif</i>', array( 'nested' ) ) ),
				'bogus'    => 'dropped',
			),
			null
		);
		$this->assertSame( 'notbsmallerb', $result['reason'] );
		$this->assertSame( array( 'exif' ), $result['metadata']['kept'] );
		$this->assertArrayNotHasKey( 'bogus', $result );
	}

	public function test_a_job_is_finished_only_once(): void {
		$id   = $this->upload( 'photo.jpg' );
		$job  = $this->start( $id );
		$done = 0;
		add_action(
			'open_optimizer_job_completed',
			static function () use ( &$done ): void {
				++$done;
			}
		);
		foreach ( $job['items'] as $item ) {
			JobService::record(
				$this->leased( $item['id'] ),
				array(
					'outcome' => 'skipped',
					'reason'  => 'not-smaller',
				),
				null
			);
		}
		// A cancel that arrives after the last result changes nothing.
		JobService::cancel( $job['id'] );

		$this->assertSame( 'done', JobRepository::job( $job['id'] )['status'] );
		$this->assertSame( 1, $done );
		$this->assertCount( 1, Logger::for_attachment( $id ) );
		$this->assertFalse( JobRepository::finish_job( $job['id'], 'cancelled' ) );
	}

	/**
	 * Holds an attachment's lock from a second database connection, as
	 * another request would.
	 *
	 * @param int $id Attachment ID.
	 */
	private function hold_lock( int $id ): \wpdb {
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', Lock::name( $id ) ) ) );
		add_filter( 'open_optimizer_lock_timeout', '__return_zero' );
		return $other;
	}

	public function test_start_record_and_cancel_wait_for_the_attachment_lock(): void {
		$id   = $this->upload( 'photo.jpg' );
		$job  = $this->start( $id );
		$item = $this->leased( $job['items'][0]['id'] );

		$other = $this->hold_lock( $id );
		$this->assertSame( 'open_optimizer_locked', JobService::start( $id, $this->author )->get_error_code() );
		$this->assertSame( 'open_optimizer_locked', JobService::record( $item, array( 'outcome' => 'skipped' ), null )->get_error_code() );
		$this->assertSame( 'open_optimizer_locked', JobService::cancel( $job['id'] )->get_error_code() );
		$this->assertSame( 'running', JobRepository::job( $job['id'] )['status'], 'Claimed before the lock was taken.' );

		$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', Lock::name( $id ) ) );
		$other->close();
		$this->assertNull( JobService::cancel( $job['id'] ) );
		$this->assertSame( 'cancelled', JobRepository::job( $job['id'] )['status'] );
	}

	public function test_long_file_names_fit_in_a_job(): void {
		// Core stores the file's URL in a 255-character column, which caps the name.
		$tmp = get_temp_dir() . str_repeat( 'a', 185 ) . '.jpg';
		copy( dirname( __DIR__ ) . '/fixtures/photo.jpg', $tmp );
		$id = self::factory()->attachment->create_upload_object( $tmp );
		wp_delete_file( $tmp );
		$this->assertNotWPError( $id );

		$job  = $this->start( (int) $id );
		$keys = array_column( $job['items'], 'fileKey' );
		$this->assertGreaterThan( 191, max( array_map( 'strlen', $keys ) ) );
		foreach ( $job['items'] as $item ) {
			$this->assertSame( $item['fileKey'], JobRepository::item( $item['id'] )['file_key'] );
		}
	}

	public function test_a_job_whose_items_cannot_be_saved_is_removed(): void {
		global $wpdb;
		$id = $this->upload( 'photo.jpg' );
		// Break every item insert after the first.
		$count  = 0;
		$filter = static function ( string $query ) use ( &$count ): string {
			if ( false !== strpos( $query, 'opimop_job_items' ) && 0 === strpos( $query, 'INSERT' ) && ++$count > 1 ) {
				return 'INSERT INTO nowhere_at_all VALUES (1)';
			}
			return $query;
		};
		add_filter( 'query', $filter );
		$suppress = $wpdb->suppress_errors( true );
		$result   = JobService::start( $id, $this->author );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $filter );

		$this->assertSame( 'open_optimizer_db_error', $result->get_error_code() );
		$this->assertFalse( JobRepository::has_active_jobs() );
		$this->assertNull( JobRepository::active_job_for( $id ) );
		$table = JobRepository::table( 'opimop_job_items' );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 'No items left behind.' ); // phpcs:ignore WordPress.DB -- Test assertion on a plugin table.
	}

	public function test_a_result_after_cancel_changes_nothing(): void {
		$id   = $this->upload( 'photo.jpg' );
		$job  = $this->start( $id );
		$item = $this->leased( $job['items'][0]['id'] );
		$path = (string) FileSet::path_for( $item['file_key'] );
		$sha1 = sha1_file( $path );
		$this->assertNull( JobService::authorize( $item, $item['lease_token'] ) );

		// The cancel lands after authorization, before the result is recorded.
		JobService::cancel( $job['id'] );
		$result = JobService::record( $item, array( 'outcome' => 'optimized' ), $this->optimized_copy( $path ) );

		$this->assertSame( 'open_optimizer_not_active', $result->get_error_code() );
		$this->assertSame( $sha1, sha1_file( $path ) );
		$this->assertSame( 'cancelled', JobRepository::item( $item['id'] )['status'] );
		$this->assertCount( 1, Logger::for_attachment( $id ) );
	}

	public function test_missing_files_are_not_retried(): void {
		$id     = $this->upload( 'photo.jpg' );
		$job    = $this->start( $id );
		$result = JobService::record(
			$this->leased( $job['items'][0]['id'] ),
			array(
				'outcome' => 'failed',
				'reason'  => 'missing',
			),
			null
		);
		$this->assertSame( 'failed', $result['status'] );
		$this->assertSame( 1, JobRepository::item( $job['items'][0]['id'] )['attempts'] );
	}

	public function test_job_payload_tells_the_browser_the_upload_limit(): void {
		$job = $this->start( $this->upload( 'photo.jpg' ) );
		$this->assertSame( wp_max_upload_size(), $job['maxUploadBytes'] );
	}

	public function test_start_is_blocked_while_restore_is_running(): void {
		$id = $this->upload( 'photo.jpg' );

		RestoreAll::hold();
		try {
			$refused = JobService::start( $id, $this->author );
			$this->assertWPError( $refused );
			$this->assertSame( 'open_optimizer_restoring', $refused->get_error_code() );
			$this->assertSame( 409, $refused->get_error_data()['status'] );
			$this->assertNull( JobRepository::active_job_for( $id ) );
		} finally {
			RestoreAll::release();
		}

		// Also caught inside the attachment lock if a restore starts while start() waits for the lock.
		$once        = false;
		$set_on_lock = static function ( string $query ) use ( &$once ): string {
			if ( ! $once && false !== strpos( $query, 'GET_LOCK' ) ) {
				$once = true;
				RestoreAll::hold();
			}
			return $query;
		};
		add_filter( 'query', $set_on_lock );
		try {
			$raced = JobService::start( $id, $this->author );
		} finally {
			remove_filter( 'query', $set_on_lock );
			RestoreAll::release();
		}
		$this->assertWPError( $raced );
		$this->assertSame( 'open_optimizer_restoring', $raced->get_error_code() );
		$this->assertSame( 409, $raced->get_error_data()['status'] );
		$this->assertNull( JobRepository::active_job_for( $id ) );

		// Also caught under the restore gate if a restore activates during reconciliation/hashing.
		$gate_once   = false;
		$set_on_gate = static function ( string $query ) use ( &$gate_once ): string {
			if ( ! $gate_once && false !== strpos( $query, 'GET_LOCK' ) && false !== strpos( $query, 'restore-gate' ) ) {
				$gate_once = true;
				RestoreAll::hold();
			}
			return $query;
		};
		add_filter( 'query', $set_on_gate );
		try {
			$gate_raced = JobService::start( $id, $this->author );
		} finally {
			remove_filter( 'query', $set_on_gate );
			RestoreAll::release();
		}
		$this->assertWPError( $gate_raced );
		$this->assertSame( 'open_optimizer_restoring', $gate_raced->get_error_code() );
		$this->assertSame( 409, $gate_raced->get_error_data()['status'] );
		$this->assertNull( JobRepository::active_job_for( $id ) );

		$this->assertIsArray( JobService::start( $id, $this->author ), 'Starting works again once the restore ends.' );
	}

	public function test_start_sees_a_restore_another_request_began_meanwhile(): void {
		global $wpdb;
		$id     = $this->upload( 'photo.jpg' );
		$once   = false;
		$insert = static function ( string $query ) use ( &$once, $wpdb ): string {
			if ( ! $once && false !== strpos( $query, 'GET_LOCK' ) && false !== strpos( $query, 'restore-gate' ) ) {
				$once = true;
				// Past this request's option cache, as another request writes it.
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'off')", RestoreAll::RUNNING, time() + RestoreAll::HOLD ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
			}
			return $query;
		};
		add_filter( 'query', $insert );
		try {
			$refused = JobService::start( $id, $this->author );
		} finally {
			remove_filter( 'query', $insert );
		}
		$this->assertTrue( $once );
		$this->assertWPError( $refused );
		$this->assertSame( 'open_optimizer_restoring', $refused->get_error_code() );
		$this->assertNull( JobRepository::active_job_for( $id ) );
	}

	public function test_default_settings_hash_matches_the_expected_shape(): void {
		$embedded = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/default-embedded.json' ), true );
		$expected = md5(
			(string) wp_json_encode(
				array(
					'quality'  => 82,
					'metadata' => array(
						'mode'     => 'keep-list',
						'keepIcc'  => true,
						'embedded' => $embedded,
					),
				)
			)
		);

		$this->assertSame( $expected, JobService::settings_hash( JobService::worker_options(), 'image/jpeg' ) );
	}

	public function test_deleting_a_site_stops_its_jobs_before_its_originals_go(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		$root = $this->temp_path( 'originals' );
		add_filter( 'open_optimizer_originals_dir', static fn(): string => $root . '/' . OriginalStore::site_subfolder() );
		$site = self::factory()->blog->create();
		add_user_to_blog( $site, $this->author, 'administrator' );
		switch_to_blog( $site );
		Installer::install();
		// Being optimized, with no original yet. Its ID is lower than the next
		// one's, so deleting the originals has passed it when its result comes.
		$busy = $this->upload( 'photo.jpg' );
		$next = $this->upload( 'photo.jpg' );
		$late = $this->upload( 'photo.jpg' );
		foreach ( FileSet::for_attachment( $next ) as $file ) {
			$this->assertTrue( OriginalStore::keep( $next, $file ) );
		}
		$item   = $this->leased( $this->start( $busy )['items'][0]['id'] );
		$upload = $this->optimized_copy( (string) FileSet::path_for( $item['file_key'] ) );
		$lock   = Lock::name( $busy );
		restore_current_blog();

		$locks   = array();
		$answers = array();
		add_filter(
			'query',
			static function ( string $query ) use ( &$locks ): string {
				if ( preg_match( "/GET_LOCK\('([^']+)'/", $query, $match ) ) {
					$locks[] = $match[1];
				}
				return $query;
			}
		);
		add_action(
			'deleted_post_meta',
			function ( $ids, $post, $key ) use ( $next, $late, $item, $upload, $lock, &$locks, &$answers ): void {
				if ( State::ORIGINALS_META === $key && $next === (int) $post && ! $answers ) {
					$this->assertContains( $lock, $locks, 'A result being saved is waited for.' );
					$answers = array(
						JobService::record( $item, array( 'outcome' => 'optimized' ), $upload ),
						JobService::start( $late, $this->author ),
					);
				}
			},
			10,
			3
		);
		wp_delete_site( $site );

		$this->assertCount( 2, $answers );
		$this->assertWPError( $answers[0] );
		$this->assertSame( 'open_optimizer_not_active', $answers[0]->get_error_code() );
		$this->assertWPError( $answers[1] );
		$this->assertSame( 'open_optimizer_restoring', $answers[1]->get_error_code() );
		$this->assertSame( '', $wpdb->last_error );
		// A folder set by a filter stays, empty.
		$this->assertSame( array( '.', '..' ), scandir( "$root/site-$site" ) );
		rmdir( "$root/site-$site" );
		rmdir( $root );
	}
}
