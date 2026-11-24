/**
 * The two outcomes the deletion card offers before "Custom". Which one shows
 * isn't stored: it is the one the saved choices match.
 */

/** @return {string[]} The data a deletion can remove, in the order shown. */
export const dataNames = () => [ 'settings', 'logs', 'queue', 'records' ];

/**
 * @return {Object<string, Object>} Choices for "Keep everything" and "Leave no
 *         trace", by preset name.
 */
export const presets = () => ( {
	keep: {
		images: 'keep',
		...Object.fromEntries( dataNames().map( ( name ) => [ name, false ] ) ),
	},
	noTrace: {
		images: 'restore',
		...Object.fromEntries( dataNames().map( ( name ) => [ name, true ] ) ),
	},
} );

/**
 * @param {Object} uninstall Saved choices.
 * @return {string} The preset they match: "keep", "noTrace" or "custom".
 */
export function presetOf( uninstall ) {
	const found = Object.entries( presets() ).find( ( [ , choices ] ) =>
		Object.entries( choices ).every(
			( [ name, value ] ) => uninstall[ name ] === value
		)
	);
	return found ? found[ 0 ] : 'custom';
}
