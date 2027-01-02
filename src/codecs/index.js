/**
 * Format codecs. Each returns new bytes in the source's format with the
 * same pixel dimensions and pixel order. Metadata is handled separately.
 * decode() and encodeWebp() let the pipeline decode a file once and encode
 * it in several formats (versions in another format).
 *
 * Codecs are created with a loader that returns compiled WebAssembly
 * modules by file name (see manifest.json), so the same code runs in the
 * worker (fetching from build/codecs/) and in Node tests (reading files).
 */
import decodeJpeg, { init as initJpegDec } from '@jsquash/jpeg/decode';
import decodePng, { init as initPngDec } from '@jsquash/png/decode';
import encodeJpeg, { init as initJpegEnc } from '@jsquash/jpeg/encode';
import decodeWebp, { init as initWebpDec } from '@jsquash/webp/decode';
import encodeWebp, { init as initWebpEnc } from '@jsquash/webp/encode';
import initOxipng, {
	optimise as oxipngOptimise,
} from '@jsquash/oxipng/codec/pkg/squoosh_oxipng.js';
import initQuant, {
	ImageQuantizer,
} from 'libimagequant-wasm/wasm/libimagequant_wasm.js';
import { simd } from 'wasm-feature-detect';

import { createScorer } from './ssimulacra2';

/** MozJPEG color spaces (`MozJpegColorSpace` in the jsquash JPEG package). */
const JPEG_GRAYSCALE = 1;
const JPEG_YCBCR = 3;

/**
 * A codec stage failed. `reason` is a pipeline outcome reason.
 */
export class CodecError extends Error {
	constructor( reason, cause ) {
		super( `${ reason }: ${ cause?.message || cause }` );
		this.name = 'CodecError';
		this.reason = reason;
	}
}

/**
 * @template T
 * @param {string}           reason
 * @param {() => Promise<T>} step
 * @return {Promise<T>} The step's result; failures become CodecError.
 */
async function stage( reason, step ) {
	try {
		return await step();
	} catch ( error ) {
		throw new CodecError( reason, error );
	}
}

/**
 * @typedef {(source: Uint8Array, options: Object) => Promise<Uint8Array>} Codec
 */

/**
 * @param {(file: string) => Promise<WebAssembly.Module>} load
 * @return {{ jpeg: Codec, webp: Codec, png: Codec, decode: (source: Uint8Array, format: string) => Promise<ImageData>, encodeWebp: (pixels: ImageData, options: Object) => Promise<Uint8Array>, scorer: (original: ImageData, alpha: boolean) => Promise<(copy: ImageData) => number> }} Codec functions.
 */
export function createCodecs( load ) {
	const ready = new Map();
	const once = ( name, setup ) => {
		if ( ! ready.has( name ) ) {
			const pending = setup();
			pending.catch( () => ready.delete( name ) );
			ready.set( name, pending );
		}
		return ready.get( name );
	};

	const jpegReady = () =>
		once( 'jpeg', async () => {
			await initJpegDec( await load( 'mozjpeg_dec.wasm' ) );
			await initJpegEnc( await load( 'mozjpeg_enc.wasm' ) );
		} );
	const webpReady = () =>
		once( 'webp', async () => {
			await initWebpDec( await load( 'webp_dec.wasm' ) );
			const encoder = ( await simd() )
				? 'webp_enc_simd.wasm'
				: 'webp_enc.wasm';
			await initWebpEnc( await load( encoder ) );
		} );

	const codecs = {
		/**
		 * Prepares an original to score copies against. Needs WebAssembly
		 * SIMD: without it, this fails.
		 *
		 * @param {ImageData} original
		 * @param {boolean}   alpha    Whether transparency counts.
		 * @return {Promise<(copy: ImageData) => number>} Scores a copy: 100 is identical.
		 */
		async scorer( original, alpha ) {
			return createScorer(
				await load( 'ssimulacra2.wasm' ),
				original,
				alpha
			);
		},

		/**
		 * Decodes to 8-bit RGBA in stored pixel order.
		 *
		 * @param {Uint8Array}          source
		 * @param {'jpeg'|'png'|'webp'} format
		 * @return {Promise<ImageData>} Pixels.
		 */
		async decode( source, format ) {
			if ( format === 'jpeg' ) {
				await jpegReady();
				// preserveOrientation: false keeps the stored pixel order;
				// the Orientation tag is carried over by the metadata pass.
				return stage( 'decode-failed', () =>
					decodeJpeg( source.slice().buffer, {
						preserveOrientation: false,
					} )
				);
			}
			if ( format === 'png' ) {
				await once( 'png', async () =>
					initPngDec( await load( 'squoosh_png_bg.wasm' ) )
				);
				return stage( 'decode-failed', () =>
					decodePng( source.slice().buffer )
				);
			}
			await webpReady();
			return stage( 'decode-failed', () =>
				decodeWebp( source.slice().buffer )
			);
		},

		/**
		 * @param {ImageData}                             pixels
		 * @param {{quality: number, lossless?: boolean}} options
		 * @return {Promise<Uint8Array>} WebP.
		 */
		async encodeWebp( pixels, { quality, lossless = false } ) {
			await webpReady();
			// Lossless: quality is effort. Unlike re-encoding a lossless
			// WebP, RGB under fully transparent pixels may change (not
			// `exact`): invisible, and smaller.
			const options = lossless
				? { lossless: 1, quality: 100, method: 4 }
				: { quality };
			const out = await stage( 'encode-failed', () =>
				encodeWebp( pixels, options )
			);
			return new Uint8Array( out );
		},

		/**
		 * @param {Uint8Array}                                                 source
		 * @param {{quality: number, grayscale?: boolean, pixels?: ImageData}} options
		 *                                                                             `pixels`: the source already decoded by decode().
		 * @return {Promise<Uint8Array>} Re-encoded JPEG.
		 */
		async jpeg( source, { quality, grayscale = false, pixels } ) {
			if ( ! pixels ) {
				pixels = await codecs.decode( source, 'jpeg' );
			}
			const out = await stage( 'encode-failed', () =>
				encodeJpeg( pixels, {
					quality,
					color_space: grayscale ? JPEG_GRAYSCALE : JPEG_YCBCR,
				} )
			);
			return new Uint8Array( out );
		},

		/**
		 * @param {Uint8Array}                            source
		 * @param {{quality: number, lossless?: boolean}} options
		 * @return {Promise<Uint8Array>} Re-encoded WebP.
		 */
		async webp( source, { quality, lossless = false } ) {
			const pixels = await codecs.decode( source, 'webp' );
			// Lossless sources stay lossless; `exact` keeps RGB under
			// transparent pixels, and quality is effort in lossless mode.
			const options = lossless
				? { lossless: 1, exact: 1, quality: 100, method: 4 }
				: { quality };
			const out = await stage( 'encode-failed', () =>
				encodeWebp( pixels, options )
			);
			return new Uint8Array( out );
		},

		/**
		 * Lossless by default. Lossy mode quantizes to a palette first,
		 * then runs the lossless optimizer over the result.
		 *
		 * @param {Uint8Array}                          source
		 * @param {{lossy?: boolean, quality?: number}} options
		 * @return {Promise<Uint8Array>} Optimized PNG.
		 */
		async png( source, { lossy = false, quality = 80 } ) {
			// This older wasm-bindgen glue takes the module directly.
			await once( 'oxipng', async () =>
				initOxipng( await load( 'squoosh_oxipng_bg.wasm' ) )
			);
			let bytes = source;
			if ( lossy ) {
				await once( 'quant', async () =>
					initQuant( {
						module_or_path: await load(
							'libimagequant_wasm_bg.wasm'
						),
					} )
				);
				bytes = await stage( 'encode-failed', () => {
					const quantizer = new ImageQuantizer();
					try {
						quantizer.setQuality( 0, quality );
						return quantizer.quantizePng( source, 1.0, 'none' )
							.pngBytes;
					} finally {
						quantizer.free();
					}
				} );
			}
			// level 2 is oxipng's default; no interlacing; optimiseAlpha off
			// keeps the colors of fully transparent pixels (lossless).
			return stage( 'encode-failed', () =>
				oxipngOptimise( bytes, 2, false, false )
			);
		},
	};
	return codecs;
}
