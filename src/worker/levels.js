/**
 * What each quality level means: the SSIMULACRA2 score a file should reach.
 */

/** Target score of each level, for images up to SMALL pixels. */
export const LEVELS = { high: 80, medium: 70, low: 60 };

/**
 * A large image is usually shown smaller than its pixels, or on a dense
 * screen, so it hides more loss than a thumbnail. Its target drops by DROP
 * points each time the longest side doubles, by MAX_DROP at most, and never
 * below MIN_SCORE, where JPEG blocks show at any size
 * (notes/measurements/perceptual/findings.md).
 */
const SMALL = 768;
const DROP = 14;
const MAX_DROP = 30;
const MIN_SCORE = 40;

/**
 * @param {string} level  A key of LEVELS.
 * @param {number} width
 * @param {number} height
 * @return {number} Target score.
 */
export function targetScore( level, width, height ) {
	const doublings = Math.log2( Math.max( width, height, SMALL ) / SMALL );
	return Math.max(
		MIN_SCORE,
		LEVELS[ level ] - Math.min( MAX_DROP, DROP * doublings )
	);
}

/**
 * Lossy PNG has no search: its encoder aims for a quality by itself. These give
 * photos about the level's score; most graphics score higher.
 */
export const PNG_QUALITY = { high: 90, medium: 70, low: 55 };

/** The quality a middle photo needs, as [ score, quality ] pairs. */
const TYPICAL = {
	jpeg: [
		[ 30, 20 ],
		[ 40, 26 ],
		[ 50, 33 ],
		[ 60, 45 ],
		[ 70, 65 ],
		[ 80, 77 ],
		[ 90, 90 ],
	],
	webp: [
		[ 30, 11 ],
		[ 40, 14 ],
		[ 50, 24 ],
		[ 60, 39 ],
		[ 70, 67 ],
		[ 80, 85 ],
		[ 90, 97 ],
	],
};

/**
 * @param {'jpeg'|'webp'} format
 * @param {number}        score
 * @return {number} The quality that usually gives this score, not rounded.
 */
export function typicalQuality( format, score ) {
	const points = TYPICAL[ format ];
	let i = 1;
	while ( i < points.length - 1 && score > points[ i ][ 0 ] ) {
		i++;
	}
	const [ s0, q0 ] = points[ i - 1 ];
	const [ s1, q1 ] = points[ i ];
	return q0 + ( ( score - s0 ) * ( q1 - q0 ) ) / ( s1 - s0 );
}
