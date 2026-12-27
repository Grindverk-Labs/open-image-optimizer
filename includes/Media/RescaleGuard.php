<?php
/**
 * Keeping other plugins' "replace the original" filters out of the plugin's own metadata saves.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Some plugins filter every `wp_update_attachment_metadata` call to move an
 * image's `-scaled` file over its original. That is meant for new uploads,
 * which they have already handled by the time the plugin saves metadata.
 * Their integrations name the filters (`open_optimizer_rescale_filters`), and
 * they are removed while the plugin saves (file sizes after a job or restore,
 * missing sizes in a bulk run) and put back at the same priority afterwards.
 */
final class RescaleGuard {

	private const HOOK = 'wp_update_attachment_metadata';

	/**
	 * Runs a change with the filters removed.
	 *
	 * @template T
	 * @param callable(): T $change The change.
	 * @return T The change's result.
	 */
	public static function during( callable $change ) {
		/**
		 * Filters which `wp_update_attachment_metadata` callbacks are left out
		 * of the plugin's own metadata saves.
		 *
		 * @param array<int, array{string, string}> $filters Class and method of each callback.
		 */
		$removed = self::found( (array) apply_filters( 'open_optimizer_rescale_filters', array() ) );
		foreach ( $removed as $filter ) {
			remove_filter( self::HOOK, $filter['function'], $filter['priority'] );
		}
		try {
			return $change();
		} finally {
			foreach ( $removed as $filter ) {
				add_filter( self::HOOK, $filter['function'], $filter['priority'], $filter['accepted_args'] );
			}
		}
	}

	/**
	 * Whether any of the given callbacks is hooked.
	 *
	 * @param array<int, array{string, string}> $callbacks Class and method of each.
	 */
	public static function hooked( array $callbacks ): bool {
		return (bool) self::found( $callbacks );
	}

	/**
	 * Which of the given callbacks are hooked, and how.
	 *
	 * @param array<mixed> $wanted Class and method of each.
	 * @return array<int, array{function: callable, priority: int, accepted_args: int}>
	 */
	private static function found( array $wanted ): array {
		global $wp_filter;
		$hook = $wp_filter[ self::HOOK ] ?? null;
		if ( ! $hook instanceof \WP_Hook ) {
			return array();
		}
		$found = array();
		foreach ( $hook->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( self::matches( $callback['function'], $wanted ) ) {
					$found[] = array(
						'function'      => $callback['function'],
						'priority'      => (int) $priority,
						'accepted_args' => (int) $callback['accepted_args'],
					);
				}
			}
		}
		return $found;
	}

	/**
	 * Whether a callback is one of those given. Their classes belong to other
	 * plugins and may not exist.
	 *
	 * @param mixed        $callback Hooked callback.
	 * @param array<mixed> $wanted   Class and method of each.
	 */
	private static function matches( $callback, array $wanted ): bool {
		if ( is_string( $callback ) ) {
			// A static method can also be hooked as 'Class::method'.
			$callback = explode( '::', $callback );
		}
		if ( ! is_array( $callback ) || ! isset( $callback[0], $callback[1] ) ) {
			return false;
		}
		$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : $callback[0];
		return in_array( array( $class, $callback[1] ), $wanted, true );
	}
}
