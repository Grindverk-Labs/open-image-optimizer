import { describe, expect, it } from 'vitest';

import { be32, concat, latin1 } from '../../../src/formats/bytes';
import { iccDescription, isSrgb } from '../../../src/metadata/icc';

/**
 * Builds a minimal ICC profile with one tag table entry.
 *
 * @param {string}     sig      4-byte tag signature.
 * @param {Uint8Array} payload  Tag payload bytes.
 * @param {number}     [offset] Explicit tag offset (defaults to right after table).
 * @param {number}     [size]   Declared tag size (defaults to payload length).
 * @return {Uint8Array} ICC bytes.
 */
function buildIcc( sig, payload, offset = 144, size = payload.length ) {
	const header = new Uint8Array( 128 );
	const count = be32( 1 );
	const entry = concat( [ latin1( sig ), be32( offset ), be32( size ) ] );
	return concat( [ header, count, entry, payload ] );
}

/**
 * Builds a v2 textDescriptionType ('desc') payload.
 *
 * @param {string} text Description text.
 * @return {Uint8Array} Payload bytes.
 */
function v2Desc( text ) {
	return concat( [
		latin1( 'desc' ),
		be32( 0 ),
		be32( text.length + 1 ),
		latin1( text ),
		new Uint8Array( [ 0 ] ),
	] );
}

/**
 * Builds a v4 multiLocalizedUnicodeType ('mluc') payload with one UTF-16BE record.
 *
 * @param {string} text Description text.
 * @return {Uint8Array} Payload bytes.
 */
function v4Mluc( text ) {
	const utf16 = new Uint8Array( text.length * 2 );
	for ( let i = 0; i < text.length; i++ ) {
		const code = text.charCodeAt( i );
		utf16[ i * 2 ] = ( code >> 8 ) & 0xff;
		utf16[ i * 2 + 1 ] = code & 0xff;
	}
	return concat( [
		latin1( 'mluc' ),
		be32( 0 ),
		be32( 1 ), // 1 record.
		be32( 12 ), // Record size.
		latin1( 'enUS' ),
		be32( utf16.length ),
		be32( 28 ), // String starts right after the 28-byte header + record.
		utf16,
	] );
}

describe( 'iccDescription and isSrgb', () => {
	it( 'reads v2 desc profiles and distinguishes sRGB from wide gamut', () => {
		const srgb = buildIcc( 'desc', v2Desc( 'sRGB IEC61966-2.1' ) );
		expect( iccDescription( srgb ) ).toBe( 'sRGB IEC61966-2.1' );
		expect( isSrgb( srgb ) ).toBe( true );

		const p3 = buildIcc( 'desc', v2Desc( 'Display P3' ) );
		expect( iccDescription( p3 ) ).toBe( 'Display P3' );
		expect( isSrgb( p3 ) ).toBe( false );
	} );

	it( 'reads v4 mluc UTF-16BE profiles (sRGB and Display P3)', () => {
		const srgb = buildIcc( 'desc', v4Mluc( 'sRGB v4 Preference' ) );
		expect( iccDescription( srgb ) ).toBe( 'sRGB v4 Preference' );
		expect( isSrgb( srgb ) ).toBe( true );

		const p3 = buildIcc( 'desc', v4Mluc( 'Display P3' ) );
		expect( iccDescription( p3 ) ).toBe( 'Display P3' );
		expect( isSrgb( p3 ) ).toBe( false );
	} );

	it( 'returns empty string for short, missing-desc, or empty-mluc profiles', () => {
		expect( iccDescription( new Uint8Array( 100 ) ) ).toBe( '' );
		expect( isSrgb( new Uint8Array( 100 ) ) ).toBe( false );

		const noDesc = buildIcc( 'cprt', v2Desc( 'Copyright' ) );
		expect( iccDescription( noDesc ) ).toBe( '' );

		const emptyMluc = buildIcc(
			'desc',
			concat( [ latin1( 'mluc' ), be32( 0 ), be32( 0 ), be32( 12 ) ] )
		);
		expect( iccDescription( emptyMluc ) ).toBe( '' );
	} );

	it( 'safely returns empty string for out-of-bounds or truncated desc/mluc tags', () => {
		// Tag offset past end of buffer.
		const badOffset = buildIcc( 'desc', v2Desc( 'sRGB' ), 9999 );
		expect( iccDescription( badOffset ) ).toBe( '' );
		// Tag size extending past the profile buffer.
		const badTagSize = buildIcc( 'desc', v2Desc( 'sRGB' ), 144, 9999 );
		expect( iccDescription( badTagSize ) ).toBe( '' );

		// The bytes are present in the profile, but outside the tag's declared extent.
		const shortTagExtent = buildIcc(
			'desc',
			v2Desc( 'sRGB outside tag extent' ),
			144,
			12
		);
		expect( iccDescription( shortTagExtent ) ).toBe( '' );

		// v2 desc claiming more bytes than present.
		const truncatedDesc = buildIcc(
			'desc',
			concat( [
				latin1( 'desc' ),
				be32( 0 ),
				be32( 500 ),
				latin1( 'sR' ),
			] )
		);
		expect( iccDescription( truncatedDesc ) ).toBe( '' );

		// v2 desc with zero length.
		const zeroDesc = buildIcc(
			'desc',
			concat( [ latin1( 'desc' ), be32( 0 ), be32( 0 ) ] )
		);
		expect( iccDescription( zeroDesc ) ).toBe( '' );

		// v4 mluc shorter than the 28-byte header + first record.
		const shortMluc = buildIcc(
			'desc',
			concat( [ latin1( 'mluc' ), be32( 0 ), be32( 1 ), be32( 12 ) ] )
		);
		expect( iccDescription( shortMluc ) ).toBe( '' );

		// v4 mluc claiming a huge string length beyond buffer bounds.
		const hugeMluc = buildIcc(
			'desc',
			concat( [
				latin1( 'mluc' ),
				be32( 0 ),
				be32( 1 ),
				be32( 12 ),
				latin1( 'enUS' ),
				be32( 0x10000000 ),
				be32( 28 ),
				new Uint8Array( [ 0, 65 ] ),
			] )
		);
		expect( iccDescription( hugeMluc ) ).toBe( '' );

		// The record and string bytes exist, but the tag size excludes the string.
		const shortMlucExtent = buildIcc(
			'desc',
			v4Mluc( 'sRGB outside tag extent' ),
			144,
			28
		);
		expect( iccDescription( shortMlucExtent ) ).toBe( '' );

		// The tag declares a record table that does not fit inside its extent.
		const shortRecordTable = buildIcc(
			'desc',
			concat( [
				latin1( 'mluc' ),
				be32( 0 ),
				be32( 2 ),
				be32( 12 ),
				new Uint8Array( 24 ),
			] ),
			144,
			28
		);
		expect( iccDescription( shortRecordTable ) ).toBe( '' );
	} );
} );
