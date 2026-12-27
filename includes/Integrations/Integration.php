<?php
/**
 * What a class for another plugin has to do.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Everything this plugin knows about one other plugin: its hooks, class
 * names, constants and settings. The rest of the code never names another
 * plugin; it fires or filters its own `open_optimizer_*` hooks, and
 * integrations answer them.
 *
 * Rules for register():
 * - Only add hooks. The other plugin may load later or not at all, so its
 *   classes, functions and constants are looked up inside the callbacks.
 * - Callbacks do nothing when the other plugin is missing or has changed: a
 *   lost integration may cost a feature, never a file.
 * - No state that one hook sets for another to read, unless there is no
 *   other way; then say in the class who sets and who clears it.
 */
interface Integration {

	/**
	 * Adds the integration's hooks.
	 */
	public static function register(): void;
}
