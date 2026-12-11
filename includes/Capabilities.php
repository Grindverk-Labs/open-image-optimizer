<?php
/**
 * Plugin capabilities.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer;

use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Maps plugin meta capabilities onto native WordPress capabilities. The
 * mapping is configurable in settings and through a filter.
 */
final class Capabilities {

	/** Configure settings, delete original copies, manage all jobs. */
	public const MANAGE = 'open_optimizer_manage';

	/** Optimize media; with a post ID, also requires edit_post on it. */
	public const OPTIMIZE = 'open_optimizer_optimize';

	/** Read every user's log records. */
	public const VIEW_ALL_LOGS = 'open_optimizer_view_all_logs';

	/**
	 * Hooks capability mapping.
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map' ), 10, 4 );
	}

	/**
	 * Returns the meta capability → primitive capability map.
	 *
	 * @return array<string, string>
	 */
	public static function mapping(): array {
		$configured = Settings::get()['capabilities'];
		$map        = array(
			self::MANAGE        => $configured['manage'],
			self::OPTIMIZE      => $configured['optimize'],
			self::VIEW_ALL_LOGS => $configured['view_all_logs'],
		);

		/**
		 * Filters which native capability each plugin capability requires.
		 *
		 * @param array<string, string> $map Plugin capability => native capability.
		 */
		return (array) apply_filters( 'open_optimizer_capability_map', $map );
	}

	/**
	 * Filter callback for map_meta_cap.
	 *
	 * @param string[] $caps    Primitive caps required.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User ID.
	 * @param mixed[]  $args    Extra arguments; args[0] may be an attachment ID.
	 * @return string[]
	 */
	public static function map( array $caps, string $cap, int $user_id, array $args ): array {
		$map = self::mapping();
		if ( ! isset( $map[ $cap ] ) ) {
			return $caps;
		}

		$target = sanitize_key( (string) $map[ $cap ] );
		$own    = array( self::MANAGE, self::OPTIMIZE, self::VIEW_ALL_LOGS );
		if ( '' === $target || in_array( $target, $own, true ) ) {
			return array( 'do_not_allow' );
		}

		$required = array( $target );
		if ( self::OPTIMIZE === $cap && array_key_exists( 0, $args ) ) {
			$required = array_merge( $required, map_meta_cap( 'edit_post', $user_id, (int) $args[0] ) );
		}
		return array_values( array_unique( $required ) );
	}
}
