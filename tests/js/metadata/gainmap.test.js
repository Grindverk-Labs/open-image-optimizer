import decodeJpeg from '@jsquash/jpeg/decode';
import { describe, expect, it } from 'vitest';

import { inspect } from '../../../src/formats/inspect';
import { planGainMap } from '../../../src/metadata/gainmap';
import { optimize } from '../../../src/worker/pipeline';
import { DEFAULT_EMBEDDED, SAMPLES, fixture, sample } from '../fixtures';
import { nodeCodecs } from '../node-codecs';

const codecs = nodeCodecs();
const options = ( mode = 'whitelist' ) => ( {
	quality: { jpeg: 60 },
	metadata: { mode, keepIcc: true, embedded: DEFAULT_EMBEDDED },
} );

/**
 * Asserts that `output` carries `source`'s appended images unchanged, with
 * an MPF index that points at them and a correct primary size.
 *
 * @param {Uint8Array} source
 * @param {Uint8Array} output
 */
function expectGainMapCarried( source, output ) {
	const before = inspect( source );
	const after = inspect( output );
	expect( after.gainMap ).toBe( true );

	const plan = planGainMap( after );
	expect( plan ).not.toBeNull();
	expect( plan.trailing ).toEqual( before.container.trailing );
	for ( const img of plan.images ) {
		expect( plan.trailing.subarray( img.at, img.at + 2 ) ).toEqual(
			new Uint8Array( [ 0xff, 0xd8 ] )
		);
	}
	// Primary size in MP entry 0 equals the primary's real length.
	const mpf = after.container.segments.find( ( s ) => s.kind === 'mpf' );
	const mp = mpf.data.subarray( 4 );
	const le = mp[ 0 ] === 0x49;
	const view = new DataView( mp.buffer, mp.byteOffset, mp.byteLength );
	const ifd = view.getUint32( 4, le );
	let entriesAt = 0;
	for ( let n = 0; n < view.getUint16( ifd, le ); n++ ) {
		if ( view.getUint16( ifd + 2 + n * 12, le ) === 0xb002 ) {
			entriesAt = view.getUint32( ifd + 2 + n * 12 + 8, le );
		}
	}
	expect( view.getUint32( entriesAt + 4, le ) ).toBe( after.container.eoi );
}

describe( 'Ultra HDR gain map (D1)', () => {
	it.each( [ 'whitelist', 'strip', 'all' ] )(
		'is carried over in %s mode',
		async ( mode ) => {
			const source = fixture( 'ultrahdr.jpg' );
			const result = await optimize( source, options( mode ), codecs );

			expect( result.outcome ).toBe( 'optimized' );
			expectGainMapCarried( source, result.output );
			expect( result.metadata.kept ).toEqual(
				expect.arrayContaining( [ 'gain-map', 'mpf', 'iso-gainmap' ] )
			);
			expect( result.metadata.dropped ).toContain( 'c2pa' );

			const kinds = inspect( result.output ).container.segments.map(
				( s ) => s.kind
			);
			expect( kinds ).toContain( 'iso-gainmap' );
			expect( kinds ).not.toContain( 'jumbf' );

			const pixels = await decodeJpeg( result.output.slice().buffer );
			expect( [ pixels.width, pixels.height ] ).toEqual( [ 64, 48 ] );
		}
	);

	it( 'keeps HDR XMP (hdrgm, Container directory) even in strip mode', async () => {
		const result = await optimize(
			fixture( 'ultrahdr.jpg' ),
			options( 'strip' ),
			codecs
		);
		expect( result.metadata.kept ).toEqual(
			expect.arrayContaining( [
				'xmp:hdrgm:Version',
				'xmp:Container:Directory',
			] )
		);
		expect( result.metadata.kept ).not.toContain( 'xmp:dc:rights' );
	} );

	it( 'drops the gain map and everything describing it when MPF is wrong', async () => {
		const broken = fixture( 'ultrahdr.jpg' ).slice();
		const mpfAt =
			inspect( broken ).container.segments.find(
				( s ) => s.kind === 'mpf'
			).offset + 8;
		broken[ mpfAt + 50 + 16 + 11 ] += 1; // Gain-map offset now misses its SOI.

		const result = await optimize( broken, options(), codecs );
		expect( result.outcome ).toBe( 'optimized' );
		expect( result.metadata.notes ).toContain( 'HDR gain map removed' );
		expect( result.metadata.dropped ).toEqual(
			expect.arrayContaining( [ 'gain-map', 'mpf', 'iso-gainmap' ] )
		);

		const after = inspect( result.output );
		expect( after.gainMap ).toBe( false );
		expect( after.container.trailing ).toHaveLength( 0 );
		expect(
			result.metadata.kept.some( ( k ) => k.startsWith( 'xmp:hdrgm' ) )
		).toBe( false );
	} );

	it( 'rejects MPF headers whose TIFF magic is not 42', () => {
		const broken = fixture( 'ultrahdr.jpg' ).slice();
		const mpfAt =
			inspect( broken ).container.segments.find(
				( s ) => s.kind === 'mpf'
			).offset + 8;
		broken[ mpfAt + 2 ] = 0;
		broken[ mpfAt + 3 ] = 0;
		expect( planGainMap( inspect( broken ) ) ).toBeNull();
	} );
} );

describe.runIf( SAMPLES )( 'Ultra HDR real samples', () => {
	it.each( [ 'PXL_20260727_154929876.jpg', 'PXL_20250120_012210556~2.jpg' ] )(
		'%s keeps its gain map',
		async ( name ) => {
			const source = sample( name );
			const result = await optimize( source, options(), codecs );

			expect( result.outcome ).toBe( 'optimized' );
			expectGainMapCarried( source, result.output );
			expect( result.metadata.notes ).toContain( 'GPS location removed' );
			expect( result.outputBytes ).toBeLessThan( source.length * 0.7 );
		}
	);
} );
