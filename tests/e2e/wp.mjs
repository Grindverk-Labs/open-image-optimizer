import { execFileSync } from 'node:child_process';
import path from 'node:path';

const WP_PATH =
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
	} ).trim();
}
