import { describe, expect, it } from 'vitest';

import { concat, latin1 } from '../../../src/formats/bytes';
import { inspect } from '../../../src/formats/inspect';
import { segment } from '../../../src/formats/jpeg';
import { SAMPLES, fixture, sample } from '../fixtures';

describe( 'inspect', () => {
	it.each( [
		[
			'orient-6.jpg',
			{ format: 'jpeg', mime: 'image/jpeg', width: 64, height: 48 },
		],
		[ 'cmyk.jpg', { format: 'jpeg', cmyk: true } ],
		[ 'gray.jpg', { format: 'jpeg', grayscale: true } ],
		[ 'progressive.jpg', { progressive: true } ],
		[ 'rgb16.png', { format: 'png', mime: 'image/png' } ],
		[
			'animated.png',
			{ format: 'png', animated: true, width: 32, height: 24 },
		],
		[ 'lossless.webp', { format: 'webp', lossless: true } ],
		[ 'animated.webp', { format: 'webp', animated: true } ],
	] )( '%s', ( name, expected ) => {
		expect( inspect( fixture( name ) ) ).toMatchObject( expected );
	} );

	it( 'names unsupported formats without failing', () => {
		expect( inspect( fixture( 'not-supported.gif' ) ) ).toMatchObject( {
			format: null,
			other: 'gif',
		} );
		expect( inspect( latin1( 'garbage!' ) ) ).toMatchObject( {
			format: null,
			other: 'unknown',
		} );
	} );

	it( 'computes megapixels for limit checks', () => {
		expect( inspect( fixture( 'orient-1.jpg' ) ).megapixels ).toBeCloseTo(
			0.003072
		);
	} );

	it( 'flags a gain map only with MPF plus an appended JPEG', () => {
		const primary = fixture( 'orient-1.jpg' );
		const mpf = segment( 0xe2, latin1( 'MPF\0placeholder' ) );
		const withMpf = concat( [
			primary.subarray( 0, 2 ),
			mpf,
			primary.subarray( 2 ),
		] );

		expect(
			inspect( concat( [ withMpf, fixture( 'gray.jpg' ) ] ) ).gainMap
		).toBe( true );
		expect( inspect( withMpf ).gainMap ).toBe( false );
		expect(
			inspect( concat( [ primary, fixture( 'gray.jpg' ) ] ) ).gainMap
		).toBe( false );
	} );

	it( 'throws FormatError for a damaged supported file', () => {
		expect( () =>
			inspect( fixture( 'lossy.webp' ).subarray( 0, 20 ) )
		).toThrow( expect.objectContaining( { code: 'corrupt' } ) );
	} );
} );

describe.runIf( SAMPLES )( 'inspect real samples', () => {
	it( 'finds Pixel Ultra HDR gain maps at the primary EOI', () => {
		const bytes = sample( 'PXL_20260727_154929876.jpg' );
		const info = inspect( bytes );
		expect( info ).toMatchObject( {
			format: 'jpeg',
			width: 2268,
			height: 4032,
			gainMap: true,
		} );
		// The appended gain map starts exactly at the primary EOI (2030472, from the baseline scan).
		expect( info.container.eoi ).toBe( 2030472 );
		expect( info.container.segments.map( ( s ) => s.kind ) ).toEqual(
			expect.arrayContaining( [
				'exif',
				'jumbf',
				'icc',
				'xmp',
				'xmp-ext',
				'mpf',
			] )
		);
	} );

	it( 'reports the oversized Unsplash image for the megapixel limit', () => {
		expect(
			inspect(
				sample( 'portraits-of-modern-dairy-bT1brkJbOgQ-unsplash.jpg' )
			).megapixels
		).toBeGreaterThan( 44 );
	} );
} );
