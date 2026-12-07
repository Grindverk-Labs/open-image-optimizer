/**
 * Shared localized number formatting for admin screens.
 */

const units = [
	[ 1024 * 1024, 'megabyte' ],
	[ 1024, 'kilobyte' ],
];

/**
 * @param {number} bytes
 * @return {string} Localized size, e.g. "1.2 MB".
 */
export function formatBytes( bytes ) {
	// Below 1 kB, still show kilobytes ("0.5 kB"), not "512 byte".
	const [ divisor, unit ] =
		units.find( ( [ d ] ) => bytes >= d ) || units[ 1 ];
	return new Intl.NumberFormat( undefined, {
		style: 'unit',
		unit,
		maximumFractionDigits: 1,
	} ).format( bytes / divisor );
}

/**
 * @param {number} part
 * @param {number} whole
 * @return {string} Localized percentage, e.g. "42%".
 */
export const formatPercent = ( part, whole ) =>
	new Intl.NumberFormat( undefined, {
		style: 'percent',
		maximumFractionDigits: 0,
	} ).format( whole ? part / whole : 0 );
