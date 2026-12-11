import { describe, expect, it } from 'vitest';

import { body, parseJpeg, readIcc } from '../../../src/formats/jpeg';
import {
	entryNumber,
	filterExif,
	orientationTiff,
	parseTiff,
} from '../../../src/metadata/exif';
import { iccDescription, isSrgb } from '../../../src/metadata/icc';
import { filterIptc } from '../../../src/metadata/iptc';
import { keyFilter } from '../../../src/metadata/policy';
import { DEFAULT_EMBEDDED, fixture } from '../fixtures';

const block = ( name, kind ) => {
	const seg = parseJpeg( fixture( name ) ).segments.find(
		( s ) => s.kind === kind
	);
	return kind === 'iptc' ? seg.data : body( seg );
};
const whitelist = keyFilter( {
	mode: 'whitelist',
	embedded: DEFAULT_EMBEDDED,
} );
const strip = keyFilter( { mode: 'strip' } );
const orientation = ( tiff ) => {
	const parsed = parseTiff( tiff );
	return entryNumber(
		parsed,
		parsed.ifd0.find( ( e ) => e.tag === 0x0112 )
	);
};

describe( 'EXIF', () => {
	it.each( [
		[ 'meta-be.jpg', false, 6 ],
		[ 'meta-le.jpg', true, 3 ],
	] )( 'parses %s', ( name, le, orient ) => {
		const tiff = parseTiff( block( name, 'exif' ) );
		expect( tiff.le ).toBe( le );
		expect( orientation( block( name, 'exif' ) ) ).toBe( orient );
		expect( tiff.gps ).toHaveLength( 4 );
		expect( tiff.hasThumbnail ).toBe( true );
	} );

	it.each( [ 'meta-be.jpg', 'meta-le.jpg' ] )(
		'whitelist keeps rights and layout tags in %s',
		( name ) => {
			const source = parseTiff( block( name, 'exif' ) );
			const result = filterExif( block( name, 'exif' ), whitelist );

			expect( result.kept.sort() ).toEqual(
				[
					'exif:Artist',
					'exif:ColorSpace',
					'exif:Copyright',
					'exif:Orientation',
					'exif:ResolutionUnit',
					'exif:XResolution',
					'exif:YResolution',
				].sort()
			);
			expect( result.dropped ).toEqual(
				expect.arrayContaining( [
					'exif:Make',
					'exif:DateTimeOriginal',
					'exif:MakerNote',
					'exif:GPS',
					'exif:Thumbnail',
				] )
			);

			const out = parseTiff( result.tiff );
			expect( out.le ).toBe( source.le );
			expect( out.gps ).toEqual( [] );
			expect( out.hasThumbnail ).toBe( false );
			// Kept values are byte-identical to the source (pointers are rebuilt).
			for ( const e of out.ifd0.filter(
				( entry ) => entry.tag !== 0x8769
			) ) {
				expect( e.value ).toEqual(
					source.ifd0.find( ( s ) => s.tag === e.tag ).value
				);
			}
			expect( out.exif.map( ( e ) => e.tag ) ).toEqual( [ 0xa001 ] );
		}
	);

	it( 'strip keeps only Orientation', () => {
		const result = filterExif( block( 'meta-be.jpg', 'exif' ), strip );
		expect( result.kept ).toEqual( [ 'exif:Orientation' ] );
		expect( orientation( result.tiff ) ).toBe( 6 );
	} );

	it( 'returns null when nothing is kept', () => {
		expect(
			filterExif( block( 'meta-be.jpg', 'exif' ), () => false ).tiff
		).toBeNull();
	} );

	it( 'builds an Orientation-only block', () => {
		expect( orientation( orientationTiff( 8 ) ) ).toBe( 8 );
	} );

	it( 'rejects EXIF quadratic memory amplification from overlapping entries', () => {
		// 100 Copyright entries (whitelisted) all pointing to offset 0 with size 2000 (> 64 KB output).
		const entries = 100;
		const buf = new Uint8Array( 2000 );
		const view = new DataView( buf.buffer );
		buf[ 0 ] = 0x4d;
		buf[ 1 ] = 0x4d;
		view.setUint16( 2, 42, false );
		view.setUint32( 4, 8, false );
		view.setUint16( 8, entries, false );
		for ( let i = 0; i < entries; i++ ) {
			const at = 10 + i * 12;
			view.setUint16( at, 0x8298, false ); // Copyright
			view.setUint16( at + 2, 2, false ); // ASCII
			view.setUint32( at + 4, 2000, false );
			view.setUint32( at + 8, 0, false );
		}
		expect( () => filterExif( buf, whitelist ) ).toThrow(
			/EXIF block too large/
		);
	} );

	it( 'handles truncated EXIF pointer and numeric entries safely', () => {
		// IFD0 with 1 entry: EXIF_POINTER (0x8769) with type BYTE and count 1 (byteLength 1 < 4).
		const buf = new Uint8Array( 26 );
		const view = new DataView( buf.buffer );
		buf[ 0 ] = 0x4d;
		buf[ 1 ] = 0x4d;
		view.setUint16( 2, 42, false );
		view.setUint32( 4, 8, false );
		view.setUint16( 8, 1, false );
		view.setUint16( 10, 0x8769, false );
		view.setUint16( 12, 1, false );
		view.setUint32( 14, 1, false );
		buf[ 18 ] = 8;
		const parsed = parseTiff( buf );
		expect( parsed.exif ).toEqual( [] );
		expect( () =>
			entryNumber( parsed, {
				tag: 0x0112,
				type: 3,
				count: 0,
				value: new Uint8Array( 0 ),
			} )
		).toThrow( /Truncated/ );
	} );
} );

describe( 'IPTC', () => {
	it( 'keeps whitelisted datasets and drops the rest', () => {
		const result = filterIptc( block( 'meta-be.jpg', 'iptc' ), whitelist );
		expect( result.kept.sort() ).toEqual( [
			'iptc:By-line',
			'iptc:CopyrightNotice',
			'iptc:Credit',
		] );
		expect( result.dropped ).toEqual( [ 'iptc:Keywords' ] );
		// Filtering the output again changes nothing.
		expect( filterIptc( result.payload, whitelist ).payload ).toEqual(
			result.payload
		);
	} );

	it( 'returns null when nothing is kept', () => {
		expect(
			filterIptc( block( 'meta-be.jpg', 'iptc' ), strip ).payload
		).toBeNull();
	} );

	it( 'drops truncated IPTC records without emitting corrupt lengths', () => {
		const header = new TextEncoder().encode( 'Photoshop 3.0\0' );
		// 8BIM 0x0404 resource containing one truncated IIM record (claims 50 bytes, only 3 present).
		const iim = new Uint8Array( [ 0x1c, 2, 116, 0, 50, 65, 66, 67 ] );
		const res = new Uint8Array( header.length + 12 + iim.length );
		res.set( header, 0 );
		res.set(
			[ 0x38, 0x42, 0x49, 0x4d, 0x04, 0x04, 0, 0, 0, 0, 0, iim.length ],
			header.length
		);
		res.set( iim, header.length + 12 );
		expect( filterIptc( res, whitelist ).payload ).toBeNull();
	} );
} );

describe( 'ICC', () => {
	it( 'reads descriptions and recognizes sRGB (D5)', () => {
		const p3 = readIcc( parseJpeg( fixture( 'meta-be.jpg' ) ).segments );
		const srgb = readIcc( parseJpeg( fixture( 'icc-srgb.jpg' ) ).segments );
		expect( iccDescription( p3 ) ).toBe( 'Synthetic Display P3' );
		expect( isSrgb( p3 ) ).toBe( false );
		expect( isSrgb( srgb ) ).toBe( true );
	} );
} );
