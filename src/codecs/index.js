/**
 * Format codecs. Each optimizer takes the source bytes and returns new bytes
 * in the same format. Pixel dimensions and pixel order are never changed;
 * metadata handling happens in a later pass.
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

import { loadWasm } from './wasm';

const ready = new Map();

/**
 * Initializes a codec once per worker.
 *
 * @param {string}              name  Cache key.
 * @param {() => Promise<void>} setup Initializer.
 * @return {Promise<void>} Resolves when the codec is ready.
 */
function once( name, setup ) {
	if ( ! ready.has( name ) ) {
		const pending = setup();
		pending.catch( () => ready.delete( name ) );
		ready.set( name, pending );
	}
	return ready.get( name );
}

/**
 * @param {ArrayBuffer}       source
 * @param {{quality: number}} options
 * @param {string}            base    Codec directory URL.
 * @return {Promise<ArrayBuffer>} Optimized JPEG.
 */
export async function optimizeJpeg( source, { quality }, base ) {
	await once( 'jpeg', async () => {
		await initJpegDec( await loadWasm( base, 'mozjpeg_dec.wasm' ) );
		await initJpegEnc( await loadWasm( base, 'mozjpeg_enc.wasm' ) );
	} );
	// preserveOrientation: false keeps stored pixel order; the EXIF
	// Orientation tag is carried forward so display orientation is unchanged.
	const pixels = await decodeJpeg( source, { preserveOrientation: false } );
	return encodeJpeg( pixels, { quality } );
}

/**
 * @param {ArrayBuffer}       source
 * @param {{quality: number}} options
 * @param {string}            base    Codec directory URL.
 * @return {Promise<ArrayBuffer>} Optimized WebP.
 */
export async function optimizeWebp( source, { quality }, base ) {
	await once( 'webp', async () => {
		await initWebpDec( await loadWasm( base, 'webp_dec.wasm' ) );
		const encoder = ( await simd() )
			? 'webp_enc_simd.wasm'
			: 'webp_enc.wasm';
		await initWebpEnc( await loadWasm( base, encoder ) );
	} );
	const pixels = await decodeWebp( source );
	return encodeWebp( pixels, { quality } );
}

/**
 * Lossless by default. Lossy mode quantizes to a palette first, then runs the
 * lossless optimizer over the result.
 *
 * @param {ArrayBuffer}                         source
 * @param {{lossy?: boolean, quality?: number}} options
 * @param {string}                              base    Codec directory URL.
 * @return {Promise<ArrayBuffer>} Optimized PNG.
 */
export async function optimizePng(
	source,
	{ lossy = false, quality = 80 },
	base
) {
	// This older wasm-bindgen glue takes the module directly.
	await once( 'oxipng', async () =>
		initOxipng( await loadWasm( base, 'squoosh_oxipng_bg.wasm' ) )
	);
	let bytes = new Uint8Array( source );
	if ( lossy ) {
		await once( 'quant', async () =>
			initQuant( {
				module_or_path: await loadWasm(
					base,
					'libimagequant_wasm_bg.wasm'
				),
			} )
		);
		const quantizer = new ImageQuantizer();
		try {
			quantizer.setQuality( 0, quality );
			bytes = quantizer.quantizePng( bytes, 1.0, 'preserve' ).pngBytes;
		} finally {
			quantizer.free();
		}
	}
	// level 2 matches oxipng's default; interlace false; optimiseAlpha false
	// keeps fully transparent pixel colors intact (lossless).
	return oxipngOptimise( bytes, 2, false, false ).buffer;
}

export const optimizers = {
	'image/jpeg': optimizeJpeg,
	'image/webp': optimizeWebp,
	'image/png': optimizePng,
};
