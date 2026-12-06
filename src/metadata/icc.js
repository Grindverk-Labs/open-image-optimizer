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
		if ( offset + 12 > icc.length ) {
			return '';
		}
		const type = ascii( icc, offset, 4 );
		if ( type === 'desc' ) {
			const length = u32be( icc, offset + 8 );
			if ( length === 0 || offset + 12 + length - 1 > icc.length ) {
				return '';
			}
			return ascii( icc, offset + 12, length - 1 );
		}
		if (
			type === 'mluc' &&
			offset + 28 <= icc.length &&
			u32be( icc, offset + 8 ) > 0
		) {
			const length = u32be( icc, offset + 20 );
			const start = offset + u32be( icc, offset + 24 );
			if ( start + length > icc.length ) {
				return '';
			}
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
