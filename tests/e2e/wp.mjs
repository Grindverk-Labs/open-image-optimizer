import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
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

const wpVersionChecks = new Map();
let cachedAdminId;

/**
 * Whether the site under test runs at least a WordPress version (the
 * compat sites run older ones).
 *
 * @param {string} version E.g. '6.8'.
 * @return {boolean} At least that version.
 */
export function wpAtLeast( version ) {
	if ( ! wpVersionChecks.has( version ) ) {
		wpVersionChecks.set(
			version,
			wp(
				'eval',
				`echo version_compare( get_bloginfo( 'version' ), '${ version }', '>=' ) ? 1 : 0;`
			) === '1'
		);
	}
	return wpVersionChecks.get( version );
}

/**
 * ID of the first administrator on the site, cached per worker.
 *
 * @return {string} User ID.
 */
export function adminId() {
	cachedAdminId ??= wp(
		'eval',
		"echo get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;"
	);
	return cachedAdminId;
}

/**
 * Imports one or more media files in a single WP-CLI call.
 *
 * @param {string[]}      paths          Absolute file paths.
 * @param {Object}        [options]
 * @param {number|string} [options.user] User ID; 0 or omitted for none.
 * @return {number[]} Attachment IDs, in the same order.
 */
export function importMedia( paths, { user = 0 } = {} ) {
	if ( ! paths.length ) {
		return [];
	}
	const out = wp(
		'media',
		'import',
		...paths,
		...( Number( user ) ? [ `--user=${ user }` ] : [] ),
		'--porcelain'
	);
	return out.split( /\s+/ ).filter( Boolean ).map( Number );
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

/**
 * Signs the first administrator in for every page the tests open from now
 * on (`storageState` in playwright.config.js).
 */
export function saveAdminSession() {
	const file = path.resolve( import.meta.dirname, '.auth/admin.json' );
	fs.mkdirSync( path.dirname( file ), { recursive: true } );
	fs.writeFileSync(
		file,
		JSON.stringify( { cookies: authCookies( adminId() ), origins: [] } )
	);
}
