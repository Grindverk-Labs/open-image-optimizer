import fs from 'node:fs';
import path from 'node:path';

import { startSiteProxy } from './site-proxy.mjs';
import { WP_PATH, authCookies, wp } from './wp.mjs';

const RECORDER = 'open-optimizer-test-recorder.php';

/**
 * Installs the test-only hook recorder as a must-use plugin, signs in as
 * the first administrator (see authCookies()), and starts the proxy the
 * Firefox and WebKit projects reach the site through, when they run.
 *
 * @param {import('@playwright/test').FullConfig} config Playwright config.
 * @return {Promise<() => Promise<void>>} Teardown that removes the recorder and stops the proxy.
 */
export default async function globalSetup( config ) {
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

	// Only Firefox and WebKit go through it (OO_BROWSERS=all).
	const stopProxy = config.projects.some( ( p ) => p.name !== 'chromium' )
		? await startSiteProxy( config.projects[ 0 ].use.baseURL )
		: async () => {};

	return async () => {
		fs.rmSync( path.join( muDir, RECORDER ), { force: true } );
		await stopProxy();
	};
}
