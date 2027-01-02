/**
 * Two builds:
 * - admin: React screens, extending the @wordpress/scripts defaults.
 * - worker: the codec Web Worker, built for a worker global scope with all
 *   codec glue inlined into one file. WASM binaries are copied to
 *   build/codecs/ and compiled at runtime from the plugin URL.
 */
const path = require( 'path' );
const CopyPlugin = require( 'copy-webpack-plugin' );
const dsTokenFallbacks =
	require( '@wordpress/theme-build-tools/postcss-plugins/postcss-ds-token-fallbacks' ).default;
const defaultConfig = require( '@wordpress/scripts/config/webpack.config.js' );

// Logical codec file name → npm path, or path from src/codecs/. Shared with
// the Node test loader.
const codecWasm = require( './src/codecs/manifest.json' );

// The codec glue references its .wasm via new URL( ..., import.meta.url ).
// We always pass a precompiled module, so don't let webpack emit copies.
const codecGlueRule = {
	test: /\.m?js$/,
	include: [
		path.dirname( require.resolve( '@jsquash/jpeg/package.json' ) ),
		path.dirname( require.resolve( '@jsquash/webp/package.json' ) ),
		path.dirname( require.resolve( '@jsquash/oxipng/package.json' ) ),
		path.dirname( require.resolve( '@jsquash/png/package.json' ) ),
		path.dirname(
			require.resolve( 'libimagequant-wasm/wasm/libimagequant_wasm.js' )
		),
	],
	parser: { url: false },
};

// Inject build-time fallbacks into bare var(--wpds-*) references so styles
// degrade cleanly on WordPress 6.6–7.0 where wp-theme tokens are absent.
const withTokenFallbacks = ( rules ) =>
	rules.map( ( rule ) => {
		if ( ! Array.isArray( rule.use ) ) {
			return rule;
		}
		return {
			...rule,
			use: rule.use.map( ( loader ) => {
				const plugins = loader?.options?.postcssOptions?.plugins;
				if ( ! Array.isArray( plugins ) ) {
					return loader;
				}
				return {
					...loader,
					options: {
						...loader.options,
						postcssOptions: {
							...loader.options.postcssOptions,
							plugins: [ dsTokenFallbacks(), ...plugins ],
						},
					},
				};
			} ),
		};
	} );

const admin = {
	...defaultConfig,
	module: {
		...defaultConfig.module,
		rules: withTokenFallbacks( defaultConfig.module.rules ),
	},
	entry: {
		setup: './src/admin/setup/index.js',
		media: './src/admin/media/index.js',
		runner: './src/admin/runner/index.js',
		queue: './src/admin/queue/index.js',
		bulk: './src/admin/bulk/index.js',
		logs: './src/admin/logs/index.js',
		tools: './src/admin/tools/index.js',
	},
	output: { ...defaultConfig.output, clean: false },
};

const worker = {
	mode: defaultConfig.mode,
	devtool: defaultConfig.devtool,
	target: 'webworker',
	entry: { 'optimize-worker': './src/worker/optimize.worker.js' },
	output: {
		path: path.resolve( __dirname, 'build' ),
		filename: '[name].js',
		clean: false,
	},
	module: {
		parser: { javascript: { dynamicImportMode: 'eager' } },
		rules: [ codecGlueRule ],
	},
	resolve: { fallback: { fs: false, path: false, crypto: false } },
	plugins: [
		new CopyPlugin( {
			patterns: Object.entries( codecWasm ).map( ( [ to, from ] ) => ( {
				from: require.resolve( from, {
					paths: [ path.resolve( __dirname, 'src/codecs' ) ],
				} ),
				to: `codecs/${ to }`,
			} ) ),
		} ),
	],
	performance: { hints: false },
};

module.exports = [ admin, worker ];
