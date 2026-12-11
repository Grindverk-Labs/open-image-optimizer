import { describe, expect, it } from 'vitest';

import { parsePng, chunk, textKeyword } from '../../../src/formats/png';
import {
	parseWebp,
	riffChunk,
	riffFile,
	vp8xChunk,
} from '../../../src/formats/webp';
import { fixture } from '../fixtures';

describe( 'parsePng', () => {
	it( 'reads IHDR for each color type', () => {
		expect( parsePng( fixture( 'rgb8.png' ) ).ihdr ).toMatchObject( {
			width: 64,
			height: 48,
			bitDepth: 8,
			colorType: 2,
		} );
		expect( parsePng( fixture( 'rgba8.png' ) ).ihdr ).toMatchObject( {
			bitDepth: 8,
			colorType: 6,
		} );
		expect( parsePng( fixture( 'rgb16.png' ) ).ihdr ).toMatchObject( {
			bitDepth: 16,
		} );
		expect( parsePng( fixture( 'palette.png' ) ).ihdr.colorType ).toBe( 3 );
	} );

	it( 'lists metadata chunks and text keywords', () => {
		const { chunks } = parsePng( fixture( 'meta.png' ) );
		expect( chunks.map( ( c ) => c.type ) ).toEqual(
			expect.arrayContaining( [ 'iCCP', 'pHYs', 'eXIf', 'iTXt', 'tEXt' ] )
		);
		expect( chunks.map( textKeyword ).filter( Boolean ) ).toEqual( [
			'XML:com.adobe.xmp',
			'Copyright',
			'Author',
			'Comment',
		] );
	} );

	it( 'detects APNG only when acTL precedes IDAT', () => {
		expect( parsePng( fixture( 'animated.png' ) ).animated ).toBe( true );
		expect( parsePng( fixture( 'rgb8.png' ) ).animated ).toBe( false );
	} );

	it( 'writes chunks with a valid CRC', () => {
		const built = chunk(
			'tEXt',
			new TextEncoder().encode( 'Copyright\0X' )
		);
		const png = fixture( 'rgb8.png' );
		const iend = png.subarray( png.length - 12 );
		expect( chunk( 'IEND', new Uint8Array( 0 ) ) ).toEqual( iend );
		expect( built.length ).toBe( 12 + 11 );
	} );

	it( 'rejects truncated input', () => {
		expect( () =>
			parsePng( fixture( 'rgb8.png' ).subarray( 0, 30 ) )
		).toThrow( /Truncated/ );
	} );

	it( 'rejects PNGs with excessive chunk counts', () => {
		const base = fixture( 'rgb8.png' );
		const emptyChunk = chunk( 'tEXt', new Uint8Array( 0 ) );
		const count = 10005;
		const out = new Uint8Array( 8 + 25 + count * emptyChunk.length );
		out.set( base.subarray( 0, 33 ), 0 );
		let offset = 33;
		for ( let i = 0; i < count; i++ ) {
			out.set( emptyChunk, offset );
			offset += emptyChunk.length;
		}
		expect( () => parsePng( out ) ).toThrow( /Too many PNG chunks/ );
	} );
} );

describe( 'parseWebp', () => {
	it( 'reads simple lossy, lossless and extended files', () => {
		expect( parseWebp( fixture( 'lossy.webp' ) ) ).toMatchObject( {
			width: 64,
			height: 48,
			lossless: false,
			alpha: false,
			animated: false,
		} );
		expect( parseWebp( fixture( 'lossless.webp' ) ) ).toMatchObject( {
			width: 64,
			height: 48,
			lossless: true,
		} );
		expect( parseWebp( fixture( 'alpha.webp' ) ) ).toMatchObject( {
			width: 64,
			height: 48,
			alpha: true,
		} );
	} );

	it( 'detects animation and metadata chunks', () => {
		expect( parseWebp( fixture( 'animated.webp' ) ).animated ).toBe( true );
		expect(
			parseWebp( fixture( 'meta.webp' ) ).chunks.map( ( c ) => c.fourcc )
		).toEqual( [ 'VP8X', 'ICCP', 'VP8 ', 'EXIF', 'XMP ' ] );
	} );

	it( 'round-trips through the writer', () => {
		const source = parseWebp( fixture( 'meta.webp' ) );
		const rebuilt = riffFile( [
			vp8xChunk( source.flags, source.width, source.height ),
			...source.chunks
				.slice( 1 )
				.map( ( c ) => riffChunk( c.fourcc, c.data ) ),
		] );
		expect( rebuilt ).toEqual( fixture( 'meta.webp' ) );
	} );

	it( 'detects ANMF/ANIM chunks even without VP8X animation flag', () => {
		const simple = parseWebp( fixture( 'lossy.webp' ) );
		const withAnmf = riffFile( [
			...simple.chunks.map( ( c ) => riffChunk( c.fourcc, c.data ) ),
			riffChunk( 'ANMF', new Uint8Array( 16 ) ),
		] );
		expect( parseWebp( withAnmf ).animated ).toBe( true );
	} );

	it( 'rejects WebPs with excessive chunk counts', () => {
		const emptyChunk = riffChunk( 'JUNK', new Uint8Array( 0 ) );
		const chunks = Array.from( { length: 10005 }, () => emptyChunk );
		expect( () => parseWebp( riffFile( chunks ) ) ).toThrow(
			/Too many WebP chunks/
		);
	} );
} );
