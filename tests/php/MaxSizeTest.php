<?php
/**
 * The largest size WordPress keeps as an upload's main image.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\FullSize;
use OpenOptimizer\Media\MaxSize;
use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Media\MaxSize
 * @covers \OpenOptimizer\Media\FullSize
 */
class MaxSizeTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
	}

	/**
	 * The threshold as WordPress asks for it: for an upload, or with
	 * placeholders for the REST index (client-side media processing).
	 *
	 * @param bool $placeholders Ask without an image.
	 * @return int|false
	 */
	private function threshold( bool $placeholders = false ) {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, applied as core does.
		return $placeholders
			? apply_filters( 'big_image_size_threshold', 2560, array( 0, 0 ), '', 0 )
			: apply_filters( 'big_image_size_threshold', 2560, array( 3000, 2000 ), '/tmp/photo.jpg', 7 );
		// phpcs:enable
	}

	/**
	 * Uploads a generated JPEG.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 * @param int $id     Set to the attachment ID.
	 * @return array<string, mixed> Its metadata.
	 */
	private function upload_jpeg( int $width, int $height, int &$id = 0 ): array {
		$image = imagecreatetruecolor( $width, $height );
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 40, 120, 200 ) );
		$tmp = $this->temp_path( 'big.jpg' );
		imagejpeg( $image, $tmp, 90 );
		imagedestroy( $image );
		$id = self::factory()->attachment->create_upload_object( $tmp );
		$this->assertIsInt( $id );
		return (array) wp_get_attachment_metadata( $id );
	}

	public function test_by_default_wordpress_and_other_plugins_decide(): void {
		$this->assertSame( 2560, $this->threshold() );
		$this->assertSame( 2560, $this->threshold( true ) );
		$other = static fn() => 4000;
		add_filter( 'big_image_size_threshold', $other, 5 );
		$this->assertSame( 4000, $this->threshold() );
		remove_filter( 'big_image_size_threshold', $other, 5 );
	}

	public function test_another_size_scales_uploads_to_it(): void {
		Settings::update(
			array(
				'max_size' => array(
					'mode' => 'custom',
					'px'   => 1200,
				),
			)
		);
		$this->assertSame( 1200, $this->threshold() );
		$this->assertSame( 1200, $this->threshold( true ), 'Also for the browser (REST index).' );

		$meta = $this->upload_jpeg( 1800, 1200 );
		$this->assertSame( array( 1200, 800 ), array( $meta['width'], $meta['height'] ) );
		$this->assertStringEndsWith( '-scaled.jpg', $meta['file'] );
		$this->assertArrayHasKey( 'original_image', $meta );
	}

	public function test_off_keeps_large_uploads_as_they_are(): void {
		Settings::update( array( 'max_size' => array( 'mode' => 'off' ) ) );
		$this->assertFalse( $this->threshold() );
		$meta = $this->upload_jpeg( 2700, 1800 );
		$this->assertSame( 2700, $meta['width'] );
		$this->assertArrayNotHasKey( 'original_image', $meta );
	}

	/**
	 * Settings scaling uploads to 1,200 pixels, keeping the full-size upload
	 * or not.
	 *
	 * @param bool $keep Keep the full-size upload.
	 */
	private function scale_to_1200( bool $keep ): void {
		Settings::update(
			array(
				'setup_complete' => true,
				'max_size'       => array(
					'mode'           => 'custom',
					'px'             => 1200,
					'keep_full_size' => $keep,
				),
			)
		);
	}

	public function test_the_full_size_upload_can_be_deleted(): void {
		$this->scale_to_1200( false );
		$id   = 0;
		$meta = $this->upload_jpeg( 1800, 1200, $id );
		$this->assertArrayNotHasKey( 'original_image', $meta );
		$scaled = (string) get_attached_file( $id );
		$this->assertStringEndsWith( '-scaled.jpg', $scaled );
		$this->assertFileExists( $scaled );
		$this->assertFileDoesNotExist( str_replace( '-scaled.jpg', '.jpg', $scaled ) );
		// WordPress falls back to the scaled image.
		$this->assertSame( $scaled, wp_get_original_image_path( $id ) );
		// The image's job (queued after) has no item for it.
		$keys = array_column( JobRepository::items( (int) JobRepository::active_job_for( $id )['id'] ), 'file_key' );
		$this->assertNotEmpty( $keys );
		$this->assertNotContains( _wp_relative_upload_path( str_replace( '-scaled.jpg', '.jpg', $scaled ) ), $keys );
	}

	public function test_the_full_size_upload_is_kept_by_default_by_filter_and_outside_uploads(): void {
		$this->scale_to_1200( true );
		$this->assertArrayHasKey( 'original_image', $this->upload_jpeg( 1800, 1200 ) );

		$this->scale_to_1200( false );
		add_filter( 'open_optimizer_keep_full_size', '__return_true' );
		$this->assertArrayHasKey( 'original_image', $this->upload_jpeg( 1800, 1200 ) );
		remove_filter( 'open_optimizer_keep_full_size', '__return_true' );

		// A later metadata pass that isn't an upload's end leaves it alone.
		$this->scale_to_1200( true );
		$id   = 0;
		$meta = $this->upload_jpeg( 1800, 1200, $id );
		$this->scale_to_1200( false );
		$this->assertSame( $meta, apply_filters( 'wp_generate_attachment_metadata', $meta, $id, 'update' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		$this->assertFileExists( wp_get_original_image_path( $id ) );
	}

	public function test_the_library_action_deletes_full_size_uploads(): void {
		$this->scale_to_1200( true );
		$ids = array( 0, 0, 0 );
		$this->upload_jpeg( 1800, 1200, $ids[0] );
		$this->upload_jpeg( 1600, 1200, $ids[1] );
		$this->upload_jpeg( 800, 600, $ids[2] );
		foreach ( $ids as $id ) {
			JobService::cancel( (int) ( JobRepository::active_job_for( $id )['id'] ?? 0 ) );
		}
		$full = array_map( 'wp_get_original_image_path', array_slice( $ids, 0, 2 ) );
		$key  = (string) FileSet::key_for( (string) $full[0] );
		// A record the plugin kept of that file goes with it.
		State::record_file( $ids[0], $key, array( 'settings_hash' => 'h' ) );
		// Another attachment naming the second image's files keeps them.
		$twin = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			),
			(string) get_post_meta( $ids[1], '_wp_attached_file', true )
		);
		$this->assertIsInt( $twin );
		wp_update_attachment_metadata( $twin, (array) wp_get_attachment_metadata( $ids[1] ) );

		// The shared file counts once in the space, though both images have it.
		$usage = FullSize::usage();
		$this->assertSame( 3, $usage['count'] );
		$this->assertSame( filesize( (string) $full[0] ) + filesize( (string) $full[1] ), $usage['bytes'] );

		$bytes   = (int) filesize( (string) $full[0] );
		$lookups = 0;
		$count   = static function ( string $query ) use ( &$lookups ): string {
			$lookups += false !== strpos( $query, 'meta_value = BINARY' ) ? 1 : 0;
			return $query;
		};
		add_filter( 'query', $count );
		$done = FullSize::batch( 0, 100 );
		remove_filter( 'query', $count );
		$this->assertTrue( $done['done'] );
		$this->assertSame( array( 1, 2, 0, $bytes ), array( $done['deleted'], $done['kept'], $done['failed'], $done['bytes'] ) );
		$this->assertSame( 2, $lookups, 'Only the shared pair is looked up.' );
		$this->assertFileDoesNotExist( (string) $full[0] );
		$this->assertArrayNotHasKey( 'original_image', (array) wp_get_attachment_metadata( $ids[0] ) );
		$this->assertArrayNotHasKey( $key, State::get( $ids[0] )['files'] );
		$this->assertFileExists( (string) $full[1], 'Shared: kept.' );
		$this->assertSame( 2, FullSize::usage()['count'] );

		// After a full last batch, the request for the next one finds nothing and scans nothing.
		$scans = 0;
		$scan  = static function ( string $query ) use ( &$scans ): string {
			$scans += false !== strpos( $query, 'HAVING COUNT(*) > 1' ) ? 1 : 0;
			return $query;
		};
		add_filter( 'query', $scan );
		$empty = FullSize::batch( max( $ids[2], (int) $twin ) );
		remove_filter( 'query', $scan );
		$this->assertTrue( $empty['done'] );
		$this->assertSame( array( 0, 0, 0, 0 ), array( $empty['deleted'], $empty['kept'], $empty['failed'], $empty['bytes'] ) );
		$this->assertSame( 0, $scans, 'No shared-file scan for an empty batch.' );
	}

	/**
	 * A scaled upload whose full-size file is kept, with the plugin's record
	 * of that file, and no job.
	 *
	 * @return array{0: int, 1: string, 2: string} Attachment ID, full-size path, its key.
	 */
	private function scaled_with_record(): array {
		$this->scale_to_1200( true );
		$id = 0;
		$this->upload_jpeg( 1800, 1200, $id );
		JobService::cancel( (int) ( JobRepository::active_job_for( $id )['id'] ?? 0 ) );
		$full = (string) wp_get_original_image_path( $id );
		$key  = (string) FileSet::key_for( $full );
		State::record_file( $id, $key, array( 'settings_hash' => 'h' ) );
		return array( $id, $full, $key );
	}

	public function test_the_library_action_keeps_everything_when_the_metadata_cant_be_saved(): void {
		list( $id, $full, $key ) = $this->scaled_with_record();
		$meta                    = (array) wp_get_attachment_metadata( $id );

		// The same value again: update_post_meta() saves nothing and returns false, as on a failed write.
		$unchanged = static fn( $data, $attachment_id ) => $attachment_id === $id ? $meta : $data;
		add_filter( 'wp_update_attachment_metadata', $unchanged, 10, 2 );
		$done      = FullSize::batch( 0, 100 );
		remove_filter( 'wp_update_attachment_metadata', $unchanged, 10 );

		$this->assertSame( array( 0, 1 ), array( $done['deleted'], $done['failed'] ) );
		$this->assertFileExists( $full );
		$this->assertArrayHasKey( 'original_image', (array) wp_get_attachment_metadata( $id ) );
		$this->assertArrayHasKey( $key, State::get( $id )['files'], 'The record stays.' );
	}

	public function test_the_library_action_puts_the_metadata_back_when_the_file_cant_be_deleted(): void {
		list( $id, $full, $key ) = $this->scaled_with_record();

		$refuse = static fn( $path ) => $path === $full ? '' : $path;
		add_filter( 'wp_delete_file', $refuse );
		$done   = FullSize::batch( 0, 100 );
		remove_filter( 'wp_delete_file', $refuse );

		$this->assertSame( array( 0, 1 ), array( $done['deleted'], $done['failed'] ) );
		$this->assertFileExists( $full );
		$this->assertArrayHasKey( 'original_image', (array) wp_get_attachment_metadata( $id ) );
		$this->assertArrayHasKey( $key, State::get( $id )['files'] );
	}

	public function test_a_new_upload_sharing_its_file_keeps_the_full_size(): void {
		$this->scale_to_1200( true );
		$id   = 0;
		$meta = $this->upload_jpeg( 1800, 1200, $id );
		// A duplicator's attachment naming the same file, given its metadata at the end of its "upload".
		$twin = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			),
			(string) get_post_meta( $id, '_wp_attached_file', true )
		);
		$this->assertIsInt( $twin );
		$this->scale_to_1200( false );

		$this->assertSame( $meta, apply_filters( 'wp_generate_attachment_metadata', $meta, $twin, 'create' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		$this->assertFileExists( wp_get_original_image_path( $id ) );
	}

	public function test_files_outside_the_uploads_folder_are_never_deleted(): void {
		list( $id, $full ) = $this->scaled_with_record();
		$meta              = (array) wp_get_attachment_metadata( $id );
		// Another storage plugin's filter pointing the attached file outside uploads, with both files there.
		$dir = $this->temp_path( 'outside' );
		wp_mkdir_p( $dir );
		$outside = array(
			'scaled' => $dir . '/' . wp_basename( (string) get_attached_file( $id ) ),
			'full'   => $dir . '/' . wp_basename( $full ),
		);
		copy( (string) get_attached_file( $id ), $outside['scaled'] );
		copy( $full, $outside['full'] );
		$elsewhere = static fn( $file, $attachment_id ) => $attachment_id === $id ? $outside['scaled'] : $file;
		add_filter( 'get_attached_file', $elsewhere, 10, 2 );
		$this->scale_to_1200( false );

		$this->assertSame( array( $meta, 'kept' ), MaxSize::drop_full_size( $id, $meta ) );
		$this->assertSame( 0, FullSize::usage()['count'] );
		$this->assertSame( 0, FullSize::batch( 0, 100 )['deleted'] );
		remove_filter( 'get_attached_file', $elsewhere, 10 );

		$this->assertFileExists( $outside['full'] );
		$this->assertFileExists( $full );
		wp_delete_file( $outside['scaled'] );
		wp_delete_file( $outside['full'] );
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- The test's own temporary folder.
	}

	public function test_the_library_action_is_for_managers_and_waits_for_jobs(): void {
		$this->scale_to_1200( true );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id     = 0;
		$this->upload_jpeg( 1800, 1200, $id );
		$call = static function ( int $user, string $method, string $route ) {
			wp_set_current_user( $user );
			return rest_get_server()->dispatch( new \WP_REST_Request( $method, '/open-optimizer/v1' . $route ) );
		};

		$this->assertSame( 403, $call( $author, 'GET', '/full-size' )->get_status() );
		$this->assertSame( 403, $call( $author, 'POST', '/full-size/delete' )->get_status() );
		$this->assertSame( 1, $call( $admin, 'GET', '/full-size' )->get_data()['count'] );
		// The upload's job is still queued.
		$this->assertSame( 409, $call( $admin, 'POST', '/full-size/delete' )->get_status() );
		JobService::cancel( (int) JobRepository::active_job_for( $id )['id'] );
		$this->assertSame( 1, $call( $admin, 'POST', '/full-size/delete' )->get_data()['deleted'] );
	}

	public function test_the_setting_is_sanitized(): void {
		Settings::update(
			array(
				'max_size' => array(
					'mode'           => 'huge',
					'px'             => 50,
					'keep_full_size' => 0,
				),
			)
		);
		$this->assertSame(
			array(
				'mode'           => 'default',
				'px'             => 1000,
				'keep_full_size' => false,
			),
			Settings::get()['max_size']
		);
		Settings::update( array( 'max_size' => array( 'px' => 99999 ) ) );
		$this->assertSame( 10000, Settings::get()['max_size']['px'] );
	}
}
