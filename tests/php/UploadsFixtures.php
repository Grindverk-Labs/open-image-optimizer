<?php
/**
 * Shared upload helpers for tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Media\FileSet;

/**
 * Creates real uploads from fixtures and cleans up uploads and backups.
 */
trait UploadsFixtures {

	/**
	 * Backup directories that existed before the test (the dev site's own).
	 *
	 * @var string[]
	 */
	private array $existing_backup_dirs = array();

	public function set_up(): void {
		parent::set_up();
		$this->existing_backup_dirs = $this->backup_dirs();
	}

	public function tear_down(): void {
		$this->remove_added_uploads();
		// Tests share the site's uploads directory; remove only what they created.
		foreach ( array_diff( $this->backup_dirs(), $this->existing_backup_dirs ) as $dir ) {
			$this->delete_folders( $dir );
		}
		foreach ( (array) glob( get_temp_dir() . 'oo-*' ) as $tmp ) {
			wp_delete_file( $tmp );
		}
		parent::tear_down();
	}

	/**
	 * Backup directories in the uploads base directory.
	 *
	 * @return string[]
	 */
	private function backup_dirs(): array {
		return (array) glob( wp_get_upload_dir()['basedir'] . '/open-optimizer-backups-*', GLOB_ONLYDIR );
	}

	/**
	 * Uploads a fixture through core so its sizes are generated.
	 *
	 * @param string $file Fixture path relative to tests/fixtures.
	 */
	protected function upload( string $file ): int {
		$tmp = get_temp_dir() . wp_unique_filename( get_temp_dir(), wp_basename( $file ) );
		copy( dirname( __DIR__ ) . '/fixtures/' . $file, $tmp );
		$id = self::factory()->attachment->create_upload_object( $tmp );
		wp_delete_file( $tmp );
		return (int) $id;
	}

	/**
	 * The attachment's first (full) file record.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	protected function first_file( int $id ): array {
		$files = FileSet::for_attachment( $id );
		return reset( $files );
	}
}
