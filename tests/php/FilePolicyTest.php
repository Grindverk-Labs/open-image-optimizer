<?php
/**
 * Unit tests for Media\FilePolicy.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\FilePolicy;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Queue\JobService;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Media\FilePolicy
 */
class FilePolicyTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	private const FIXTURES = __DIR__ . '/../fixtures';

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_path_containment_blocks_traversal_and_outside_paths(): void {
		$uploads = wp_get_upload_dir()['basedir'];
		$this->assertTrue( FilePolicy::inside_uploads( $uploads . '/2026/01/photo.jpg' ) );
		$this->assertFalse( FilePolicy::inside_uploads( $uploads ) );
		$this->assertFalse( FilePolicy::inside_uploads( $uploads . '/../../wp-config.php' ) );
		$this->assertFalse( FilePolicy::inside_uploads( ABSPATH . 'wp-config.php' ) );

		$originals = OriginalStore::dir();
		$this->assertTrue( FilePolicy::inside_originals( $originals, true ) );
		$this->assertFalse( FilePolicy::inside_originals( $originals, false ) );
		$this->assertTrue( FilePolicy::inside_originals( $originals . '/2026/01/photo.jpg', false ) );
		$this->assertFalse( FilePolicy::inside_originals( $originals . '/../photo.jpg', false ) );

		$this->assertTrue( FilePolicy::is_safe_original_key( '2026/01/photo.jpg' ) );
		$this->assertFalse( FilePolicy::is_safe_original_key( '' ) );
		$this->assertFalse( FilePolicy::is_safe_original_key( '../escape.jpg' ) );
		$this->assertFalse( FilePolicy::is_safe_original_key( '2026/../../escape.jpg' ) );
	}

	public function test_path_containment_blocks_symlink_escapes(): void {
		$outside_file = $this->temp_path( 'outside.jpg' );
		file_put_contents( $outside_file, 'outside' );
		$outside_dir = dirname( $outside_file );

		$uploads      = wp_get_upload_dir()['basedir'];
		$file_link    = $uploads . '/oo-link-' . wp_generate_password( 8, false ) . '.jpg';
		$dir_link     = $uploads . '/oo-dir-' . wp_generate_password( 8, false );
		$orig_key     = 'oo-orig-link-' . wp_generate_password( 8, false ) . '.jpg';
		$orig_link    = OriginalStore::path( $orig_key );
		$created_link = array();

		try {
			OriginalStore::ensure_dir();
			$this->assertTrue( symlink( $outside_file, $file_link ) );
			$created_link[] = $file_link;
			$this->assertTrue( symlink( $outside_dir, $dir_link ) );
			$created_link[] = $dir_link;
			$this->assertTrue( symlink( $outside_file, $orig_link ) );
			$created_link[] = $orig_link;

			$this->assertFalse( FilePolicy::inside_uploads( $file_link ) );
			$this->assertNull( FilePolicy::uploads_relative_key( $file_link ) );
			$this->assertFalse( FilePolicy::inside_uploads( $dir_link . '/nested/future.jpg' ) );
			$this->assertFalse( FilePolicy::inside_originals( $orig_link, false ) );
			$this->assertFalse( FilePolicy::is_safe_original_key( $orig_key ) );

			// Broken symlinks pointing to nonexistent targets outside must also be rejected.
			$broken_upload = $uploads . '/oo-broken-' . wp_generate_password( 8, false ) . '.jpg';
			$broken_orig   = 'oo-broken-orig-' . wp_generate_password( 8, false ) . '.jpg';
			$this->assertTrue( symlink( $outside_dir . '/does-not-exist.jpg', $broken_upload ) );
			$created_link[] = $broken_upload;
			$this->assertTrue( symlink( $outside_dir . '/does-not-exist.jpg', OriginalStore::path( $broken_orig ) ) );
			$created_link[] = OriginalStore::path( $broken_orig );

			$this->assertFalse( FilePolicy::inside_uploads( $broken_upload ) );
			$this->assertFalse( FilePolicy::inside_uploads( $broken_upload . '/' ) );
			$this->assertFalse( FilePolicy::inside_originals( OriginalStore::path( $broken_orig ), false ) );
			$this->assertFalse( FilePolicy::inside_originals( OriginalStore::path( $broken_orig ) . '/', false ) );
			$this->assertFalse( FilePolicy::is_safe_original_key( $broken_orig ) );
		} finally {
			foreach ( $created_link as $link ) {
				if ( is_link( $link ) ) {
					unlink( $link );
				}
			}
		}

		// A misconfigured root ('/') or empty ('') originals dir must not match arbitrary paths.
		$root_filter = static fn(): string => '/';
		add_filter( 'open_optimizer_originals_dir', $root_filter );
		try {
			$this->assertFalse( FilePolicy::inside_originals( '/etc/passwd', false ) );
		} finally {
			remove_filter( 'open_optimizer_originals_dir', $root_filter );
		}

		$empty_filter = static fn(): string => '';
		add_filter( 'open_optimizer_originals_dir', $empty_filter );
		try {
			$this->assertSame( '', FilePolicy::resolve_path( '' ) );
			$this->assertFalse( FilePolicy::inside_originals( (string) getcwd() . '/file.jpg', true ) );
			$this->assertFalse( FilePolicy::inside_originals( (string) getcwd(), true ) );
			$this->assertFalse( FilePolicy::inside_uploads( '' ) );
		} finally {
			remove_filter( 'open_optimizer_originals_dir', $empty_filter );
		}
	}

	public function test_validate_upload_checks_mime_dimensions_animation_and_size(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );

		// Wrong MIME (PNG uploaded for a JPEG target).
		$this->assertSame(
			array(
				'status' => 'failed',
				'reason' => 'mime-mismatch',
			),
			FilePolicy::validate_upload( $file, self::FIXTURES . '/graphic-alpha.png', 'image/jpeg', (int) $file['bytes'] )
		);

		// Wrong dimensions (small JPEG vs 1600x900).
		$this->assertSame(
			array(
				'status' => 'failed',
				'reason' => 'dimensions-changed',
			),
			FilePolicy::validate_upload( $file, self::FIXTURES . '/gen/gray.jpg', 'image/jpeg', (int) $file['bytes'] )
		);

		// Animated candidate rejected.
		$anim_info = wp_getimagesize( self::FIXTURES . '/gen/animated.webp' );
		$anim_file = array(
			'width'  => (int) $anim_info[0],
			'height' => (int) $anim_info[1],
			'bytes'  => 999999,
		);
		$this->assertSame(
			array(
				'status' => 'failed',
				'reason' => 'animated',
			),
			FilePolicy::validate_upload( $anim_file, self::FIXTURES . '/gen/animated.webp', 'image/webp', 999999 )
		);

		// Not smaller than max_bytes.
		$this->assertSame(
			array(
				'status' => 'skipped',
				'reason' => 'not-smaller',
			),
			FilePolicy::validate_upload( $file, $file['path'], 'image/jpeg', (int) $file['bytes'] )
		);

		// Valid smaller candidate passes.
		$ok = FilePolicy::validate_upload( $file, $file['path'], 'image/jpeg', (int) $file['bytes'] + 1 );
		$this->assertSame( 'ok', $ok['status'] );
		$this->assertSame( (int) $file['bytes'], $ok['bytes'] );
		$this->assertSame( 'image/jpeg', $ok['mime'] );
	}

	public function test_restore_decision_distinguishes_apply_already_original_and_modified(): void {
		$id   = $this->upload( 'photo.jpg' );
		$file = $this->first_file( $id );
		OriginalStore::keep( $id, $file );
		$file = FileSet::file( $id, $file['key'], false );

		// Disk matches original copy.
		$this->assertSame( FilePolicy::RESTORE_ALREADY_ORIGINAL, FilePolicy::restore_decision( $file, null ) );

		// Disk matches what the plugin wrote.
		file_put_contents( $file['path'], 'optimized' );
		$record = array( 'optimized_sha1' => sha1( 'optimized' ) );
		$this->assertSame( FilePolicy::RESTORE_APPLY, FilePolicy::restore_decision( $file, $record ) );

		// Disk modified by another tool.
		file_put_contents( $file['path'], 'edited-by-other-plugin' );
		$this->assertSame( FilePolicy::RESTORE_MODIFIED, FilePolicy::restore_decision( $file, $record ) );

		// Missing file on disk can be restored from original.
		wp_delete_file( $file['path'] );
		$this->assertSame( FilePolicy::RESTORE_APPLY, FilePolicy::restore_decision( $file, $record ) );
	}

	public function test_operation_exclusivity_guards(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->assertNull( FilePolicy::restore_conflict() );
		$this->assertNull( FilePolicy::can_optimize_attachment( $id ) );
		$this->assertNull( FilePolicy::can_restore_attachment( $id ) );
		$this->assertNull( FilePolicy::can_purge_originals( $id ) );
		$this->assertNull( FilePolicy::can_run_site_action( FilePolicy::SITE_PURGE_ORIGINALS ) );
		$this->assertNull( FilePolicy::can_run_site_action( FilePolicy::SITE_DELETE_COPIES ) );
		$this->assertNull( FilePolicy::can_run_site_action( FilePolicy::SITE_RESTORE_ALL ) );

		// Active job blocks attachment restore/purge and all site-wide actions.
		$job = JobService::start( $id, get_current_user_id() );
		$this->assertIsArray( $job );

		$restore_err = FilePolicy::can_restore_attachment( $id );
		$this->assertInstanceOf( WP_Error::class, $restore_err );
		$this->assertSame( 'open_optimizer_busy', $restore_err->get_error_code() );
		$this->assertSame( 409, $restore_err->get_error_data()['status'] );

		$purge_err = FilePolicy::can_purge_originals( $id );
		$this->assertInstanceOf( WP_Error::class, $purge_err );
		$this->assertSame( 'open_optimizer_busy', $purge_err->get_error_code() );
		$this->assertSame( 409, $purge_err->get_error_data()['status'] );

		foreach ( array( FilePolicy::SITE_PURGE_ORIGINALS, FilePolicy::SITE_DELETE_COPIES, FilePolicy::SITE_RESTORE_ALL ) as $action ) {
			$site_err = FilePolicy::can_run_site_action( $action );
			$this->assertInstanceOf( WP_Error::class, $site_err, $action );
			$this->assertSame( 'open_optimizer_busy', $site_err->get_error_code(), $action );
		}

		JobService::cancel( (int) $job['id'] );

		// Active site-wide restore blocks new jobs, per-image purge, and site-wide purge,
		// but allows RestoreAll::batch() (can_restore_attachment) and deleting copies.
		set_transient( RestoreAll::RUNNING, 1, MINUTE_IN_SECONDS );
		try {
			$conflict = FilePolicy::restore_conflict();
			$this->assertInstanceOf( WP_Error::class, $conflict );
			$this->assertSame( 'open_optimizer_restoring', $conflict->get_error_code() );
			$this->assertSame( 409, $conflict->get_error_data()['status'] );

			$opt_err = FilePolicy::can_optimize_attachment( $id );
			$this->assertInstanceOf( WP_Error::class, $opt_err );
			$this->assertSame( 'open_optimizer_restoring', $opt_err->get_error_code() );
			$this->assertSame( 409, $opt_err->get_error_data()['status'] );

			$img_purge_err = FilePolicy::can_purge_originals( $id );
			$this->assertInstanceOf( WP_Error::class, $img_purge_err );
			$this->assertSame( 'open_optimizer_restoring', $img_purge_err->get_error_code() );
			$this->assertSame( 409, $img_purge_err->get_error_data()['status'] );

			$this->assertNull( FilePolicy::can_restore_attachment( $id ) );

			$site_purge_err = FilePolicy::can_run_site_action( FilePolicy::SITE_PURGE_ORIGINALS );
			$this->assertInstanceOf( WP_Error::class, $site_purge_err );
			$this->assertSame( 'open_optimizer_restoring', $site_purge_err->get_error_code() );
			$this->assertNull( FilePolicy::can_run_site_action( FilePolicy::SITE_DELETE_COPIES ) );
			$this->assertNull( FilePolicy::can_run_site_action( FilePolicy::SITE_RESTORE_ALL ) );
		} finally {
			delete_transient( RestoreAll::RUNNING );
		}

		// Unsupported attachment blocked from optimization.
		$this->assertSame( 'open_optimizer_unsupported', FilePolicy::can_optimize_attachment( 999999 )->get_error_code() );
	}
}
