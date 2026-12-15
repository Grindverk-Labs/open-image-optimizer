/**
 * Optimizes one image file: inspect → limits → encode → metadata →
 * verify → never-larger check. Pure apart from the codecs it is given, so
 * it runs the same in the worker and in Node tests.
 *
 * With `targets`, it also makes a copy of a JPEG or PNG in each target
 * format (WebP) from the same decoded pixels, verified the same way, and
 * kept only if smaller than the file that would be served without it.
 *
 * With `copiesOnly` (a bulk run making the copies an optimized file is
 * missing), it makes only the copies, from the source it is given (the
 * original copy, when kept), each kept only if smaller than the file now
 * served (`servedBytes`); the outcome is then 'skipped', 'copies-only'.
 */
import { CodecError } from '../codecs';
import { inspect } from '../formats/inspect';
import { carryMetadata, orientationOf } from '../metadata';

/** WebP's largest width or height. */
const WEBP_MAX_SIDE = 16383;

const DEFAULT_OPTIONS = {
	quality: { jpeg: 82, webp: 80, png_lossy: 80 },
	pngLossy: false,
	metadata: { mode: 'keep-list', keepIcc: true, embedded: [] },
	limits: { maxBytes: 25 * 1024 * 1024, maxMegapixels: 24 },
	targets: [],
	copiesOnly: false,
	servedBytes: 0,
};

/**
 * @param {Object} options Partial options.
 * @return {Object} Options merged over defaults.
 */
function withDefaults( options = {} ) {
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
 * @property {Object<string, CopyResult>}     [copies]    Per target format, when `targets` were asked for
 *                                                        and the source can have copies (JPEG, PNG).
 */

/**
 * @typedef {Object} CopyResult
 * @property {'optimized'|'skipped'|'failed'} outcome     'optimized': `output` is the copy to keep.
 * @property {string}                         [reason]    Why it was skipped or failed.
 * @property {string}                         [detail]    Human-readable detail for logs.
 * @property {Uint8Array}                     [output]    The copy (outcome 'optimized').
 * @property {string}                         mime        The copy's MIME type.
 * @property {number}                         outputBytes Copy size (0 when none).
 * @property {number}                         elapsedMs   Encoding time.
 * @property {Object}                         metadata    { kept, dropped, unretainable }.
 * @property {Encoding}                       [encoding]  How the copy was encoded (once encoded).
 * @property {string[]}                       notes       Extra log notes.
 */

/**
 * @typedef {Object} Encoding
 * @property {string}      mime    Output MIME type.
 * @property {boolean}     lossy   Whether pixels were changed.
 * @property {number|null} quality Encoder quality when lossy, else null.
 */

/**
 * Builds the `finish( outcome, reason, detail )` helper shared by `optimize()`
 * and `makeCopy()`.
 *
 * @param {Object}       target  Result object to mutate.
 * @param {number}       started Start timestamp.
 * @param {() => number} now     Clock in milliseconds.
 * @return {(outcome: string, reason?: string, detail?: string) => Object} Finisher.
 */
function makeFinisher( target, started, now ) {
	return ( outcome, reason, detail ) => {
		Object.assign( target, { outcome, elapsedMs: now() - started } );
		if ( reason ) {
			target.reason = reason;
		}
		if ( detail ) {
			target.detail = detail;
		}
		return target;
	};
}

/**
 * Carries metadata into the encoded output and verifies that the result's
 * header matches the expected format and pixel dimensions.
 *
 * @param {Object}     info           inspect() result for the source.
 * @param {Uint8Array} encoded        Encoded bytes.
 * @param {Object}     metadataOpts   Metadata options.
 * @param {string}     expectedFormat Expected output format.
 * @param {string}     [copyTarget]   Target format when retargeting a copy.
 * @return {Promise<Object>} `{ ok, bytes?, report?, reason?, detail? }`.
 */
async function carryAndVerify(
	info,
	encoded,
	metadataOpts,
	expectedFormat,
	copyTarget
) {
	let carried;
	try {
		carried = await carryMetadata(
			info,
			encoded,
			metadataOpts,
			copyTarget
		);
	} catch ( error ) {
		return { ok: false, reason: 'metadata-failed', detail: error.message };
	}
	const { bytes, report } = carried;

	// The output must be the same format and size, by its own header.
	let check;
	try {
		check = inspect( bytes );
	} catch ( error ) {
		return {
			ok: false,
			report,
			reason: 'verify-failed',
			detail: error.message,
		};
	}
	if (
		check.format !== expectedFormat ||
		check.width !== info.width ||
		check.height !== info.height
	) {
		return {
			ok: false,
			report,
			reason: 'verify-failed',
			detail: `expected ${ expectedFormat } ${ info.width }×${ info.height }, got ${ check.format } ${ check.width }×${ check.height }`,
		};
	}
	return { ok: true, bytes, report };
}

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
	const finish = makeFinisher( result, started, now );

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

	const targets = copyTargets( info, opts.targets );
	// Decoded once, for the optimized file (JPEG) and every copy.
	let pixels = null;
	const decoded = async () =>
		( pixels ??= await codecs.decode( source, info.format ) );

	if ( opts.copiesOnly ) {
		result.copies = {};
		const served = opts.servedBytes > 0 ? opts.servedBytes : source.length;
		for ( const target of targets ) {
			result.copies[ target ] = await makeCopy(
				target,
				{ info, served, decoded, opts, codecs },
				now
			);
		}
		return finish( 'skipped', 'copies-only' );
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
				pixels: targets.length ? await decoded() : undefined,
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

	const verified = await carryAndVerify(
		info,
		encoded,
		opts.metadata,
		info.format
	);
	if ( verified.report ) {
		result.metadata = verified.report;
	}
	if ( ! verified.ok ) {
		return finish( 'failed', verified.reason, verified.detail );
	}
	const { bytes } = verified;

	result.outputBytes = bytes.length;
	const smaller = bytes.length < source.length;

	// A copy replaces the file that would be served without it.
	if ( targets.length ) {
		result.copies = {};
		const served = smaller ? bytes.length : source.length;
		for ( const target of targets ) {
			result.copies[ target ] = await makeCopy(
				target,
				{ info, served, decoded, opts, codecs },
				now
			);
		}
	}

	if ( ! smaller ) {
		return finish(
			'skipped',
			'not-smaller',
			`${ bytes.length } ≥ ${ source.length } bytes`
		);
	}
	result.output = bytes;
	return finish( 'optimized' );
}

/**
 * @param {Object}   info    inspect() result.
 * @param {string[]} targets Requested formats.
 * @return {string[]} The formats this file gets copies in: JPEG and PNG
 *                    only, never its own format.
 */
function copyTargets( info, targets = [] ) {
	if ( info.format !== 'jpeg' && info.format !== 'png' ) {
		return [];
	}
	return [ ...new Set( targets ) ].filter( ( t ) => t === 'webp' );
}

/**
 * @param {string}                   target          Format of the copy ('webp').
 * @param {Object}                   context
 * @param {Object}                   context.info    inspect() result for the source.
 * @param {number}                   context.served  Bytes of the file served without the copy.
 * @param {() => Promise<ImageData>} context.decoded Returns the decoded source.
 * @param {Object}                   context.opts    Options with defaults.
 * @param {Object}                   context.codecs  From createCodecs().
 * @param {() => number}             now             Clock in milliseconds.
 * @return {Promise<CopyResult>} The copy, or why there is none.
 */
async function makeCopy(
	target,
	{ info, served, decoded, opts, codecs },
	now
) {
	const started = now();
	const copy = {
		outcome: 'optimized',
		mime: 'image/webp',
		outputBytes: 0,
		elapsedMs: 0,
		metadata: { kept: [], dropped: [], unretainable: [] },
		notes: [],
	};
	const finish = makeFinisher( copy, started, now );

	// The JPEG keeps its HDR; a WebP copy would be SDR only.
	if ( info.gainMap ) {
		return finish( 'skipped', 'gain-map' );
	}
	// WordPress rotates uploads; a file still carrying a rotation is left
	// to the browser's handling of the original format.
	const orientation = orientationOf( info );
	if ( orientation !== 1 ) {
		return finish(
			'skipped',
			'orientation',
			`EXIF orientation ${ orientation }`
		);
	}
	if ( Math.max( info.width, info.height ) > WEBP_MAX_SIDE ) {
		return finish(
			'skipped',
			'too-large-for-webp',
			`${ info.width }×${ info.height } exceeds ${ WEBP_MAX_SIDE } px`
		);
	}

	// PNG copies are lossless unless the run is lossy (as for PNG itself).
	const lossless = info.format === 'png' && ! opts.pngLossy;
	const quality = lossless ? null : opts.quality.webp;
	let encoded;
	try {
		encoded = await codecs.encodeWebp( await decoded(), {
			quality: opts.quality.webp,
			lossless,
		} );
	} catch ( error ) {
		return finish(
			'failed',
			error instanceof CodecError ? error.reason : 'encode-failed',
			error.message
		);
	}
	copy.encoding = { mime: copy.mime, lossy: ! lossless, quality };
	if ( info.format === 'png' && info.container.ihdr.bitDepth === 16 ) {
		copy.notes.push( '16-bit PNG stored at 8 bits per channel' );
	}

	const verified = await carryAndVerify(
		info,
		encoded,
		opts.metadata,
		target,
		target
	);
	if ( verified.report ) {
		copy.metadata = verified.report;
	}
	if ( ! verified.ok ) {
		return finish( 'failed', verified.reason, verified.detail );
	}
	const { bytes } = verified;

	copy.outputBytes = bytes.length;
	if ( bytes.length >= served ) {
		return finish(
			'skipped',
			'not-smaller',
			`${ bytes.length } ≥ ${ served } bytes`
		);
	}
	copy.output = bytes;
	return finish( 'optimized' );
}
