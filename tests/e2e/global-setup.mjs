import fs from 'node:fs';
import path from 'node:path';

import { wp } from './wp.mjs';

/**
 * Signs in as the first administrator by minting short-lived auth cookies
 * with wp-cli, so no password is needed.
 */
export default function globalSetup() {
	const cookies = JSON.parse(
		wp(
			'eval',
			`$user = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
			$exp  = time() + 2 * HOUR_IN_SECONDS;
			$host = wp_parse_url( home_url(), PHP_URL_HOST );
			$make = fn( $name, $scheme, $path ) => array( 'name' => $name, 'value' => wp_generate_auth_cookie( $user->ID, $exp, $scheme ), 'domain' => $host, 'path' => $path, 'expires' => $exp, 'httpOnly' => true, 'secure' => is_ssl(), 'sameSite' => 'Lax' );
			echo wp_json_encode( array(
				$make( AUTH_COOKIE, 'auth', ADMIN_COOKIE_PATH ),
				$make( AUTH_COOKIE, 'auth', PLUGINS_COOKIE_PATH ),
				$make( LOGGED_IN_COOKIE, 'logged_in', COOKIEPATH ),
			) );`
		)
	);
	const file = path.resolve( import.meta.dirname, '.auth/admin.json' );
	fs.mkdirSync( path.dirname( file ), { recursive: true } );
	fs.writeFileSync( file, JSON.stringify( { cookies, origins: [] } ) );
}
