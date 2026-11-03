/**
 * Format codecs. Each returns new bytes in the source's format with the
 * same pixel dimensions and pixel order. Metadata is handled separately.
 *
 * Codecs are created with a loader that returns compiled WebAssembly
 * modules by file name (see manifest.json), so the same code runs in the
 * worker (fetching from build/codecs/) and in Node tests (reading files).
 */
import decodeJpeg, { init as initJpegDec } from '@jsquash/jpeg/decode';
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
 * @return {{ jpeg: Codec, webp: Codec, png: Codec }} Codec functions.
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

	return {
		/**
		 * @param {Uint8Array}                             source
		 * @param {{quality: number, grayscale?: boolean}} options
		 * @return {Promise<Uint8Array>} Re-encoded JPEG.
		 */
		async jpeg( source, { quality, grayscale = false } ) {
			await once( 'jpeg', async () => {
				await initJpegDec( await load( 'mozjpeg_dec.wasm' ) );
				await initJpegEnc( await load( 'mozjpeg_enc.wasm' ) );
			} );
			// preserveOrientation: false keeps the stored pixel order; the
			// Orientation tag is carried over by the metadata pass.
			const pixels = await stage( 'decode-failed', () =>
				decodeJpeg( source.slice().buffer, {
					preserveOrientation: false,
				} )
			);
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
			await once( 'webp', async () => {
				await initWebpDec( await load( 'webp_dec.wasm' ) );
				const encoder = ( await simd() )
					? 'webp_enc_simd.wasm'
					: 'webp_enc.wasm';
				await initWebpEnc( await load( encoder ) );
			} );
			const pixels = await stage( 'decode-failed', () =>
				decodeWebp( source.slice().buffer )
			);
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
}
