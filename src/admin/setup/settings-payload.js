/**
 * What the settings screen saves, and whether it differs from what the page
 * loaded.
 */

/**
 * The body of `POST /setup` for the settings on screen. Blank keep-list
 * lines are dropped, as saving always did.
 *
 * @param {Object} settings Settings, as the screen edits them.
 * @return {Object} Request body.
 */
export default function settingsPayload( settings ) {
	return {
		automatic: settings.automatic,
		keep_originals: settings.keep_originals,
		quality: settings.quality,
		formats: settings.formats,
		delivery: settings.delivery,
		max_size: settings.max_size,
		metadata: {
			mode: settings.metadata.mode,
			keep_icc: settings.metadata.keep_icc,
			embedded: settings.metadata.embedded.filter( Boolean ),
			attachment_meta:
				settings.metadata.attachment_meta.filter( Boolean ),
		},
		capabilities: settings.capabilities,
		log_retention: settings.log_retention,
		uninstall: settings.uninstall,
	};
}

/**
 * Whether two values are the same: objects key by key in any order, arrays
 * in order, numbers by value.
 *
 * @param {unknown} a A value.
 * @param {unknown} b Another.
 * @return {boolean} Same.
 */
function same( a, b ) {
	if ( a === b ) {
		return true;
	}
	if (
		typeof a !== 'object' ||
		typeof b !== 'object' ||
		a === null ||
		b === null ||
		Array.isArray( a ) !== Array.isArray( b )
	) {
		return false;
	}
	const keys = Object.keys( a );
	return (
		keys.length === Object.keys( b ).length &&
		keys.every(
			( key ) => Object.hasOwn( b, key ) && same( a[ key ], b[ key ] )
		)
	);
}

/**
 * Whether saving the settings on screen would change what was loaded.
 *
 * @param {Object} settings Settings on screen.
 * @param {Object} loaded   Settings the page loaded with.
 * @return {boolean} Unsaved edits.
 */
export function hasUnsavedEdits( settings, loaded ) {
	return ! same( settingsPayload( settings ), settingsPayload( loaded ) );
}
