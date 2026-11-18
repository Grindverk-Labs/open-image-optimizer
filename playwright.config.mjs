import { defineConfig } from '@playwright/test';

import { PROXY_PORT } from './tests/e2e/site-proxy.mjs';

/**
 * End-to-end tests run against a real WordPress site with this plugin
 * installed. Run them from a shell where wp-cli can reach that site (for
 * Local, source the site's .envrc first).
 *
 * Every spec runs in Chromium. With OO_BROWSERS=all, Firefox and WebKit also
 * run the specs that need no opt-in data or multisite, through the site proxy
 * (tests/e2e/site-proxy.mjs).
 */
const viaProxy = {
	launchOptions: { proxy: { server: `http://127.0.0.1:${ PROXY_PORT }` } },
};
const otherBrowsers = {
	testIgnore: [ /upload-baseline\.spec/, /multisite\.spec/ ],
};

export default defineConfig( {
	testDir: 'tests/e2e',
	globalSetup: './tests/e2e/global-setup.mjs',
	workers: 1,
	use: {
		baseURL: process.env.WP_BASE_URL || 'http://oio.local',
		storageState: 'tests/e2e/.auth/admin.json',
	},
	projects: [
		{ name: 'chromium', use: { browserName: 'chromium' } },
		...( process.env.OO_BROWSERS === 'all'
			? [
					{
						name: 'firefox',
						...otherBrowsers,
						use: { browserName: 'firefox', ...viaProxy },
					},
					{
						name: 'webkit',
						...otherBrowsers,
						use: { browserName: 'webkit', ...viaProxy },
					},
				]
			: [] ),
	],
} );
