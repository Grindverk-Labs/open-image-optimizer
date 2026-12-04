<?php
/**
 * Attachments that share their files.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\SharedFiles;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Queue\JobService;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Media\SharedFiles
 * @covers \OpenOptimizer\Originals\OriginalStore
 * @covers \OpenOptimizer\Queue\JobService
 * @covers \OpenOptimizer\Bulk\BulkService
 */
class SharedFilesTest extends WP_UnitTestCase {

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
	 * Uploads an image and gives it a second attachment with the same files,
	 * as Polylang's media translation does.
	 *
	 * @return int[] Original and copy.
	 */
	private function shared_pair(): array {
		$original = $this->upload( 'photo.jpg' );
		$copy     = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Translation',
				'post_status'    => 'inherit',
			),
			(string) get_attached_file( $original )
		);
		wp_update_attachment_metadata( $copy, wp_get_attachment_metadata( $original ) );
		return array( $original, $copy );
	}

	/**
	 * Records every file of an attachment as optimized, with its copy kept.
	 *
	 * @param int $id Attachment ID.
	 */
	private function optimize( int $id ): void {
		foreach ( FileSet::for_attachment( $id ) as $file ) {
			$this->assertTrue( OriginalStore::keep( $id, $file ) );
			State::record_file( $id, $file['key'], array( 'optimized_sha1' => $file['fingerprint'] ) );
		}
	}

	/**
	 * Deletes an attachment, keeping files another attachment still uses (as
	 * Polylang does) but not original copies.
	 *
	 * @param int $id Attachment ID.
	 */
	private function delete_keeping_shared_files( int $id ): void {
		$keep = static fn( $file ) => false === strpos( (string) $file, '/' . OriginalStore::FOLDER ) ? '' : $file;
		add_filter( 'wp_delete_file', $keep );
		wp_delete_attachment( $id, true );
		remove_filter( 'wp_delete_file', $keep );
	}

	/**
	 * An attachment's stored `_wp_attached_file`, bypassing filters.
	 *
	 * @param int $id Attachment ID.
	 */
	private function raw_file( int $id ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_attached_file'", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The raw row is what is under test.
	}

	public function test_the_oldest_attachment_owns_shared_files(): void {
		list( $original, $copy ) = $this->shared_pair();
		$alone                   = $this->upload( 'photo.jpg' );

		$this->assertSame( $original, SharedFiles::owner( $original ) );
		$this->assertSame( $original, SharedFiles::owner( $copy ) );
		$this->assertSame( $alone, SharedFiles::owner( $alone ) );
	}

	public function test_a_batch_finds_the_same_owners_with_one_scan(): void {
		list( $original, $copy ) = $this->shared_pair();
		$alone                   = $this->upload( 'photo.jpg' );
		$cased                   = array();
		foreach ( array( '2026/11/oo-batch-Photo.jpg', '2026/11/oo-batch-photo.jpg' ) as $file ) {
			$cased[] = wp_insert_attachment(
				array(
					'post_mime_type' => 'image/jpeg',
					'post_status'    => 'inherit',
				),
				$file
			);
		}
		$shortcut = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			)
		);
		$alias    = static function ( $check, $object_id, $meta_key, $single ) use ( $shortcut, $alone ) {
			if ( $shortcut === $object_id && '_wp_attached_file' === $meta_key ) {
				$meta = get_post_meta( $alone, $meta_key, $single );
				return $single ? array( $meta ) : $meta;
			}
			return $check;
		};
		add_filter( 'get_post_metadata', $alias, 10, 4 );
		$lookups = 0;
		$count   = static function ( string $query ) use ( &$lookups ): string {
			$lookups += false !== strpos( $query, 'meta_value = BINARY' ) ? 1 : 0;
			return $query;
		};
		add_filter( 'query', $count );

		$owners = SharedFiles::batch(
			static fn(): array => array_map( array( SharedFiles::class, 'owner' ), array( $original, $copy, $alone, $cased[0], $cased[1], $shortcut ) )
		);
		remove_filter( 'query', $count );
		remove_filter( 'get_post_metadata', $alias, 10 );

		$this->assertSame( array( $original, $original, $alone, $cased[0], $cased[1], $alone ), $owners );
		$this->assertSame( 3, $lookups, 'Only the shared pair and the shortcut are looked up.' );
	}

	public function test_paths_that_differ_only_in_case_are_different_files(): void {
		$ids = array();
		foreach ( array( '2026/11/oo-case-Photo.jpg', '2026/11/oo-case-photo.jpg' ) as $file ) {
			$ids[] = wp_insert_attachment(
				array(
					'post_mime_type' => 'image/jpeg',
					'post_status'    => 'inherit',
				),
				$file
			);
		}

		$this->assertSame( $ids[0], SharedFiles::owner( $ids[0] ) );
		$this->assertSame( $ids[1], SharedFiles::owner( $ids[1] ) );
		$this->assertSame( 0, SharedFiles::heir( $ids[0] ) );
	}

	public function test_only_the_owner_starts_jobs(): void {
		list( $original, $copy ) = $this->shared_pair();

		$error = JobService::start( $copy, $this->admin );
		$this->assertWPError( $error );
		$this->assertSame( 'open_optimizer_shared', $error->get_error_code() );
		$this->assertSame( $original, $error->get_error_data()['owner'] );
		$this->assertIsArray( JobService::start( $original, $this->admin ) );
	}

	public function test_bulk_skips_the_copy_before_making_sizes(): void {
		list( $original, $copy ) = $this->shared_pair();
		$meta                    = wp_get_attachment_metadata( $copy );
		$meta['sizes']           = array();
		wp_update_attachment_metadata( $copy, $meta );

		$run = BulkService::start( $this->admin, 'selected', array( $copy ), array( 'regenerate' => true ) );
		$this->assertIsArray( $run );
		BulkService::advance( $this->admin );

		$this->assertSame( 1, BulkRepository::counts( $run['id'] )['skipped'] );
		$this->assertSame( array(), wp_get_attachment_metadata( $copy )['sizes'], 'No sizes were made for it.' );
	}

	public function test_deleting_the_owner_hands_its_copies_to_the_other(): void {
		list( $original, $copy ) = $this->shared_pair();
		$this->optimize( $original );
		$records  = State::get( $original )['files'];
		$manifest = State::originals( $original );
		$usage    = OriginalStore::usage();

		$this->delete_keeping_shared_files( $original );

		$this->assertSame( $copy, SharedFiles::owner( $copy ) );
		$this->assertSame( $records, State::get( $copy )['files'] );
		$this->assertSame( $manifest, State::originals( $copy ) );
		foreach ( array_keys( $manifest ) as $key ) {
			$this->assertFileExists( OriginalStore::path( (string) $key ) );
		}
		$this->assertSame( $usage, OriginalStore::usage() );
	}

	public function test_deleting_the_owner_hands_over_its_last_job(): void {
		list( $original, $copy ) = $this->shared_pair();
		State::set_last_job( $original, 42 );

		$this->delete_keeping_shared_files( $original );

		$this->assertSame( 42, State::get( $copy )['last_job_id'], 'Its per-file outcomes describe the same files.' );
		$this->assertSame( array(), State::get( $copy )['files'] );
	}

	public function test_a_shortcut_that_only_reports_its_sources_file_is_deleted_with_it(): void {
		$source   = $this->upload( 'photo.jpg' );
		$shortcut = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Shortcut',
				'post_status'    => 'inherit',
			)
		);
		// Real Media Library: a shortcut has no file meta of its own and reads its source's.
		$alias = static function ( $check, $object_id, $meta_key, $single ) use ( $shortcut, $source ) {
			if ( $shortcut === $object_id && in_array( $meta_key, array( '_wp_attached_file', '_wp_attachment_metadata' ), true ) ) {
				$meta = get_post_meta( $source, $meta_key, $single );
				return $single ? array( $meta ) : $meta;
			}
			return $check;
		};
		add_filter( 'get_post_metadata', $alias, 10, 4 );
		$this->optimize( $source );
		$keys = array_keys( State::originals( $source ) );

		$this->assertNull( $this->raw_file( $shortcut ), 'No row of its own.' );
		$this->assertSame( $source, SharedFiles::owner( $shortcut ) );
		$this->assertSame( 0, SharedFiles::heir( $source ), 'Not found from the source: safe, because the shortcut goes with it.' );

		// RML deletes the shortcuts with their source, hiding the source's files meanwhile.
		$cascade = static function ( $id ) use ( $source, $shortcut, $alias ): void {
			if ( $source === $id ) {
				remove_filter( 'get_post_metadata', $alias, 10 );
				wp_delete_attachment( $shortcut, true );
			}
		};
		add_action( 'delete_attachment', $cascade, 5 );
		wp_delete_attachment( $source, true );
		remove_action( 'delete_attachment', $cascade, 5 );

		foreach ( $keys as $key ) {
			$this->assertFileDoesNotExist( OriginalStore::path( (string) $key ) );
		}
	}

	public function test_deleting_the_other_keeps_the_owners_copies(): void {
		list( $original, $copy ) = $this->shared_pair();
		$this->optimize( $original );
		$manifest = State::originals( $original );

		$this->delete_keeping_shared_files( $copy );

		$this->assertSame( $manifest, State::originals( $original ) );
		foreach ( array_keys( $manifest ) as $key ) {
			$this->assertFileExists( OriginalStore::path( (string) $key ) );
		}
	}

	/**
	 * Priorities for deleting the copy, before and after our handler.
	 *
	 * @return array<string, int[]>
	 */
	public function cascade_priorities(): array {
		return array(
			'after'  => array( 20 ),
			'before' => array( 5 ),
		);
	}

	/**
	 * @dataProvider cascade_priorities
	 *
	 * @param int $priority When the copy is deleted.
	 */
	public function test_deleting_both_at_once_removes_the_copies( int $priority ): void {
		list( $original, $copy ) = $this->shared_pair();
		$this->optimize( $original );
		$keys = array_keys( State::originals( $original ) );

		// A plugin that deletes the copy while the owner is being deleted (Real Media Library's shortcuts).
		$cascade = static function ( $id ) use ( $original, $copy ): void {
			if ( $original === $id ) {
				wp_delete_attachment( $copy, true );
			}
		};
		add_action( 'delete_attachment', $cascade, $priority );
		wp_delete_attachment( $original, true );
		remove_action( 'delete_attachment', $cascade, $priority );

		foreach ( $keys as $key ) {
			$this->assertFileDoesNotExist( OriginalStore::path( (string) $key ) );
		}
	}
}
