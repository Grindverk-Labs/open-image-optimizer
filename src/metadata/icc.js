/**
 * ICC profile helpers.
 */
import { ascii, u32be } from '../formats/bytes';

/**
 * Reads the profile description ('desc' tag): v2 textDescriptionType or
 * v4 multiLocalizedUnicodeType (first record).
 *
 * @param {Uint8Array} icc
 * @return {string} Description, or '' when absent.
 */
export function iccDescription( icc ) {
	if ( icc.length < 132 ) {
		return '';
	}
	const count = u32be( icc, 128 );
	for ( let n = 0; n < count && 132 + n * 12 + 12 <= icc.length; n++ ) {
		const at = 132 + n * 12;
		if ( ascii( icc, at, 4 ) !== 'desc' ) {
			continue;
		}
		const offset = u32be( icc, at + 4 );
		const size = u32be( icc, at + 8 );
		if ( offset > icc.length || size > icc.length - offset || size < 4 ) {
			return '';
		}
		const type = ascii( icc, offset, 4 );
		if ( type === 'desc' ) {
			if ( size < 12 ) {
				return '';
			}
			const length = u32be( icc, offset + 8 );
			if ( length === 0 || length > size - 12 ) {
				return '';
			}
			return ascii( icc, offset + 12, length - 1 );
		}
		if ( type === 'mluc' && size >= 16 ) {
			const records = u32be( icc, offset + 8 );
			const recordSize = u32be( icc, offset + 12 );
			if (
				records === 0 ||
				recordSize < 12 ||
				records > Math.floor( ( size - 16 ) / recordSize )
			) {
				return '';
			}
			const recordsEnd = 16 + records * recordSize;
			const length = u32be( icc, offset + 20 );
			const relativeStart = u32be( icc, offset + 24 );
			if (
				length % 2 !== 0 ||
				relativeStart < recordsEnd ||
				relativeStart > size ||
				length > size - relativeStart
			) {
				return '';
			}
			const start = offset + relativeStart;
			let text = '';
			for ( let i = 0; i + 1 < length; i += 2 ) {
				text += String.fromCharCode(
					( icc[ start + i ] << 8 ) | icc[ start + i + 1 ]
				);
			}
			return text;
		}
	}
	return '';
}

/**
 * Whether the profile is plain sRGB, which browsers assume anyway, so
 * removing it doesn't change how the image looks.
 *
 * @param {Uint8Array} icc
 * @return {boolean} True for sRGB profiles.
 */
export function isSrgb( icc ) {
	return /\bsRGB\b/i.test( iccDescription( icc ) );
}
