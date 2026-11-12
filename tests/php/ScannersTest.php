<?php
/**
 * Uploads scanners and the originals folder.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Media\Support;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\Scanners;
use OpenOptimizer\Queue\JobService;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Originals\Scanners
 * @covers \OpenOptimizer\Originals\OriginalStore::contains
 * @covers \OpenOptimizer\Media\Support::is_supported
 */
class ScannersTest extends WP_UnitTestCase {

	/**
	 * Points the originals folder somewhere else for one test.
	 *
	 * @param string $dir Folder.
	 */
	private function move_originals( string $dir ): void {
		add_filter( 'open_optimizer_originals_dir', static fn(): string => $dir );
	}

	public function test_the_filters_are_added_before_plugins_loaded(): void {
		// Media Cleaner reads its list in a plugins_loaded callback that runs before ours.
		$this->assertSame( 10, has_filter( 'wpmc_excluded_dirs', array( Scanners::class, 'media_cleaner' ) ) );
		$this->assertSame( 10, has_filter( 'media_sync_filter_is_scan_object_ignored', array( Scanners::class, 'media_sync' ) ) );
		$source = (string) file_get_contents( OPEN_OPTIMIZER_DIR . 'open-optimizer.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$this->assertStringContainsString( "\nOpenOptimizer\\Originals\\Scanners::register();", $source );
	}

	public function test_media_cleaner_skips_the_folder_by_name(): void {
		$names = apply_filters( 'wpmc_excluded_dirs', array( '.', '..', 'wpmc-trash' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Media Cleaner's filter.

		$this->assertSame( array( '.', '..', 'wpmc-trash', wp_basename( OriginalStore::dir() ) ), $names );
	}

	public function test_a_folder_outside_uploads_is_not_named_to_media_cleaner(): void {
		// It isn't scanned, and Media Cleaner would skip every folder with its name.
		$this->move_originals( get_temp_dir() . 'originals' );

		$this->assertSame( array( 'wpmc-trash' ), apply_filters( 'wpmc_excluded_dirs', array( 'wpmc-trash' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Media Cleaner's filter.
	}

	public function test_media_sync_skips_the_folder_and_keeps_its_own_rules_elsewhere(): void {
		$dir     = OriginalStore::dir();
		$uploads = wp_get_upload_dir()['basedir'];
		$ignored = static fn( bool $ignored, string $path ): bool => (bool) apply_filters( 'media_sync_filter_is_scan_object_ignored', $ignored, $path, wp_basename( $path ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Media Sync's filter.

		$this->assertTrue( $ignored( false, $dir ) );
		$this->assertTrue( $ignored( false, "$dir/2026/11/photo.jpg" ) );
		$this->assertFalse( $ignored( false, "$uploads/2026/11/photo.jpg" ) );
		$this->assertTrue( $ignored( true, "$uploads/2026/11/photo-300x200.jpg" ), 'Its own decision stands.' );
		$this->assertFalse( $ignored( false, $dir . '-other/photo.jpg' ), 'A folder whose name only starts the same.' );
	}

	public function test_contains_resolves_dots_and_missing_paths(): void {
		$dir = OriginalStore::dir();

		$this->assertTrue( OriginalStore::contains( $dir ) );
		$this->assertTrue( OriginalStore::contains( "$dir/no/such/folder/photo.jpg" ) );
		$this->assertFalse( OriginalStore::contains( "$dir/../photo.jpg" ) );
		$this->assertFalse( OriginalStore::contains( dirname( $dir ) ) );
	}

	public function test_an_image_imported_from_the_originals_folder_is_not_optimized(): void {
		$attach   = static fn( string $file ): int => (int) wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Imported',
				'post_status'    => 'inherit',
			),
			$file
		);
		$imported = $attach( OriginalStore::path( '2026/11/photo.jpg' ) );
		$regular  = $attach( wp_get_upload_dir()['basedir'] . '/2026/11/photo.jpg' );

		// Optimizing it would replace the original copy it was made from.
		$this->assertFalse( Support::is_supported( $imported ) );
		$this->assertSame( 'open_optimizer_unsupported', JobService::start( $imported, 1 )->get_error_code() );
		$this->assertTrue( Support::is_supported( $regular ) );
	}
}
