import fs from 'node:fs';
import path from 'node:path';

import { WP_PATH, authCookies, wp } from './wp.mjs';

const RECORDER = 'open-optimizer-test-recorder.php';

/**
 * Installs the test-only hook recorder as a must-use plugin, and signs in as
 * the first administrator (see authCookies()).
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

	const cookies = authCookies(
		wp(
			'eval',
			"echo get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;"
		)
	);
	const file = path.resolve( import.meta.dirname, '.auth/admin.json' );
	fs.mkdirSync( path.dirname( file ), { recursive: true } );
	fs.writeFileSync( file, JSON.stringify( { cookies, origins: [] } ) );

	return () => fs.rmSync( path.join( muDir, RECORDER ), { force: true } );
}
