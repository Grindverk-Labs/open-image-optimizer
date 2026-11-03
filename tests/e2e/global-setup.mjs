import fs from 'node:fs';
import path from 'node:path';

import { WP_PATH, wp } from './wp.mjs';

const RECORDER = 'open-optimizer-test-recorder.php';

/**
 * Installs the test-only hook recorder as a must-use plugin, and signs in as
 * the first administrator by minting short-lived auth cookies with wp-cli,
 * so no password is needed. Cookies cover both http and https.
 *
 * @return {() => void} Teardown that removes the recorder.
 */
export default function globalSetup() {
	const muDir = path.join( WP_PATH, 'wp-content/mu-plugins' );
	fs.mkdirSync( muDir, { recursive: true } );
	fs.copyFileSync(
		path.resolve( import.meta.dirname, 'mu-plugins', RECORDER ),
		path.join( muDir, RECORDER )
	);

	const cookies = JSON.parse(
		wp(
			'eval',
			`$user = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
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
		)
	);
	const file = path.resolve( import.meta.dirname, '.auth/admin.json' );
	fs.mkdirSync( path.dirname( file ), { recursive: true } );
	fs.writeFileSync( file, JSON.stringify( { cookies, origins: [] } ) );

	return () => fs.rmSync( path.join( muDir, RECORDER ), { force: true } );
}
