/**
 * Optimizes one image file: inspect → limits → encode → metadata →
 * verify → never-larger check. Pure apart from the codecs it is given, so
 * it runs the same in the worker and in Node tests.
 *
 * With `targets`, it also makes a version of a JPEG or PNG in each target
 * format (WebP) from the same decoded pixels, verified the same way, and
 * kept only if smaller than the file that would be served without it.
 *
 * With `versionsOnly` (a bulk run making the versions an optimized file is
 * missing), it makes only the versions, from the source it is given (the
 * original, when kept), each kept only if smaller than the file now
 * served (`servedBytes`); the outcome is then 'skipped', 'versions-only'.
 *
 * With a `level`, lossy JPEG and WebP get the lowest quality that still looks
 * good enough for that level (search.js), instead of a fixed `quality`.
 * `hints` may hold what was found for another size of the same image.
 */
import { CodecError } from '../codecs';
import { inspect } from '../formats/inspect';
import { carryMetadata, orientationOf } from '../metadata';
import { PNG_QUALITY, targetScore } from './levels';
import { createSearch } from './search';

/** WebP's largest width or height. */
const WEBP_MAX_SIDE = 16383;

const DEFAULT_OPTIONS = {
	level: null,
	hints: {},
	quality: { jpeg: 82, webp: 80, png_lossy: 80 },
	pngLossy: false,
	metadata: { mode: 'keep-list', keepIcc: true, embedded: [] },
	limits: { maxBytes: 25 * 1024 * 1024, maxMegapixels: 24 },
	targets: [],
	versionsOnly: false,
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
 * @property {Object<string, VersionResult>}  [versions]  Per target format, when `targets` were asked for
 *                                                        and the source can have versions (JPEG, PNG).
 */

/**
 * @typedef {Object} VersionResult
 * @property {'optimized'|'skipped'|'failed'} outcome     'optimized': `output` is the version to keep.
 * @property {string}                         [reason]    Why it was skipped or failed.
 * @property {string}                         [detail]    Human-readable detail for logs.
 * @property {Uint8Array}                     [output]    The version (outcome 'optimized').
 * @property {string}                         mime        The version's MIME type.
 * @property {number}                         outputBytes Version size (0 when none).
 * @property {number}                         elapsedMs   Encoding time.
 * @property {Object}                         metadata    { kept, dropped, unretainable }.
 * @property {Encoding}                       [encoding]  How the version was encoded (once encoded).
 * @property {string[]}                       notes       Extra log notes.
 */

/**
 * @typedef {Object} Encoding
 * @property {string}      mime    Output MIME type.
 * @property {boolean}     lossy   Whether pixels were changed.
 * @property {number|null} quality Encoder quality when lossy, else null.
 * @property {number}      [score] How much it looks like the source, 100 is identical (with a `level`).
 */

/**
 * Builds the `finish( outcome, reason, detail )` helper shared by `optimize()`
 * and `makeVersion()`.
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
 * @param {Object}     info            inspect() result for the source.
 * @param {Uint8Array} encoded         Encoded bytes.
 * @param {Object}     metadataOpts    Metadata options.
 * @param {string}     expectedFormat  Expected output format.
 * @param {string}     [versionTarget] Target format when retargeting a version.
 * @return {Promise<Object>} `{ ok, bytes?, report?, reason?, detail? }`.
 */
async function carryAndVerify(
	info,
	encoded,
	metadataOpts,
	expectedFormat,
	versionTarget
) {
	let carried;
	try {
		carried = await carryMetadata(
			info,
			encoded,
			metadataOpts,
			versionTarget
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

	const targets = versionTargets( info, opts.targets );
	// Decoded once, for the optimized file (JPEG) and every version.
	let pixels = null;
	const decoded = async () =>
		( pixels ??= await codecs.decode( source, info.format ) );
	const encodeLossy = lossyEncoder( info, decoded, opts, codecs );

	if ( opts.versionsOnly ) {
		result.versions = {};
		const served = opts.servedBytes > 0 ? opts.servedBytes : source.length;
		for ( const target of targets ) {
			result.versions[ target ] = await makeVersion(
				target,
				{ info, served, decoded, encodeLossy, opts, codecs },
				now
			);
		}
		return finish( 'skipped', 'versions-only' );
	}

	let encoded;
	let lossy = true;
	let quality = null;
	let score;
	try {
		if (
			info.format === 'jpeg' ||
			( info.format === 'webp' && ! info.lossless )
		) {
			( {
				bytes: encoded,
				quality,
				score,
			} = await encodeLossy( info.format, source.length, result.notes ) );
		} else if ( info.format === 'webp' ) {
			lossy = false;
			encoded = await codecs.webp( source, { lossless: true } );
			result.notes.push( 'lossless WebP kept lossless' );
		} else {
			lossy = opts.pngLossy;
			quality = lossy
				? ( PNG_QUALITY[ opts.level ] ?? opts.quality.png_lossy )
				: null;
			encoded = await codecs.png( source, {
				lossy,
				...( lossy && { quality } ),
			} );
		}
	} catch ( error ) {
		return finish(
			'failed',
			error instanceof CodecError ? error.reason : 'encode-failed',
			error.message
		);
	}

	result.encoding = { mime: info.mime, lossy, quality, ...scored( score ) };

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

	// A version replaces the file that would be served without it.
	if ( targets.length ) {
		result.versions = {};
		const served = smaller ? bytes.length : source.length;
		for ( const target of targets ) {
			result.versions[ target ] = await makeVersion(
				target,
				{ info, served, decoded, encodeLossy, opts, codecs },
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
 * @param {number|null|undefined} score
 * @return {{ score?: number }} The score to one decimal, when there is one.
 */
const scored = ( score ) =>
	typeof score === 'number' ? { score: Math.round( score * 10 ) / 10 } : {};

/**
 * @param {Object}                   info    inspect() result.
 * @param {() => Promise<ImageData>} decoded Returns the decoded source.
 * @param {Object}                   opts    Options with defaults.
 * @param {Object}                   codecs  From createCodecs().
 * @return {(format: 'jpeg'|'webp', limit: number, notes: string[]) => Promise<{ bytes: Uint8Array, quality: number, score?: number|null }>}
 *         Encodes the source at the quality its level needs, or at the fixed one. `limit`: bytes it must stay under to be used.
 */
function lossyEncoder( info, decoded, opts, codecs ) {
	const encode = {
		jpeg: ( pixels, quality ) =>
			codecs.jpeg( null, { quality, grayscale: info.grayscale, pixels } ),
		webp: ( pixels, quality ) => codecs.encodeWebp( pixels, { quality } ),
	};
	let search;
	return async ( format, limit, notes ) => {
		const pixels = await decoded();
		if ( ! opts.level ) {
			const quality = opts.quality[ format ];
			return {
				bytes: await encode[ format ]( pixels, quality ),
				quality,
			};
		}
		search ??= createSearch( pixels, codecs, opts.hints );
		const target = targetScore( opts.level, info.width, info.height );
		const found = await search( format, target, encode[ format ], limit );
		if ( found.error ) {
			notes.push( `quality not measured: ${ found.error }` );
		}
		return found;
	};
}

/**
 * @param {Object}   info    inspect() result.
 * @param {string[]} targets Requested formats.
 * @return {string[]} The formats this file gets versions in: JPEG and PNG
 *                    only, never its own format.
 */
function versionTargets( info, targets = [] ) {
	if ( info.format !== 'jpeg' && info.format !== 'png' ) {
		return [];
	}
	return [ ...new Set( targets ) ].filter( ( t ) => t === 'webp' );
}

/**
 * @param {string}                   target              Format of the version ('webp').
 * @param {Object}                   context
 * @param {Object}                   context.info        inspect() result for the source.
 * @param {number}                   context.served      Bytes of the file served without the version.
 * @param {() => Promise<ImageData>} context.decoded     Returns the decoded source.
 * @param {Object}                   context.encodeLossy From lossyEncoder().
 * @param {Object}                   context.opts        Options with defaults.
 * @param {Object}                   context.codecs      From createCodecs().
 * @param {() => number}             now                 Clock in milliseconds.
 * @return {Promise<VersionResult>} The version, or why there is none.
 */
async function makeVersion(
	target,
	{ info, served, decoded, encodeLossy, opts, codecs },
	now
) {
	const started = now();
	const version = {
		outcome: 'optimized',
		mime: 'image/webp',
		outputBytes: 0,
		elapsedMs: 0,
		metadata: { kept: [], dropped: [], unretainable: [] },
		notes: [],
	};
	const finish = makeFinisher( version, started, now );

	// The JPEG keeps its HDR; a WebP version would be SDR only.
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

	// PNG versions are lossless unless the run is lossy (as for PNG itself).
	const lossless = info.format === 'png' && ! opts.pngLossy;
	let encoded;
	let quality = null;
	let score;
	try {
		if ( lossless ) {
			encoded = await codecs.encodeWebp( await decoded(), { lossless } );
		} else {
			( {
				bytes: encoded,
				quality,
				score,
			} = await encodeLossy( 'webp', served, version.notes ) );
		}
	} catch ( error ) {
		return finish(
			'failed',
			error instanceof CodecError ? error.reason : 'encode-failed',
			error.message
		);
	}
	version.encoding = {
		mime: version.mime,
		lossy: ! lossless,
		quality,
		...scored( score ),
	};
	if ( info.format === 'png' && info.container.ihdr.bitDepth === 16 ) {
		version.notes.push( '16-bit PNG stored at 8 bits per channel' );
	}

	const verified = await carryAndVerify(
		info,
		encoded,
		opts.metadata,
		target,
		target
	);
	if ( verified.report ) {
		version.metadata = verified.report;
	}
	if ( ! verified.ok ) {
		return finish( 'failed', verified.reason, verified.detail );
	}
	const { bytes } = verified;

	version.outputBytes = bytes.length;
	if ( bytes.length >= served ) {
		return finish(
			'skipped',
			'not-smaller',
			`${ bytes.length } ≥ ${ served } bytes`
		);
	}
	version.output = bytes;
	return finish( 'optimized' );
}
