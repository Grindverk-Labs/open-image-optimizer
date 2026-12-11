import { describe, expect, it } from 'vitest';

import { concat, latin1 } from '../../../src/formats/bytes';
import {
	ICC_CHUNK,
	iccSegments,
	parseJpeg,
	readIcc,
	segment,
} from '../../../src/formats/jpeg';
import { fixture } from '../fixtures';

const kinds = ( bytes ) =>
	parseJpeg( bytes )
		.segments.map( ( s ) => s.kind )
		.filter( ( k ) => k !== 'table' );

describe( 'parseJpeg', () => {
	it( 'reads the frame header', () => {
		const { sof, eoi } = parseJpeg( fixture( 'orient-1.jpg' ) );
		expect( sof ).toMatchObject( {
			width: 64,
			height: 48,
			components: 3,
			progressive: false,
		} );
		expect( eoi ).toBe( fixture( 'orient-1.jpg' ).length );
	} );

	it( 'classifies metadata segments in file order', () => {
		expect( kinds( fixture( 'meta-be.jpg' ) ) ).toEqual( [
			'jfif',
			'exif',
			'xmp',
			'icc',
			'iptc',
			'comment',
		] );
		expect( kinds( fixture( 'xmp-extended.jpg' ) ) ).toEqual( [
			'jfif',
			'xmp',
			'xmp-ext',
			'xmp-ext',
		] );
	} );

	it( 'detects progressive, grayscale and CMYK frames', () => {
		expect(
			parseJpeg( fixture( 'progressive.jpg' ) ).sof.progressive
		).toBe( true );
		expect( parseJpeg( fixture( 'gray.jpg' ) ).sof.components ).toBe( 1 );
		expect( parseJpeg( fixture( 'cmyk.jpg' ) ).sof.components ).toBe( 4 );
	} );

	it( 'finds the primary EOI in a progressive file and reports appended data', () => {
		const primary = fixture( 'progressive.jpg' );
		const appended = fixture( 'orient-1.jpg' );
		const { eoi, trailing } = parseJpeg( concat( [ primary, appended ] ) );
		expect( eoi ).toBe( primary.length );
		expect( trailing ).toEqual( appended );
	} );

	it( 'rejects truncated and non-JPEG input', () => {
		const bytes = fixture( 'orient-1.jpg' );
		expect( () => parseJpeg( bytes.subarray( 0, 40 ) ) ).toThrow(
			/Truncated|length/
		);
		expect( () =>
			parseJpeg( bytes.subarray( 0, bytes.length - 2 ) )
		).toThrow( /end of image/ );
		expect( () => parseJpeg( fixture( 'rgb8.png' ) ) ).toThrow(
			/Not a JPEG/
		);
	} );

	it( 'rejects truncated SOF segments and standalone EOI before scan', () => {
		// SOI + truncated SOF0 (length 4 => 2-byte payload, < 6 required).
		const shortSof = new Uint8Array( [
			0xff, 0xd8, 0xff, 0xc0, 0x00, 0x04, 0x08, 0x00,
		] );
		expect( () => parseJpeg( shortSof ) ).toThrow( /frame header/ );

		// SOI + EOI before any scan.
		const earlyEoi = new Uint8Array( [ 0xff, 0xd8, 0xff, 0xd9 ] );
		expect( () => parseJpeg( earlyEoi ) ).toThrow( /before scan/ );
	} );

	it( 'skips truncated ICC chunks safely', () => {
		const shortIcc = {
			kind: 'icc',
			data: latin1( 'ICC_PROFILE\0' ),
		};
		expect( readIcc( [ shortIcc ] ) ).toBeNull();
	} );
} );

describe( 'ICC chunks', () => {
	it( 'reassembles a multi-segment profile and splits it identically', () => {
		const { segments } = parseJpeg( fixture( 'icc-large.jpg' ) );
		const icc = readIcc( segments );
		expect( segments.filter( ( s ) => s.kind === 'icc' ) ).toHaveLength(
			3
		);
		expect( icc.length ).toBeGreaterThan( 2 * ICC_CHUNK );
		expect( latin1( 'acsp' ) ).toEqual( icc.subarray( 36, 40 ) );

		const rebuilt = iccSegments( icc );
		expect( rebuilt.map( ( s ) => s.length ) ).toEqual(
			segments
				.filter( ( s ) => s.kind === 'icc' )
				.map( ( s ) => s.end - s.offset )
		);
	} );

	it( 'returns null without a profile', () => {
		expect(
			readIcc( parseJpeg( fixture( 'orient-1.jpg' ) ).segments )
		).toBeNull();
	} );

	it( 'refuses oversized segments', () => {
		expect( () => segment( 0xe1, new Uint8Array( 0x10000 ) ) ).toThrow(
			RangeError
		);
	} );
} );
