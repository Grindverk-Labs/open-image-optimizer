<?php
/**
 * Which callbacks are left out of the plugin's own metadata saves.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Media\RescaleGuard;
use WP_UnitTestCase;

/**
 * LiteSpeedCacheTest covers the saves themselves.
 *
 * @covers \OpenOptimizer\Media\RescaleGuard
 */
class RescaleGuardTest extends WP_UnitTestCase {

	/**
	 * Times the stand-in's callbacks ran.
	 *
	 * @var int
	 */
	private static int $ran = 0;

	public function set_up(): void {
		parent::set_up();
		self::$ran = 0;
	}

	/**
	 * Stands in for another plugin's static callback.
	 *
	 * @param mixed $meta Metadata being saved.
	 * @return mixed
	 */
	public static function rescale( $meta ) {
		++self::$ran;
		return $meta;
	}

	/**
	 * Stands in for a callback that isn't named in the filter.
	 *
	 * @param mixed $meta Metadata being saved.
	 * @return mixed
	 */
	public static function other( $meta ) {
		++self::$ran;
		return $meta;
	}

	/**
	 * Every way WordPress accepts a class method as a callback.
	 *
	 * @return array<string, array{callable}>
	 */
	public function named_callbacks(): array {
		return array(
			'object and method'      => array( array( $this, 'rescale' ) ),
			'class and method'       => array( array( self::class, 'rescale' ) ),
			'class::method (string)' => array( self::class . '::rescale' ),
		);
	}

	/**
	 * @dataProvider named_callbacks
	 *
	 * @param callable $callback Hooked callback.
	 */
	public function test_a_named_callback_is_left_out_and_put_back( callable $callback ): void {
		add_filter(
			'open_optimizer_rescale_filters',
			static function ( array $filters ): array {
				$filters[] = array( self::class, 'rescale' );
				return $filters;
			}
		);
		add_filter( 'wp_update_attachment_metadata', $callback, 9 );

		RescaleGuard::during( static fn() => apply_filters( 'wp_update_attachment_metadata', array(), 1 ) );

		$this->assertSame( 0, self::$ran );
		$this->assertSame( 9, has_filter( 'wp_update_attachment_metadata', $callback ) );
		apply_filters( 'wp_update_attachment_metadata', array(), 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's hook.
		$this->assertSame( 1, self::$ran, 'Other saves still run it.' );
	}

	public function test_other_callbacks_still_run(): void {
		add_filter(
			'open_optimizer_rescale_filters',
			static fn(): array => array( array( self::class, 'rescale' ) )
		);
		add_filter( 'wp_update_attachment_metadata', array( self::class, 'other' ) );
		add_filter( 'wp_update_attachment_metadata', self::class . '::other', 11 );
		add_filter( 'wp_update_attachment_metadata', '__return_empty_array', 12 );

		RescaleGuard::during( static fn() => apply_filters( 'wp_update_attachment_metadata', array(), 1 ) );

		$this->assertSame( 2, self::$ran );
	}
}
