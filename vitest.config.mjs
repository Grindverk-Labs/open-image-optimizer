import { defineConfig } from 'vitest/config';

export default defineConfig( {
	test: {
		include: [ 'tests/js/**/*.test.js' ],
		// Real codec runs on 1600×900 fixtures take several seconds.
		testTimeout: 60000,
	},
} );
