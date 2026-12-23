import decodeJpeg from '@jsquash/jpeg/decode';
import decodeWebp from '@jsquash/webp/decode';
import { describe, expect, it } from 'vitest';

import { concat, latin1 } from '../../../src/formats/bytes';
import { inspect } from '../../../src/formats/inspect';
import { parseJpeg, segment } from '../../../src/formats/jpeg';
import { parsePng } from '../../../src/formats/png';
import { entryNumber, parseTiff } from '../../../src/metadata/exif';
import { carryMetadata } from '../../../src/metadata';
import { collectMetadata } from '../../../src/metadata/policy';
import { writeMetadata } from '../../../src/metadata/write';
import { optimize } from '../../../src/worker/pipeline';
import { DEFAULT_EMBEDDED, fixture } from '../fixtures';
import { nodeCodecs } from '../node-codecs';

const codecs = nodeCodecs();
const options = ( metadata = {} ) => ( {
	quality: { jpeg: 60, webp: 60 },
	metadata: {
		mode: 'keep-list',
		keepIcc: true,
		embedded: DEFAULT_EMBEDDED,
		...metadata,
	},
} );

/**
 * Everything the output carries, read back in "all" mode.
 *
 * @param {Uint8Array} bytes Image file.
 * @return {Promise<Object>} Metadata bundle.
 */
const contents = async ( bytes ) =>
	( await collectMetadata( inspect( bytes ), { mode: 'all' } ) ).bundle;

const orientation = ( tiff ) => {
	const parsed = parseTiff( tiff );
	const entry = parsed.ifd0.find( ( e ) => e.tag === 0x0112 );
	return entry ? entryNumber( parsed, entry ) : null;
};

describe( 'JPEG round trip', () => {
	it.each( [ 1, 2, 3, 4, 5, 6, 7, 8 ] )(
		'keeps orientation %i',
		async ( n ) => {
			const result = await optimize(
				fixture( `orient-${ n }.jpg` ),
				options( { mode: 'strip' } ),
				codecs
			);
			expect( result.outcome ).toBe( 'optimized' );
			expect(
				orientation( ( await contents( result.output ) ).exif )
			).toBe( n );
		}
	);

	it( 'writes listed EXIF, XMP, ICC and IPTC that decode cleanly', async () => {
		const result = await optimize(
			fixture( 'meta-be.jpg' ),
			options(),
			codecs
		);
		expect( result.outcome ).toBe( 'optimized' );

		const out = await contents( result.output );
		expect( orientation( out.exif ) ).toBe( 6 );
		expect( parseTiff( out.exif ).gps ).toEqual( [] );
		expect( new TextDecoder().decode( out.xmp ) ).toContain(
			'Copyright Test Co'
		);
		expect( out.icc.length ).toBeGreaterThan( 128 );
		expect( out.iptc ).toBeTruthy();
		expect( out.jpegOther ).toEqual( [] ); // Comment dropped.

		const kinds = inspect( result.output )
			.container.segments.map( ( s ) => s.kind )
			.filter( ( k ) => k !== 'table' );
		expect( kinds ).toEqual( [ 'jfif', 'exif', 'xmp', 'icc', 'iptc' ] );

		const pixels = await decodeJpeg( result.output.slice().buffer );
		expect( [ pixels.width, pixels.height ] ).toEqual( [ 64, 48 ] );
	} );

	it( 'splits a large ICC profile across segments again', async () => {
		const result = await optimize(
			fixture( 'icc-large.jpg' ),
			options(),
			codecs
		);
		const segments = inspect( result.output ).container.segments.filter(
			( s ) => s.kind === 'icc'
		);
		expect( segments ).toHaveLength( 3 );
	} );

	it( '"all" keeps the comment and the original EXIF bytes', async () => {
		const source = await contents( fixture( 'meta-be.jpg' ) );
		const result = await optimize(
			fixture( 'meta-be.jpg' ),
			options( { mode: 'all' } ),
			codecs
		);
		expect( result.outcome ).toBe( 'optimized' );
		const out = await contents( result.output );
		expect( out.exif ).toEqual( source.exif );
		expect( out.jpegOther ).toHaveLength( 1 );
	} );
} );

describe( 'PNG round trip', () => {
	it( 'places metadata after IHDR and before PLTE/IDAT', async () => {
		const result = await optimize(
			fixture( 'meta.png' ),
			options(),
			codecs
		);
		const types = parsePng(
			result.output || fixture( 'meta.png' )
		).chunks.map( ( c ) => c.type );
		expect( result.outcome ).toBe( 'optimized' );
		expect( types.slice( 0, 7 ) ).toEqual( [
			'IHDR',
			'iCCP',
			'pHYs',
			'tEXt',
			'tEXt',
			'eXIf',
			'iTXt',
		] );
		expect( types.indexOf( 'IDAT' ) ).toBeGreaterThan( 6 );
		expect( types.filter( ( t ) => t === 'iCCP' ) ).toHaveLength( 1 );
	} );

	it( 'strip leaves only color chunks and Orientation', async () => {
		const result = await optimize(
			fixture( 'meta.png' ),
			options( { mode: 'strip' } ),
			codecs
		);
		const types = parsePng( result.output ).chunks.map( ( c ) => c.type );
		expect( types ).not.toContain( 'tEXt' );
		expect( types ).not.toContain( 'pHYs' );
		expect( types ).toContain( 'iCCP' ); // Non-sRGB.
	} );
} );

describe( 'WebP round trip', () => {
	it( 'promotes to VP8X with matching flags and chunk order', async () => {
		const result = await optimize(
			fixture( 'meta.webp' ),
			options(),
			codecs
		);
		expect( result.outcome ).toBe( 'optimized' );
		const webp = inspect( result.output ).container;
		expect( webp.chunks.map( ( c ) => c.fourcc ) ).toEqual( [
			'VP8X',
			'ICCP',
			'VP8 ',
			'EXIF',
			'XMP ',
		] );
		expect( webp.flags ).toBe( 0x20 | 0x08 | 0x04 );

		const pixels = await decodeWebp( result.output.slice().buffer );
		expect( [ pixels.width, pixels.height ] ).toEqual( [ 64, 48 ] );
	} );

	it( 'keeps the alpha flag and ALPH chunk when adding metadata', async () => {
		const encoded = await codecs.webp( fixture( 'alpha.webp' ), {
			quality: 60,
		} );
		const icc = ( await contents( fixture( 'meta.webp' ) ) ).icc;
		const bundle = { icc, exif: null, xmp: null };
		const { bytes } = writeMetadata( 'webp', encoded, bundle );

		const webp = inspect( bytes ).container;
		expect( webp.chunks.map( ( c ) => c.fourcc ) ).toEqual( [
			'VP8X',
			'ICCP',
			'ALPH',
			'VP8 ',
		] );
		expect( webp.flags ).toBe( 0x20 | 0x10 );
		const pixels = await decodeWebp( bytes.slice().buffer );
		expect( pixels.data[ 3 ] ).toBeLessThan( 255 ); // Still translucent.
	} );

	it( 'stays a simple file when there is no metadata', async () => {
		const result = await optimize(
			fixture( 'lossy.webp' ),
			options(),
			codecs
		);
		expect( inspect( result.output ).container.chunks[ 0 ].fourcc ).toBe(
			'VP8 '
		);
	} );
} );

describe( 'into a WebP version', () => {
	const intoWebp = async ( name, metadata = {} ) => {
		const source = fixture( name );
		const info = inspect( source );
		const encoded = await codecs.encodeWebp(
			await codecs.decode( source, info.format ),
			{ quality: 60 }
		);
		return carryMetadata(
			info,
			encoded,
			options( metadata ).metadata,
			'webp'
		);
	};

	it( 'carries EXIF, XMP and ICC from a JPEG; IPTC is unretainable', async () => {
		const { bytes, report } = await intoWebp( 'meta-be.jpg' );
		expect( inspect( bytes ).format ).toBe( 'webp' );

		const out = await contents( bytes );
		expect( orientation( out.exif ) ).toBe( 6 );
		expect( parseTiff( out.exif ).gps ).toEqual( [] );
		expect( new TextDecoder().decode( out.xmp ) ).toContain(
			'Copyright Test Co'
		);
		expect( out.icc.length ).toBeGreaterThan( 128 );

		expect( report.unretainable ).toContain( 'iptc:CopyrightNotice' );
		expect(
			report.unretainable.every( ( k ) => k.startsWith( 'iptc:' ) )
		).toBe( true );
		expect( report.kept.some( ( k ) => k.startsWith( 'iptc:' ) ) ).toBe(
			false
		);
	} );

	it( 'carries the ICC profile from a PNG; text chunks are unretainable', async () => {
		const { bytes, report } = await intoWebp( 'meta.png' );
		const out = await contents( bytes );
		expect( out.icc.length ).toBeGreaterThan( 128 );
		expect( new TextDecoder().decode( out.xmp ) ).toContain( 'dc:rights' );
		expect( report.kept ).toContain( 'icc' );
		expect( report.unretainable ).toEqual( [
			'png:pHYs',
			'exif:Copyright',
			'exif:Artist',
		] );

		const all = await intoWebp( 'meta.png', { mode: 'all' } );
		expect( all.report.unretainable ).toContain( 'png:Comment' );
	} );

	it( 'carries Iptc4xmpExt:DigitalSourceType from a JPEG into a WebP version', async () => {
		const base = fixture( 'orient-1.jpg' );
		const { headerEnd } = parseJpeg( base );
		const sourceType =
			'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia';
		const xmp =
			'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">' +
			`<rdf:Description rdf:about="" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" Iptc4xmpExt:DigitalSourceType="${ sourceType }"/>` +
			'</rdf:RDF></x:xmpmeta>';
		const xmpSeg = segment(
			0xe1,
			concat( [
				latin1( 'http://ns.adobe.com/xap/1.0/\0' ),
				latin1( xmp ),
			] )
		);
		const jpeg = concat( [
			base.subarray( 0, headerEnd ),
			xmpSeg,
			base.subarray( headerEnd ),
		] );

		const info = inspect( jpeg );
		const encoded = await codecs.encodeWebp(
			await codecs.decode( jpeg, info.format ),
			{ quality: 60 }
		);
		const { bytes, report } = await carryMetadata(
			info,
			encoded,
			options().metadata,
			'webp'
		);

		expect( report.kept ).toContain( 'xmp:Iptc4xmpExt:DigitalSourceType' );
		const out = await contents( bytes );
		expect( new TextDecoder().decode( out.xmp ) ).toContain(
			`<Iptc4xmpExt:DigitalSourceType>${ sourceType }</Iptc4xmpExt:DigitalSourceType>`
		);
	} );
} );
