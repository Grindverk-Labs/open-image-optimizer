<?php
/**
 * Keeping other plugins' "replace the original" filters out of the plugin's own metadata saves.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Media;

defined( 'ABSPATH' ) || exit;

/**
 * LiteSpeed Cache's "Auto Rescale Original Images" (`media-auto_rescale_ori`)
 * filters every `wp_update_attachment_metadata` call: for an image with a
 * `-scaled` file it moves that file over the original and drops
 * `original_image`. It builds both paths in the current month's folder, so
 * for an image uploaded in an earlier month the metadata points to the wrong
 * folder, and when the current month has files with the same names, another
 * image's `-scaled` file replaces that image's original and this image is
 * pointed at it.
 *
 * The filter is meant for new uploads, which it has already handled by the
 * time the plugin saves metadata. It is removed while the plugin saves
 * (file sizes after a job or restore, missing sizes in a bulk run) and put
 * back at the same priority afterwards.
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
		$removed = self::found();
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
	 * Whether any of the filters is hooked (LiteSpeed adds it only while
	 * the option is on).
	 */
	public static function active(): bool {
		return (bool) self::found();
	}

	/**
	 * The hooked filters.
	 *
	 * @return array<int, array{function: callable, priority: int, accepted_args: int}>
	 */
	private static function found(): array {
		global $wp_filter;
		$hook = $wp_filter[ self::HOOK ] ?? null;
		if ( ! $hook instanceof \WP_Hook ) {
			return array();
		}
		$found = array();
		foreach ( $hook->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( self::matches( $callback['function'] ) ) {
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
	 * Class and method of each filter left out. The classes belong to other
	 * plugins and may not exist.
	 *
	 * @return array<int, array{string, string}>
	 */
	private static function callbacks(): array {
		return array(
			array( 'LiteSpeed\Media', 'rescale_ori' ),
		);
	}

	/**
	 * Whether a callback is one of the filters.
	 *
	 * @param mixed $callback Hooked callback.
	 */
	private static function matches( $callback ): bool {
		if ( ! is_array( $callback ) || ! isset( $callback[0], $callback[1] ) || ! is_object( $callback[0] ) ) {
			return false;
		}
		foreach ( self::callbacks() as list( $class, $method ) ) {
			if ( get_class( $callback[0] ) === $class && $callback[1] === $method ) {
				return true;
			}
		}
		return false;
	}
}
