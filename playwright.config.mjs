import { defineConfig } from '@playwright/test';

/**
 * End-to-end tests run against a real WordPress site with this plugin
 * installed. Run them from a shell where wp-cli can reach that site (for
 * Local, source the site's .envrc first).
 */
export default defineConfig( {
	testDir: 'tests/e2e',
	globalSetup: './tests/e2e/global-setup.mjs',
	workers: 1,
	use: {
		baseURL: process.env.WP_BASE_URL || 'http://oio.local',
		storageState: 'tests/e2e/.auth/admin.json',
	},
} );
