<?php
/**
 * Copies in other formats go when their file changes or goes.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Install\Uninstaller;
use OpenOptimizer\Media\Copies;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\SharedFiles;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\Reconciler;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Media\Copies
 * @covers \OpenOptimizer\Originals\OriginalStore
 * @covers \OpenOptimizer\Install\Uninstaller
 */
class CopyLifecycleTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * URLs passed to the purge hook.
	 *
	 * @var string[]
	 */
	private array $purged = array();

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->purged = array();
		add_action(
			'open_optimizer_purge_cache',
			function ( $attachment_id, $urls ): void {
				$this->purged = array_merge( $this->purged, $urls );
			},
			10,
			2
		);
	}

	/**
	 * Gives files a WebP copy on disk and its record.
	 *
	 * @param int           $id   Attachment ID.
	 * @param string[]|null $keys File keys, or null for every file.
	 * @return array<string, string> File key => copy path.
	 */
	private function with_copies( int $id, ?array $keys = null ): array {
		$paths = array();
		foreach ( FileSet::for_attachment( $id, false ) as $key => $file ) {
			if ( null !== $keys && ! in_array( $key, $keys, true ) ) {
				continue;
			}
			$path = Copies::path( $file['path'], 'webp' );
			file_put_contents( $path, 'webp copy of ' . $key );
			State::record_copy(
				$id,
				(string) $key,
				'webp',
				array(
					'bytes'       => (int) filesize( $path ),
					'sha1'        => sha1_file( $path ),
					'source_sha1' => sha1_file( $file['path'] ),
				)
			);
			$paths[ (string) $key ] = $path;
		}
		return $paths;
	}

	/**
	 * Uploads an image whose files the plugin replaced, each with its
	 * original kept, its record, and a WebP copy.
	 *
	 * @return array{0: int, 1: array<string, string>} Attachment ID, copy paths by file key.
	 */
	private function optimized_image(): array {
		$id = $this->upload( 'photo.jpg' );
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$this->assertTrue( OriginalStore::keep( $id, $file ) );
			file_put_contents( $file['path'], 'optimized ' . $key );
			State::record_file( $id, (string) $key, array( 'optimized_sha1' => sha1_file( $file['path'] ) ) );
		}
		return array( $id, $this->with_copies( $id ) );
	}

	/**
	 * The public URL of a copy.
	 *
	 * @param string $path Copy path.
	 */
	private function url( string $path ): string {
		return wp_get_upload_dir()['baseurl'] . '/' . FileSet::key_for( $path );
	}

	public function test_restore_deletes_the_copies_except_of_a_file_it_could_not_put_back(): void {
		list( $id, $copies ) = $this->optimized_image();
		$stuck               = (string) array_key_last( $copies );
		// Its original copy is gone, so it stays optimized.
		wp_delete_file( OriginalStore::path( $stuck ) );

		$result = OriginalStore::restore( $id );

		$this->assertSame( array( $stuck ), $result['failed'] );
		foreach ( $copies as $key => $path ) {
			if ( $stuck === $key ) {
				$this->assertFileExists( $path );
				$this->assertNotContains( $this->url( $path ), $this->purged );
			} else {
				$this->assertFileDoesNotExist( $path, $key );
				$this->assertContains( $this->url( $path ), $this->purged, $key );
			}
		}
		$this->assertSame( array( $stuck ), array_keys( State::get( $id )['copies'] ) );
	}

	public function test_restore_deletes_the_copies_of_files_it_skipped_or_found_original(): void {
		list( $id, $copies ) = $this->optimized_image();
		$keys                = array_keys( $copies );
		// Rewritten by another plugin since: restore leaves it alone.
		$changed = (string) $keys[0];
		file_put_contents( (string) FileSet::path_for( $changed ), 'rewritten elsewhere' );
		// Already the original again.
		$original = (string) $keys[1];
		copy( OriginalStore::path( $original ), (string) FileSet::path_for( $original ) );

		$result = OriginalStore::restore( $id );

		$this->assertSame( array( $changed ), $result['skipped'] );
		$this->assertNotContains( $original, array_merge( $result['restored'], $result['failed'], $result['skipped'] ) );
		foreach ( array( $changed, $original ) as $key ) {
			$this->assertFileDoesNotExist( $copies[ $key ], $key );
			$this->assertContains( $this->url( $copies[ $key ] ), $this->purged, $key );
		}
		$this->assertSame( array(), State::get( $id )['copies'] );
	}

	public function test_restoring_every_image_deletes_their_copies(): void {
		list( $id, $copies ) = $this->optimized_image();

		RestoreAll::all();

		foreach ( $copies as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertSame( array(), State::get( $id )['copies'] );
	}

	public function test_deleting_the_attachment_deletes_its_copies(): void {
		$id     = $this->upload( 'photo.jpg' );
		$copies = $this->with_copies( $id );

		wp_delete_attachment( $id, true );

		foreach ( $copies as $path ) {
			$this->assertFileDoesNotExist( $path );
			$this->assertContains( $this->url( $path ), $this->purged );
		}
	}

	public function test_an_attachment_that_keeps_the_shared_files_takes_their_copies(): void {
		$original = $this->upload( 'photo.jpg' );
		$other    = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			),
			(string) get_attached_file( $original )
		);
		wp_update_attachment_metadata( $other, wp_get_attachment_metadata( $original ) );
		$this->assertSame( $original, SharedFiles::owner( $other ) );
		$copies  = $this->with_copies( $original );
		$records = State::get( $original )['copies'];

		// Deleted as Polylang does: the files another attachment uses stay.
		add_filter( 'wp_delete_file', '__return_empty_string' );
		wp_delete_attachment( $original, true );
		remove_filter( 'wp_delete_file', '__return_empty_string' );

		$this->assertSame( $records, State::get( $other )['copies'] );
		foreach ( $copies as $path ) {
			$this->assertFileExists( $path );
		}
	}

	public function test_a_size_wordpress_makes_again_loses_its_copy(): void {
		$id     = $this->upload( 'photo.jpg' );
		$meta   = wp_get_attachment_metadata( $id );
		$name   = (string) array_key_first( $meta['sizes'] );
		$key    = (string) FileSet::key_for( dirname( (string) get_attached_file( $id ) ) . '/' . $meta['sizes'][ $name ]['file'] );
		$copies = $this->with_copies( $id );

		unset( $meta['sizes'][ $name ] );
		wp_update_attachment_metadata( $id, $meta );
		StaleGuard::clear( null );
		wp_update_image_subsizes( $id );

		$this->assertFileDoesNotExist( $copies[ $key ] );
		$this->assertArrayNotHasKey( $key, State::get( $id )['copies'] );
		$this->assertContains( $this->url( $copies[ $key ] ), $this->purged );
		unset( $copies[ $key ] );
		foreach ( $copies as $path ) {
			$this->assertFileExists( $path, 'Files WordPress left alone keep their copies.' );
		}
	}

	public function test_a_file_rewritten_behind_our_back_loses_its_copy_when_a_job_starts(): void {
		list( $id, $copies ) = $this->optimized_image();
		$key                 = (string) array_key_first( $copies );
		// Another plugin writes the file again under the same name.
		copy( dirname( __DIR__ ) . '/fixtures/photo.jpg', (string) FileSet::path_for( $key ) );

		$this->assertIsArray( JobService::start( $id, get_current_user_id() ) );

		$this->assertFileDoesNotExist( $copies[ $key ] );
		$this->assertArrayNotHasKey( $key, State::get( $id )['copies'] );
		$this->assertCount( count( $copies ) - 1, State::get( $id )['copies'] );
	}

	public function test_a_renamed_file_takes_its_copy_along(): void {
		list( $id, $copies ) = $this->optimized_image();
		$from                = (string) array_key_first( $copies );
		$old                 = (string) FileSet::path_for( $from );
		$new                 = dirname( $old ) . '/renamed-' . wp_basename( $old );
		// Another plugin renames the main file and updates the attachment.
		rename( $old, $new );
		update_attached_file( $id, $new );
		$to = (string) FileSet::key_for( $new );

		Reconciler::reconcile( $id );

		$this->assertFileDoesNotExist( $copies[ $from ] );
		$this->assertSame( 'webp copy of ' . $from, file_get_contents( Copies::path( $new, 'webp' ) ) );
		$state = State::get( $id )['copies'];
		$this->assertArrayNotHasKey( $from, $state );
		$this->assertSame( (int) filesize( Copies::path( $new, 'webp' ) ), $state[ $to ]['webp']['bytes'] );
		$this->assertArrayHasKey( 'webp', FileSet::file( $id, $to )['copies'] );
		wp_delete_file( Copies::path( $new, 'webp' ) );
		wp_delete_file( $new );
	}

	public function test_a_kept_file_rewritten_behind_our_back_loses_its_copy_when_a_job_starts(): void {
		// Files the plugin left as they were, each with a copy.
		$id     = $this->upload( 'photo.jpg' );
		$copies = $this->with_copies( $id );
		$key    = (string) array_key_first( $copies );
		$path   = (string) FileSet::path_for( $key );
		// Another plugin writes the file again under the same name.
		$editor = wp_get_image_editor( $path );
		$editor->set_quality( 40 );
		$this->assertIsArray( $editor->save( $path ) );

		$this->assertIsArray( JobService::start( $id, get_current_user_id() ) );

		$this->assertFileDoesNotExist( $copies[ $key ] );
		$this->assertArrayNotHasKey( $key, State::get( $id )['copies'] );
		$this->assertCount( count( $copies ) - 1, State::get( $id )['copies'], 'Unchanged files keep theirs.' );
	}

	public function test_a_renamed_kept_file_takes_its_copy_along(): void {
		$id   = $this->upload( 'photo.jpg' );
		$from = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$this->with_copies( $id, array( $from ) );
		$old = (string) FileSet::path_for( $from );
		$new = dirname( $old ) . '/renamed-' . wp_basename( $old );
		rename( $old, $new );
		update_attached_file( $id, $new );
		$to = (string) FileSet::key_for( $new );

		Reconciler::reconcile( $id );

		$this->assertFileDoesNotExist( Copies::path( $old, 'webp' ) );
		$this->assertSame( 'webp copy of ' . $from, file_get_contents( Copies::path( $new, 'webp' ) ) );
		$this->assertSame( array( $to ), array_keys( State::get( $id )['copies'] ) );
		wp_delete_file( Copies::path( $new, 'webp' ) );
		wp_delete_file( $new );
	}

	public function test_forgetting_a_file_with_only_a_copy_deletes_it(): void {
		$id     = $this->upload( 'photo.jpg' );
		$key    = (string) FileSet::key_for( (string) get_attached_file( $id ) );
		$copies = $this->with_copies( $id, array( $key ) );

		$this->assertTrue( OriginalStore::forget_file( $id, $key ) );
		$this->assertFileDoesNotExist( $copies[ $key ] );
		$this->assertSame( array(), State::get( $id )['copies'] );
		$this->assertFalse( OriginalStore::forget_file( $id, $key ), 'Nothing left to forget.' );
	}

	/**
	 * Uninstall keeps copies only when both the images and the records stay.
	 */
	public function test_uninstall_deletes_copies_with_the_originals_or_the_records(): void {
		$cases = array(
			array( 'keep', false, true ),
			array( 'keep', true, false ),
			array( 'delete', false, false ),
			array( 'restore', false, false ),
		);
		foreach ( $cases as list( $images, $records, $kept ) ) {
			list( $id, $copies ) = $this->optimized_image();
			Settings::update(
				array(
					'uninstall' => array(
						'images'  => $images,
						'records' => $records,
					),
				)
			);

			$this->purged = array();

			Uninstaller::site();

			$label = "$images, records " . ( $records ? 'removed' : 'kept' );
			foreach ( $copies as $path ) {
				$this->assertSame( $kept, file_exists( $path ), $label );
				// Cached pages that name a deleted copy are purged.
				$this->assertSame( ! $kept, in_array( $this->url( $path ), $this->purged, true ), $label );
			}
			$this->assertSame( $kept, (bool) State::get( $id )['copies'], $label );
			Installer::install();
		}
	}
}
