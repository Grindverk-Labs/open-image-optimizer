<?php
/**
 * Schema 6: "backups" renamed to "original copies".
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\Setup;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\State;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Rows written the way schema 5 wrote them.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures on local disk.

/**
 * @covers \OpenOptimizer\Install\Installer
 * @covers \OpenOptimizer\Originals\OriginalStore
 */
class OriginalsRenameTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	private const SUFFIX = 'abcdefghijklmnopqrstuvwx';

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		// A site as schema 5 left it.
		delete_option( OriginalStore::SUFFIX_OPTION );
		delete_option( OriginalStore::LEGACY_FOLDER_OPTION );
		update_option( OriginalStore::LEGACY_SUFFIX_OPTION, self::SUFFIX, false );
		update_option( Installer::SCHEMA_OPTION, 5, false );
	}

	/**
	 * Creates the folder schema 5 used, with one copy in it.
	 */
	private function legacy_folder(): string {
		$dir = OriginalStore::uploads_dir() . '/' . OriginalStore::LEGACY_FOLDER . self::SUFFIX;
		wp_mkdir_p( "$dir/2026/11" );
		file_put_contents( "$dir/2026/11/photo.jpg", 'original' );
		return wp_normalize_path( $dir );
	}

	public function test_the_upgrade_moves_options_manifests_settings_and_reasons(): void {
		global $wpdb;
		$dir = $this->legacy_folder();
		update_option( 'open_optimizer_backup_bytes', 8, false );
		update_option(
			'open_optimizer_backup_exposure',
			array(
				'status'     => 'protected',
				'checked_at' => 1,
			),
			false
		);
		$id = self::factory()->attachment->create();
		add_post_meta(
			$id,
			'_open_optimizer_backups',
			array(
				'2026/11/photo.jpg' => array(
					'file'  => '2026/11/photo.jpg',
					'bytes' => 8,
					'sha1'  => sha1( 'original' ),
				),
			)
		);
		$stored                         = Settings::stored();
		$stored['backups']              = false;
		$stored['uninstall']['backups'] = true;
		unset( $stored['keep_originals'], $stored['uninstall']['originals'] );
		update_option( Settings::OPTION, $stored );
		$wpdb->insert(
			JobRepository::table( 'oo_log' ),
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'attachment_id' => $id,
				'user_id'       => 1,
				'outcome'       => 'skipped',
				'reason'        => 'no-backup',
				'settings'      => '{}',
				'files'         => '[{"key":"2026/11/photo.jpg","reason":"backup-missing"}]',
			)
		);
		$log = (int) $wpdb->insert_id;

		Installer::maybe_upgrade();

		$this->assertSame( Installer::SCHEMA_VERSION, (int) get_option( Installer::SCHEMA_OPTION ) );
		$this->assertSame( self::SUFFIX, OriginalStore::suffix() );
		$this->assertFalse( get_option( OriginalStore::LEGACY_SUFFIX_OPTION ) );
		$this->assertSame( $dir, OriginalStore::dir(), 'The folder keeps its name.' );
		$this->assertStringContainsString( 'location ~ /open-optimizer-backups- {', OriginalStore::nginx_rule() );
		$this->assertSame( 8, OriginalStore::usage() );
		$this->assertFalse( get_option( 'open_optimizer_backup_bytes' ) );
		$this->assertSame( 'protected', OriginalStore::last_exposure()['status'] );
		$this->assertSame( 8, State::originals( $id )['2026/11/photo.jpg']['bytes'] );
		$this->assertSame( '', get_post_meta( $id, '_open_optimizer_backups', true ) );
		$this->assertFalse( Settings::get()['keep_originals'] );
		$this->assertTrue( Settings::get()['uninstall']['originals'] );
		$this->assertArrayNotHasKey( 'backups', get_option( Settings::OPTION ) );
		$table = JobRepository::table( 'oo_log' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT reason, files FROM {$table} WHERE id = %d", $log ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		$this->assertSame( 'no-original', $row['reason'] );
		$this->assertSame( '[{"key":"2026/11/photo.jpg","reason":"original-missing"}]', $row['files'] );

		// Running it again changes nothing.
		update_option( Installer::SCHEMA_OPTION, 5, false );
		Installer::maybe_upgrade();
		$this->assertSame( $dir, OriginalStore::dir() );
		$this->assertFalse( Settings::get()['keep_originals'] );
	}

	public function test_a_request_before_the_upgrade_finds_the_old_folder(): void {
		$dir = $this->legacy_folder();

		// A REST request from a tab left open across the update.
		$this->assertSame( $dir, OriginalStore::dir() );
		$this->assertTrue( (bool) get_option( OriginalStore::LEGACY_FOLDER_OPTION ) );
	}

	public function test_a_site_without_copies_gets_the_new_name(): void {
		Installer::maybe_upgrade();

		$this->assertSame( self::SUFFIX, OriginalStore::suffix() );
		$this->assertStringEndsWith( '/' . OriginalStore::FOLDER . self::SUFFIX, OriginalStore::dir() );
		$this->assertStringContainsString( 'location ~ /open-optimizer-originals- {', OriginalStore::nginx_rule() );
	}

	public function test_the_old_filter_still_works_with_a_notice(): void {
		add_filter( 'open_optimizer_backup_dir', static fn(): string => '/srv/private/old' );
		$this->setExpectedDeprecated( 'open_optimizer_backup_dir' );

		$this->assertSame( '/srv/private/old', OriginalStore::dir() );
		$this->assertSame( 'filter', OriginalStore::location() );

		add_filter( 'open_optimizer_originals_dir', static fn(): string => '/srv/private/new' );
		$this->assertSame( '/srv/private/new', OriginalStore::dir(), 'The new filter wins.' );
	}

	public function test_no_rename_notice_without_the_old_constant(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertFalse( OriginalStore::uses_legacy_constant() );
		ob_start();
		Setup::legacy_constant_notice();
		$this->assertSame( '', ob_get_clean() );
	}
}
