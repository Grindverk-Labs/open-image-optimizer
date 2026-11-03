/**
 * Two builds:
 * - admin: React screens, extending the @wordpress/scripts defaults.
 * - worker: the codec Web Worker, built for a worker global scope with all
 *   codec glue inlined into one file. WASM binaries are copied to
 *   build/codecs/ and compiled at runtime from the plugin URL.
 */
const path = require( 'path' );
const CopyPlugin = require( 'copy-webpack-plugin' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config.js' );

const codecWasm = {
	'mozjpeg_dec.wasm': '@jsquash/jpeg/codec/dec/mozjpeg_dec.wasm',
	'mozjpeg_enc.wasm': '@jsquash/jpeg/codec/enc/mozjpeg_enc.wasm',
	'webp_dec.wasm': '@jsquash/webp/codec/dec/webp_dec.wasm',
	'webp_enc.wasm': '@jsquash/webp/codec/enc/webp_enc.wasm',
	'webp_enc_simd.wasm': '@jsquash/webp/codec/enc/webp_enc_simd.wasm',
	'squoosh_png_bg.wasm': '@jsquash/png/codec/pkg/squoosh_png_bg.wasm',
	'squoosh_oxipng_bg.wasm': '@jsquash/oxipng/codec/pkg/squoosh_oxipng_bg.wasm',
	'libimagequant_wasm_bg.wasm':
		'libimagequant-wasm/wasm/libimagequant_wasm_bg.wasm',
};

// The codec glue references its .wasm via new URL( ..., import.meta.url ).
// We always pass a precompiled module, so don't let webpack emit copies.
const codecGlueRule = {
	test: /\.m?js$/,
	include: [
		path.dirname( require.resolve( '@jsquash/jpeg/package.json' ) ),
		path.dirname( require.resolve( '@jsquash/webp/package.json' ) ),
		path.dirname( require.resolve( '@jsquash/png/package.json' ) ),
		path.dirname( require.resolve( '@jsquash/oxipng/package.json' ) ),
		path.dirname(
			require.resolve( 'libimagequant-wasm/wasm/libimagequant_wasm.js' )
		),
	],
	parser: { url: false },
};

const admin = {
	...defaultConfig,
	entry: {
		setup: './src/admin/setup/index.js',
		spike: './src/admin/spike/index.js',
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
				from: require.resolve( from ),
				to: `codecs/${ to }`,
			} ) ),
		} ),
	],
	performance: { hints: false },
};

module.exports = [ admin, worker ];
