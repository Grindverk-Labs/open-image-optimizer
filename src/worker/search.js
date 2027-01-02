/**
 * Finds the lowest encoder quality at which a file still reaches its target
 * score, and returns the file made with it.
 *
 * The first guess comes from another size of the same image when one was
 * just done, as sizes of one image behave alike. Without one, a large image
 * first tries one quality on sample areas only. Every further try is a real encode, scored on the same areas cut from the result: an
 * encoder treats a cut-out differently from the whole picture, WebP most.
 */
import { CodecError } from '../codecs';
import { typicalQuality } from './levels';
import { sample } from './sample';

/**
 * Encoder qualities the search stays between. Under 20, smooth skies get bands
 * that the score hardly notices, and files hardly shrink.
 */
const MIN_QUALITY = 20;
const MAX_QUALITY = 92;

/** How far from the target a score may be, in points. */
const TOLERANCE = 2.5;

/** Real encodes at most. Nearly every file needs one or two. */
const MAX_ENCODES = 5;

/** Sample areas miss the worst spots, so they score this much too high. */
const SAMPLE_BIAS = 1;

const clamp = ( quality ) =>
	Math.round( Math.max( MIN_QUALITY, Math.min( MAX_QUALITY, quality ) ) );

/**
 * The next quality to try: between the closest tries on both sides of the
 * target, or else as far from the closest one as is usual for the format.
 *
 * @param {{ quality: number, score: number }[]} tries  At least one.
 * @param {number}                               target
 * @param {'jpeg'|'webp'}                        format
 * @return {number} Quality.
 */
export function nextQuality( tries, target, format ) {
	const below = tries
		.filter( ( t ) => t.score < target )
		.sort( ( a, b ) => b.quality - a.quality )[ 0 ];
	const above = tries
		.filter( ( t ) => t.score >= target )
		.sort( ( a, b ) => a.quality - b.quality )[ 0 ];
	if ( below && above && above.quality > below.quality ) {
		const part = ( target - below.score ) / ( above.score - below.score );
		return clamp(
			below.quality + part * ( above.quality - below.quality )
		);
	}
	const from = above ?? below;
	return clamp(
		from.quality +
			typicalQuality( format, target ) -
			typicalQuality( format, from.score )
	);
}

/**
 * @param {ImageData} pixels
 * @return {boolean} Whether any pixel lets the background through.
 */
function hasAlpha( { data } ) {
	for ( let i = 3; i < data.length; i += 4 ) {
		if ( data[ i ] < 255 ) {
			return true;
		}
	}
	return false;
}

/**
 * @typedef {(pixels: ImageData, quality: number) => Promise<Uint8Array>} Encode
 */

/**
 * @typedef {Object} Found
 * @property {Uint8Array}  bytes   The encoded file.
 * @property {number}      quality The quality it was made with.
 * @property {number|null} score   Its score, or null when scoring failed.
 * @property {string}      [error] Why scoring failed.
 */

/**
 * Prepares the search for one image, to share between its formats.
 *
 * @param {ImageData} pixels
 * @param {Object}    codecs  From createCodecs().
 * @param {Object}    [hints] Per format, the { quality, score } found for another size of this image.
 * @return {(format: 'jpeg'|'webp', target: number, encode: Encode, limit?: number) => Promise<Found>}
 *         Search. `encode( pixels, quality )` returns the file's bytes. A file
 *         of `limit` bytes or more is useless, so the search stops once no
 *         smaller one can reach the target.
 */
export function createSearch( pixels, codecs, hints = {} ) {
	const areas = sample( pixels );
	const whole = areas === pixels;
	let scorer;
	const score = async ( bytes, format, cut ) => {
		scorer ??= codecs.scorer( areas, hasAlpha( areas ) );
		const copy = await codecs.decode( bytes, format );
		return (
			( await scorer )( cut ? sample( copy ) : copy ) -
			( whole ? 0 : SAMPLE_BIAS )
		);
	};

	return async ( format, target, encode, limit = Infinity ) => {
		const tries = [];
		let quality = clamp( typicalQuality( format, target ) );
		try {
			const hint = hints[ format ];
			if ( typeof hint?.score === 'number' ) {
				quality = nextQuality( [ hint ], target, format );
			} else if ( ! whole ) {
				const bytes = await encode( areas, quality );
				const first = {
					quality,
					score: await score( bytes, format, false ),
				};
				quality = nextQuality( [ first ], target, format );
			}
			while ( tries.length < MAX_ENCODES ) {
				const bytes = await encode( pixels, quality );
				const made = { bytes, quality, score: null };
				tries.push( made );
				made.score = await score( bytes, format, true );
				const over = made.score - target;
				if (
					Math.abs( over ) <= TOLERANCE ||
					( over < 0 && bytes.length >= limit )
				) {
					break;
				}
				quality = nextQuality( tries, target, format );
				if ( tries.some( ( t ) => t.quality === quality ) ) {
					break;
				}
			}
		} catch ( error ) {
			// Without scores: what suits most images. Codec errors are the
			// caller's.
			if ( error instanceof CodecError ) {
				throw error;
			}
			quality = clamp( typicalQuality( format, target ) );
			const made = tries.find( ( t ) => t.quality === quality );
			return {
				bytes: made?.bytes ?? ( await encode( pixels, quality ) ),
				quality,
				score: null,
				error: String( error?.message || error ),
			};
		}
		const good = tries.filter( ( t ) => t.score >= target - TOLERANCE );
		return good.length
			? good.reduce( ( a, b ) => ( b.quality < a.quality ? b : a ) )
			: tries.reduce( ( a, b ) => ( b.score > a.score ? b : a ) );
	};
}
