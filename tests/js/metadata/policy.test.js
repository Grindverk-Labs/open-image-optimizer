import { describe, expect, it } from 'vitest';
import { deflateSync } from 'node:zlib';

import { be32, concat, latin1 } from '../../../src/formats/bytes';
import { inspect } from '../../../src/formats/inspect';
import { parseJpeg, segment } from '../../../src/formats/jpeg';
import { chunk as pngChunk, parsePng } from '../../../src/formats/png';
import { collectMetadata } from '../../../src/metadata/policy';
import { DEFAULT_EMBEDDED, SAMPLES, fixture, sample } from '../fixtures';

const collect = ( bytes, options ) =>
	collectMetadata( inspect( bytes ), {
		mode: 'whitelist',
		keepIcc: true,
		embedded: DEFAULT_EMBEDDED,
		...options,
	} );

describe( 'collectMetadata: JPEG', () => {
	it( 'whitelist keeps rights, layout and color; removes GPS and extras', async () => {
		const { bundle, report } = await collect( fixture( 'meta-be.jpg' ) );
		expect( report.kept ).toEqual(
			expect.arrayContaining( [
				'exif:Orientation',
				'exif:Copyright',
				'iptc:CopyrightNotice',
				'xmp:dc:rights',
				'icc',
			] )
		);
		expect( report.dropped ).toEqual(
			expect.arrayContaining( [
				'exif:GPS',
				'exif:Thumbnail',
				'comment',
				'iptc:Keywords',
				'xmp:xmp:CreatorTool',
			] )
		);
		expect( report.notes ).toContain( 'GPS location removed' );
		expect( bundle ).toMatchObject( { jpegOther: [], xmpExtended: [] } );
		expect(
			bundle.exif && bundle.xmp && bundle.iptc && bundle.icc
		).toBeTruthy();
	} );

	it( 'strip keeps Orientation and a non-sRGB profile even without keepIcc (D5)', async () => {
		const { bundle, report } = await collect( fixture( 'meta-be.jpg' ), {
			mode: 'strip',
			keepIcc: false,
		} );
		expect( report.kept.sort() ).toEqual( [ 'exif:Orientation', 'icc' ] );
		expect( report.notes ).toContain( 'non-sRGB color profile kept' );
		expect( bundle.xmp ).toBeNull();
		expect( bundle.iptc ).toBeNull();
	} );

	it( 'drops an sRGB profile when keepIcc is off', async () => {
		const { bundle, report } = await collect( fixture( 'icc-srgb.jpg' ), {
			keepIcc: false,
		} );
		expect( bundle.icc ).toBeNull();
		expect( report.dropped ).toContain( 'icc' );
	} );

	it( 'all copies blocks verbatim', async () => {
		const bytes = fixture( 'meta-be.jpg' );
		const { bundle, report } = await collect( bytes, { mode: 'all' } );
		expect( report.kept ).toEqual(
			expect.arrayContaining( [
				'exif',
				'xmp',
				'iptc',
				'icc',
				'comment',
			] )
		);
		expect( bundle.jpegOther ).toHaveLength( 1 );
		const exif = inspect( bytes ).container.segments.find(
			( s ) => s.kind === 'exif'
		);
		expect( bundle.exif ).toEqual( exif.data.subarray( 6 ) );
	} );
} );

describe( 'collectMetadata: PNG and WebP', () => {
	it( 'filters PNG chunks', async () => {
		const { bundle, report } = await collect( fixture( 'meta.png' ) );
		expect( bundle.pngChunks.map( ( c ) => c.type ) ).toEqual( [
			'iCCP',
			'pHYs',
			'tEXt',
			'tEXt',
		] );
		expect( report.kept ).toEqual(
			expect.arrayContaining( [
				'exif:Copyright',
				'exif:Artist',
				'png:pHYs',
				'icc',
			] )
		);
		expect( report.dropped ).toEqual(
			expect.arrayContaining( [ 'png:Comment', 'exif:GPS' ] )
		);
		expect( bundle.xmp ).toBeTruthy();
	} );

	it( 'decompresses iCCP to check for sRGB (D5)', async () => {
		const { report } = await collect( fixture( 'meta.png' ), {
			mode: 'strip',
			keepIcc: false,
		} );
		expect( report.kept ).toContain( 'icc' ); // Synthetic P3 is not sRGB.
	} );

	it( 'reads WebP EXIF, XMP and ICCP', async () => {
		const { bundle, report } = await collect( fixture( 'meta.webp' ) );
		expect( report.kept ).toEqual(
			expect.arrayContaining( [
				'exif:Orientation',
				'xmp:dc:rights',
				'icc',
			] )
		);
		expect( bundle.exif && bundle.xmp && bundle.icc ).toBeTruthy();
	} );

	it( 'ignores malicious JPEG Extended XMP claiming huge size without OOM', async () => {
		const base = fixture( 'orient-1.jpg' );
		const { headerEnd } = parseJpeg( base );
		const guid = '0123456789ABCDEF0123456789ABCDEF';
		const mainXmp =
			'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">' +
			`<rdf:Description xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmpNote:HasExtendedXMP="${ guid }"/>` +
			'</rdf:RDF></x:xmpmeta>';
		const mainSeg = segment(
			0xe1,
			concat( [
				latin1( 'http://ns.adobe.com/xap/1.0/\0' ),
				latin1( mainXmp ),
			] )
		);
		// Claims 0xFFFFFFFF (4 GB) total length in a tiny 50-byte segment.
		const extSeg = segment(
			0xe1,
			concat( [
				latin1( 'http://ns.adobe.com/xmp/extension/\0' ),
				latin1( guid ),
				be32( 0xffffffff ),
				be32( 0 ),
				latin1( '<x/>' ),
			] )
		);
		const crafted = concat( [
			base.subarray( 0, headerEnd ),
			mainSeg,
			extSeg,
			base.subarray( headerEnd ),
		] );
		const { bundle } = await collect( crafted );
		expect( bundle.xmp ).toBeNull();
	} );

	it( 'aborts PNG iCCP decompression bombs over the 4 MB limit', async () => {
		const base = fixture( 'rgb8.png' );
		const { chunks } = parsePng( base );
		const bomb = deflateSync( new Uint8Array( 5 * 1024 * 1024 ) );
		const iccp = pngChunk(
			'iCCP',
			concat( [ latin1( 'bomb\0\0' ), bomb ] )
		);
		const crafted = concat( [
			base.subarray( 0, chunks[ 0 ].end ),
			iccp,
			base.subarray( chunks[ 0 ].end ),
		] );
		const { bundle, report } = await collect( crafted, {
			mode: 'whitelist',
			keepIcc: true,
		} );
		expect( bundle.icc ).toBeNull();
		expect( bundle.pngChunks.some( ( c ) => c.type === 'iCCP' ) ).toBe(
			false
		);
		expect( report.dropped ).toContain( 'icc' );
	} );

	it( 'ignores malformed PNG iTXt XMP chunks missing NUL separators', async () => {
		const base = fixture( 'rgb8.png' );
		const { chunks } = parsePng( base );
		// Only one NUL terminator (missing language and translated keyword NULs).
		const badItxt = pngChunk(
			'iTXt',
			latin1( 'XML:com.adobe.xmp\0\0\0no-separators' )
		);
		const crafted = concat( [
			base.subarray( 0, chunks[ 0 ].end ),
			badItxt,
			base.subarray( chunks[ 0 ].end ),
		] );
		const { bundle } = await collect( crafted );
		expect( bundle.xmp ).toBeNull();
	} );
} );

describe.runIf( SAMPLES )( 'collectMetadata: Pixel Ultra HDR sample', () => {
	it( 'removes GPS and C2PA, keeps HDR XMP when the gain map is kept', async () => {
		const { report } = await collect(
			sample( 'PXL_20260727_154929876.jpg' ),
			{ keepHdr: true }
		);
		expect( report.notes ).toEqual(
			expect.arrayContaining( [
				'GPS location removed',
				'content credentials removed (invalidated by re-encoding)',
			] )
		);
		expect( report.kept ).toEqual(
			expect.arrayContaining( [ 'icc', 'exif:Orientation' ] )
		);
		expect(
			report.kept.some( ( k ) => k.startsWith( 'xmp:hdrgm:' ) )
		).toBe( true );
		expect(
			report.kept.some( ( k ) => k.startsWith( 'xmp:Container:' ) )
		).toBe( true );
	} );

	it( 'drops HDR XMP when the gain map is not kept', async () => {
		const { report } = await collect(
			sample( 'PXL_20260727_154929876.jpg' )
		);
		expect(
			report.kept.some( ( k ) => k.startsWith( 'xmp:hdrgm:' ) )
		).toBe( false );
	} );
} );
