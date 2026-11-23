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
		$this->assertTrue( $s['keep_originals'] );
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

	/**
	 * @dataProvider malformed_sections
	 *
	 * @param array<string, mixed> $changes Payload with a wrongly shaped section.
	 */
	public function test_update_ignores_malformed_sections( array $changes ): void {
		$s = Settings::update( $changes );

		$this->assertSame( Settings::defaults()[ key( $changes ) ], $s[ key( $changes ) ] );
		$this->assertIsArray( get_option( Settings::OPTION )[ key( $changes ) ] );
	}

	/**
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public function malformed_sections(): array {
		return array(
			'string section' => array( array( 'quality' => 'abc' ) ),
			'number section' => array( array( 'metadata' => 5 ) ),
			'null section'   => array( array( 'uninstall' => null ) ),
		);
	}

	public function test_update_ignores_malformed_list(): void {
		$s = Settings::update( array( 'metadata' => array( 'embedded' => null ) ) );

		$this->assertSame( Settings::defaults()['metadata']['embedded'], $s['metadata']['embedded'] );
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

	public function test_log_retention_has_minimums(): void {
		$s = Settings::update(
			array(
				'log_retention' => array(
					'max_records' => 5,
					'max_days'    => -5,
				),
			)
		);
		$this->assertSame( 100, $s['log_retention']['max_records'] );
		$this->assertSame( 0, $s['log_retention']['max_days'], '0 means no age limit.' );
	}

	public function test_the_images_choice_on_deletion_is_one_of_three(): void {
		$this->assertSame( 'restore', Settings::update( array( 'uninstall' => array( 'images' => 'restore' ) ) )['uninstall']['images'] );
		$this->assertSame( 'keep', Settings::update( array( 'uninstall' => array( 'images' => 'bogus' ) ) )['uninstall']['images'] );
		$this->assertSame( 'keep', Settings::update( array( 'uninstall' => array( 'images' => true ) ) )['uninstall']['images'] );
		$s = Settings::update( array( 'uninstall' => array( 'logs' => 1 ) ) );
		$this->assertTrue( $s['uninstall']['logs'] );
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
