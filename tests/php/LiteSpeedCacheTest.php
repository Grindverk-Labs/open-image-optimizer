<?php
/**
 * LiteSpeed's rescale filter and the plugin's own metadata saves.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Bulk\Regenerator;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Integrations\LiteSpeedCache;
use OpenOptimizer\Media\Disk;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\RescaleGuard;
use WP_UnitTestCase;

require_once __DIR__ . '/stubs/LiteSpeedMedia.php';

/**
 * @covers \OpenOptimizer\Media\RescaleGuard
 * @covers \OpenOptimizer\Integrations\LiteSpeedCache
 */
class LiteSpeedCacheTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * The hooked stand-in, as LiteSpeed hooks it while the option is on.
	 *
	 * @var \LiteSpeed\Media
	 */
	private \LiteSpeed\Media $litespeed;

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		$this->litespeed = new \LiteSpeed\Media();
	}

	/**
	 * Hooks the stand-in at LiteSpeed's priority.
	 */
	private function turn_on(): void {
		add_filter( 'wp_update_attachment_metadata', array( $this->litespeed, 'rescale_ori' ), 9, 2 );
	}

	public function test_file_size_updates_leave_the_filter_out_and_put_it_back(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->turn_on();
		$others = 0;
		add_filter(
			'wp_update_attachment_metadata',
			static function ( $meta ) use ( &$others ) {
				++$others;
				return $meta;
			}
		);

		Disk::update_filesizes( $id, array_keys( FileSet::for_attachment( $id ) ) );

		$this->assertSame( array(), $this->litespeed->calls );
		$this->assertSame( 1, $others, 'Other filters still run.' );
		$this->assertSame( 9, has_filter( 'wp_update_attachment_metadata', array( $this->litespeed, 'rescale_ori' ) ) );
		wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $id, true ) );
		$this->assertSame( array( $id ), $this->litespeed->calls, 'Other saves still run it, with both arguments.' );
	}

	public function test_generating_missing_sizes_leaves_the_filter_out(): void {
		$id = $this->upload( 'photo.jpg' );
		add_image_size( 'oo_rescale', 102, 102, true );
		try {
			$this->turn_on();
			Regenerator::fill_missing( $id );
			$this->assertArrayHasKey( 'oo_rescale', wp_get_attachment_metadata( $id, true )['sizes'] );
			$this->assertSame( array(), $this->litespeed->calls );
			$this->assertSame( 9, has_filter( 'wp_update_attachment_metadata', array( $this->litespeed, 'rescale_ori' ) ) );
		} finally {
			remove_image_size( 'oo_rescale' );
		}
	}

	public function test_the_filter_is_put_back_when_the_change_throws(): void {
		$this->turn_on();
		try {
			RescaleGuard::during(
				static function (): void {
					throw new \RuntimeException( 'failed' );
				}
			);
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'failed', $e->getMessage() );
		}
		$this->assertSame( 9, has_filter( 'wp_update_attachment_metadata', array( $this->litespeed, 'rescale_ori' ) ) );
	}

	public function test_site_health_warns_only_while_the_filter_is_hooked(): void {
		$this->assertSame( 10, has_filter( 'site_status_tests', array( LiteSpeedCache::class, 'add_test' ) ) );
		$this->assertArrayNotHasKey( LiteSpeedCache::RESCALE_TEST, LiteSpeedCache::add_test( array( 'direct' => array() ) )['direct'] );

		$this->turn_on();
		$tests = LiteSpeedCache::add_test( array( 'direct' => array() ) )['direct'];

		$this->assertArrayHasKey( LiteSpeedCache::RESCALE_TEST, $tests );
		$result = call_user_func( $tests[ LiteSpeedCache::RESCALE_TEST ]['test'] );
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertSame( LiteSpeedCache::RESCALE_TEST, $result['test'] );
		$this->assertStringContainsString( 'Auto Rescale Original Images', $result['description'] );
	}
}
