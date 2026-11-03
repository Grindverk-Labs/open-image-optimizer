import { execFileSync } from 'node:child_process';
import path from 'node:path';

export const WP_PATH =
	process.env.WP_PATH ||
	path.resolve( import.meta.dirname, '../../../../..' );

/**
 * Runs a wp-cli command against the site under test.
 *
 * @param {...string} args wp-cli arguments.
 * @return {string} Trimmed stdout.
 */
export function wp( ...args ) {
	return execFileSync( 'wp', [ `--path=${ WP_PATH }`, ...args ], {
		encoding: 'utf8',
		maxBuffer: 64 * 1024 * 1024,
	} ).trim();
}

/**
 * Runs PHP through `wp eval` and parses its JSON output.
 *
 * @param {string} php PHP code that echoes JSON.
 * @return {Object|Array|string|number|boolean|null} Decoded value.
 */
export function wpJson( php ) {
	return JSON.parse( wp( 'eval', php ) );
}
