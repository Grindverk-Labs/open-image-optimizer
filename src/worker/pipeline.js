/**
 * Optimizes one image file: inspect → limits → encode → metadata →
 * verify → never-larger check. Pure apart from the codecs it is given, so
 * it runs the same in the worker and in Node tests.
 */
import { CodecError } from '../codecs';
import { inspect } from '../formats/inspect';
import { carryMetadata } from '../metadata';

export const DEFAULT_OPTIONS = {
	quality: { jpeg: 82, webp: 80, png_lossy: 80 },
	pngLossy: false,
	metadata: { mode: 'whitelist', keepIcc: true, embedded: [] },
	limits: { maxBytes: 25 * 1024 * 1024, maxMegapixels: 24 },
};

/**
 * @param {Object} options Partial options.
 * @return {Object} Options merged over defaults.
 */
export function withDefaults( options = {} ) {
	return {
		...DEFAULT_OPTIONS,
		...options,
		quality: { ...DEFAULT_OPTIONS.quality, ...options.quality },
		metadata: { ...DEFAULT_OPTIONS.metadata, ...options.metadata },
		limits: { ...DEFAULT_OPTIONS.limits, ...options.limits },
	};
}

/**
 * @typedef {Object} OptimizeResult
 * @property {'optimized'|'skipped'|'failed'} outcome     What happened.
 * @property {string}                         [reason]    Why it was skipped or failed.
 * @property {string}                         [detail]    Human-readable detail for logs.
 * @property {Uint8Array}                     [output]    Optimized bytes (outcome 'optimized').
 * @property {string|null}                    mime        Source MIME type, when recognized.
 * @property {number}                         width       Pixel width (0 when unknown).
 * @property {number}                         height      Pixel height (0 when unknown).
 * @property {number}                         sourceBytes Input size.
 * @property {number}                         outputBytes Output size (0 when none).
 * @property {number}                         elapsedMs   Processing time.
 * @property {Object}                         metadata    { kept, dropped, unretainable }.
 * @property {Encoding}                       [encoding]  How the output was encoded (once encoded).
 * @property {string[]}                       notes       Extra log notes.
 */

/**
 * @typedef {Object} Encoding
 * @property {string}      mime    Output MIME type.
 * @property {boolean}     lossy   Whether pixels were changed.
 * @property {number|null} quality Encoder quality when lossy, else null.
 */

/**
 * @param {Uint8Array}   source
 * @param {Object}       options Worker options (see DEFAULT_OPTIONS).
 * @param {Object}       codecs  From createCodecs().
 * @param {() => number} [now]   Clock in milliseconds.
 * @return {Promise<OptimizeResult>} Result.
 */
export async function optimize(
	source,
	options,
	codecs,
	now = () => performance.now()
) {
	const started = now();
	const opts = withDefaults( options );
	const result = {
		outcome: 'optimized',
		mime: null,
		width: 0,
		height: 0,
		sourceBytes: source.length,
		outputBytes: 0,
		elapsedMs: 0,
		metadata: { kept: [], dropped: [], unretainable: [] },
		notes: [],
	};
	const finish = ( outcome, reason, detail ) => {
		Object.assign( result, { outcome, elapsedMs: now() - started } );
		if ( reason ) {
			result.reason = reason;
		}
		if ( detail ) {
			result.detail = detail;
		}
		return result;
	};

	if ( source.length > opts.limits.maxBytes ) {
		return finish(
			'skipped',
			'too-large-bytes',
			`${ source.length } bytes exceeds ${ opts.limits.maxBytes }`
		);
	}

	let info;
	try {
		info = inspect( source );
	} catch ( error ) {
		return finish( 'failed', error.code || 'corrupt', error.message );
	}
	Object.assign( result, {
		mime: info.mime,
		width: info.width,
		height: info.height,
	} );

	if ( ! info.format ) {
		return finish( 'skipped', 'unsupported-format', info.other );
	}
	if ( info.animated ) {
		return finish( 'skipped', 'animated' );
	}
	if ( info.cmyk ) {
		return finish( 'skipped', 'cmyk' );
	}
	if ( info.megapixels > opts.limits.maxMegapixels ) {
		return finish(
			'skipped',
			'too-many-pixels',
			`${ info.megapixels.toFixed( 1 ) } MP exceeds ${ opts.limits.maxMegapixels } MP`
		);
	}

	let encoded;
	let lossy;
	let quality = null;
	try {
		if ( info.format === 'jpeg' ) {
			lossy = true;
			quality = opts.quality.jpeg;
			encoded = await codecs.jpeg( source, {
				quality: opts.quality.jpeg,
				grayscale: info.grayscale,
			} );
		} else if ( info.format === 'webp' ) {
			lossy = ! info.lossless;
			quality = lossy ? opts.quality.webp : null;
			encoded = await codecs.webp( source, {
				quality: opts.quality.webp,
				lossless: info.lossless,
			} );
			if ( info.lossless ) {
				result.notes.push( 'lossless WebP kept lossless' );
			}
		} else {
			lossy = opts.pngLossy;
			quality = lossy ? opts.quality.png_lossy : null;
			encoded = await codecs.png( source, {
				lossy: opts.pngLossy,
				quality: opts.quality.png_lossy,
			} );
		}
	} catch ( error ) {
		return finish(
			'failed',
			error instanceof CodecError ? error.reason : 'encode-failed',
			error.message
		);
	}

	result.encoding = { mime: info.mime, lossy, quality };

	let carried;
	try {
		carried = await carryMetadata( info, encoded, opts.metadata );
	} catch ( error ) {
		return finish( 'failed', 'metadata-failed', error.message );
	}
	const { bytes, report } = carried;
	result.metadata = report;

	// The output must be the same format and size, by its own header.
	let check;
	try {
		check = inspect( bytes );
	} catch ( error ) {
		return finish( 'failed', 'verify-failed', error.message );
	}
	if (
		check.format !== info.format ||
		check.width !== info.width ||
		check.height !== info.height
	) {
		return finish(
			'failed',
			'verify-failed',
			`expected ${ info.format } ${ info.width }×${ info.height }, got ${ check.format } ${ check.width }×${ check.height }`
		);
	}

	result.outputBytes = bytes.length;
	if ( bytes.length >= source.length ) {
		return finish(
			'skipped',
			'not-smaller',
			`${ bytes.length } ≥ ${ source.length } bytes`
		);
	}
	result.output = bytes;
	return finish( 'optimized' );
}
