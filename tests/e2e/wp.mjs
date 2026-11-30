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
 * Whether the site under test runs at least a WordPress version (the
 * compat sites run older ones).
 *
 * @param {string} version E.g. '6.8'.
 * @return {boolean} At least that version.
 */
export function wpAtLeast( version ) {
	return (
		wp(
			'eval',
			`echo version_compare( get_bloginfo( 'version' ), '${ version }', '>=' ) ? 1 : 0;`
		) === '1'
	);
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

/**
 * Short-lived auth cookies for a user, minted with wp-cli so no password is
 * needed. They cover both http and https.
 *
 * @param {number|string} userId User ID.
 * @return {Object[]} Playwright cookies.
 */
export function authCookies( userId ) {
	return wpJson(
		`$user = get_userdata( ${ Number( userId ) } );
		$exp  = time() + 2 * HOUR_IN_SECONDS;
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$make = fn( $name, $scheme, $path, $secure ) => array( 'name' => $name, 'value' => wp_generate_auth_cookie( $user->ID, $exp, $scheme ), 'domain' => $host, 'path' => $path, 'expires' => $exp, 'httpOnly' => true, 'secure' => $secure, 'sameSite' => 'Lax' );
		echo wp_json_encode( array(
			$make( AUTH_COOKIE, 'auth', ADMIN_COOKIE_PATH, false ),
			$make( AUTH_COOKIE, 'auth', PLUGINS_COOKIE_PATH, false ),
			$make( SECURE_AUTH_COOKIE, 'secure_auth', ADMIN_COOKIE_PATH, true ),
			$make( SECURE_AUTH_COOKIE, 'secure_auth', PLUGINS_COOKIE_PATH, true ),
			$make( LOGGED_IN_COOKIE, 'logged_in', COOKIEPATH, false ),
		) );`
	);
}
