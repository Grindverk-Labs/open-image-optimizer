<?php
/**
 * Settings tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Settings\Settings;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Settings\Settings
 */
class SettingsTest extends WP_UnitTestCase {

	public function test_defaults_match_project_definition(): void {
		$s = Settings::get();

		$this->assertFalse( $s['setup_complete'] );
		$this->assertTrue( $s['automatic'] );
		$this->assertTrue( $s['backups'] );
		$this->assertSame( 82, $s['quality']['jpeg'] );
		$this->assertSame( 80, $s['quality']['webp'] );
		$this->assertSame( 'whitelist', $s['metadata']['mode'] );
		$this->assertTrue( $s['metadata']['keep_icc'] );
		$this->assertSame( 25 * MB_IN_BYTES, $s['limits']['max_bytes'] );
		$this->assertSame( 24, $s['limits']['max_megapixels'] );
		$this->assertSame( 10000, $s['log_retention']['max_records'] );
		$this->assertSame( 90, $s['log_retention']['max_days'] );
		$this->assertContains( 'exif:Orientation', $s['metadata']['embedded'] );
		$this->assertContains( 'xmp:mwg-rs:Regions', $s['metadata']['embedded'] );
	}

	public function test_js_test_whitelist_matches_defaults(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture file.
		$js = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/default-embedded.json' ), true );
		$this->assertSame( Settings::defaults()['metadata']['embedded'], $js );
	}

	public function test_update_sanitizes_and_merges(): void {
		$s = Settings::update(
			array(
				'quality'  => array( 'jpeg' => 150 ),
				'metadata' => array(
					'mode'     => 'bogus',
					'embedded' => array( 'exif:Copyright', 'exif:Copyright', '<script>' ),
				),
				'unknown'  => 'ignored',
			)
		);

		$this->assertSame( 100, $s['quality']['jpeg'] );
		$this->assertSame( 80, $s['quality']['webp'], 'Untouched siblings keep their values.' );
		$this->assertSame( 'whitelist', $s['metadata']['mode'] );
		$this->assertSame( array( 'exif:Copyright', 'script' ), $s['metadata']['embedded'], 'Lists are replaced, deduplicated, and cleaned.' );
		$this->assertArrayNotHasKey( 'unknown', get_option( Settings::OPTION ) );
	}

	public function test_settings_filter_applies(): void {
		add_filter(
			'open_optimizer_settings',
			static function ( array $s ): array {
				$s['quality']['webp'] = 55;
				return $s;
			}
		);
		$this->assertSame( 55, Settings::get()['quality']['webp'] );
	}
}
