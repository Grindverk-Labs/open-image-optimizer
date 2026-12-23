<?php
/**
 * Listed attachment metadata survives the plugin's own changes.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Bulk\Regenerator;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\Disk;
use OpenOptimizer\Media\FileSet;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Media\MetaGuard
 */
class MetaGuardTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
	}

	/**
	 * Another plugin's filter that drops keys from every metadata update.
	 *
	 * @param string[] $keys Keys to drop.
	 */
	private function drop_on_update( array $keys ): void {
		add_filter(
			'wp_update_attachment_metadata',
			static function ( $meta ) use ( $keys ) {
				return is_array( $meta ) ? array_diff_key( $meta, array_flip( $keys ) ) : $meta;
			}
		);
	}

	public function test_listed_keys_are_put_back_after_a_file_size_update(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->assertNotEmpty( wp_get_attachment_metadata( $id )['image_meta'] );
		$meta                 = wp_get_attachment_metadata( $id, true );
		$meta['focal_point']  = array( 0.3, 0.6 );
		$meta['other_plugin'] = 'x';
		$image_meta           = $meta['image_meta'];
		update_post_meta( $id, '_wp_attachment_metadata', $meta );
		add_filter(
			'open_optimizer_settings',
			static function ( array $settings ): array {
				$settings['metadata']['attachment_meta'] = array( 'image_meta', 'focal_point' );
				return $settings;
			}
		);
		$this->drop_on_update( array( 'image_meta', 'focal_point', 'other_plugin' ) );

		$keys = array_keys( FileSet::for_attachment( $id ) );
		Disk::update_filesizes( $id, $keys );

		$after = wp_get_attachment_metadata( $id, true );
		$this->assertSame( $image_meta, $after['image_meta'] );
		$this->assertSame( array( 0.3, 0.6 ), $after['focal_point'] );
		$this->assertArrayNotHasKey( 'other_plugin', $after, 'Unlisted keys are not protected.' );
	}

	public function test_listed_keys_are_put_back_after_generating_missing_sizes(): void {
		$id         = $this->upload( 'photo.jpg' );
		$image_meta = wp_get_attachment_metadata( $id, true )['image_meta'];
		add_image_size( 'oo_guard', 101, 101, true );
		try {
			$this->drop_on_update( array( 'image_meta' ) );
			Regenerator::fill_missing( $id );
			$after = wp_get_attachment_metadata( $id, true );
			$this->assertArrayHasKey( 'oo_guard', $after['sizes'], 'The new size is kept too.' );
			$this->assertSame( $image_meta, $after['image_meta'] );
		} finally {
			remove_image_size( 'oo_guard' );
		}
	}

	public function test_backslashes_in_kept_values_survive(): void {
		$id                              = $this->upload( 'photo.jpg' );
		$meta                            = wp_get_attachment_metadata( $id, true );
		$meta['image_meta']['copyright'] = 'ACME\\Studio';
		$meta['image_meta']['caption']   = 'C:\\\\photos';
		update_post_meta( $id, '_wp_attachment_metadata', wp_slash( $meta ) );
		$this->drop_on_update( array( 'image_meta' ) );

		Disk::update_filesizes( $id, array_keys( FileSet::for_attachment( $id ) ) );

		$after = wp_get_attachment_metadata( $id, true );
		$this->assertSame( 'ACME\\Studio', $after['image_meta']['copyright'] );
		$this->assertSame( 'C:\\\\photos', $after['image_meta']['caption'] );
	}

	public function test_listed_file_keys_do_not_undo_the_plugins_updates(): void {
		$id = $this->upload( 'photo.jpg' );
		add_filter(
			'open_optimizer_settings',
			static function ( array $settings ): array {
				$settings['metadata']['attachment_meta'] = array( 'image_meta', 'sizes', 'filesize' );
				return $settings;
			}
		);
		add_image_size( 'oo_guard', 101, 101, true );
		try {
			Regenerator::fill_missing( $id );
			$this->assertArrayHasKey( 'oo_guard', wp_get_attachment_metadata( $id, true )['sizes'] );
		} finally {
			remove_image_size( 'oo_guard' );
		}

		// A stale stored size, as after a replacement: the update corrects it.
		$meta             = wp_get_attachment_metadata( $id, true );
		$meta['filesize'] = 1;
		update_post_meta( $id, '_wp_attachment_metadata', $meta );
		Disk::update_filesizes( $id, array_keys( FileSet::for_attachment( $id ) ) );
		$this->assertSame( filesize( get_attached_file( $id ) ), wp_get_attachment_metadata( $id, true )['filesize'] );
	}

	public function test_nothing_is_written_when_the_keys_are_intact(): void {
		$id     = $this->upload( 'photo.jpg' );
		$writes = 0;
		add_action(
			'updated_post_meta',
			static function ( $meta_id, $object_id, $key ) use ( &$writes ): void {
				if ( '_wp_attachment_metadata' === $key ) {
					++$writes;
				}
			},
			10,
			3
		);
		Disk::update_filesizes( $id, array_keys( FileSet::for_attachment( $id ) ) );
		$this->assertLessThanOrEqual( 1, $writes, 'Only the size update itself.' );
	}
}
