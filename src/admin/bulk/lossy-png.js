/**
 * The warning beside the lossy PNG choice of a bulk run.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * What a run without lossy PNG does to PNG files optimized with it.
 *
 * @param {?Object}   files    Number of such files by image ID; null when that isn't known.
 * @param {?number[]} selected The run's images, or null for all.
 * @return {string|undefined} Sentence, or undefined when there are none.
 */
export function lossyPngText( files, selected ) {
	if ( ! files ) {
		return __(
			'PNG files already optimized with lossy compression will be optimized again without it, which usually makes them bigger.',
			'open-image-optimizer'
		);
	}
	const counts = Object.entries( files )
		.filter( ( [ id ] ) => ! selected || selected.includes( Number( id ) ) )
		.map( ( [ , count ] ) => count );
	if ( ! counts.length ) {
		return undefined;
	}
	return sprintf(
		/* translators: 1: number of files, 2: number of images they belong to. */
		__(
			'PNG files already optimized with lossy compression will be optimized again without it, which usually makes them bigger. Files: %1$d, in images: %2$d.',
			'open-image-optimizer'
		),
		counts.reduce( ( sum, count ) => sum + count, 0 ),
		counts.length
	);
}
