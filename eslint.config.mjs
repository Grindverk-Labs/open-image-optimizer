import wordpress from '@wordpress/scripts/config/eslint.config.cjs';

export default [
	...wordpress,
	{
		// Binary container and metadata code reads and writes bit fields.
		files: [ 'src/formats/**', 'src/metadata/**', 'tests/js/**' ],
		rules: { 'no-bitwise': 'off' },
	},
	{
		// Test harnesses report results to the terminal.
		files: [ 'tests/e2e/**' ],
		rules: { 'no-console': 'off' },
	},
];
