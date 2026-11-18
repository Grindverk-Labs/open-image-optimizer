import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';

import { CodecError } from '../../src/codecs';
import { inspect } from '../../src/formats/inspect';
import { optimize } from '../../src/worker/pipeline';
import { SAMPLES, fixture, sample } from './fixtures';
import { nodeCodecs } from './node-codecs';

const codecs = nodeCodecs();
const photo = ( ext ) =>
	new Uint8Array(
		fs.readFileSync(
			path.resolve( import.meta.dirname, `../fixtures/photo.${ ext }` )
		)
	);

describe( 'optimize with real codecs', () => {
	it.each( [ 'jpg', 'webp', 'png' ] )(
		'shrinks photo.%s without changing dimensions',
		async ( ext ) => {
			const source = photo( ext );
			const result = await optimize( source, {}, codecs );

			expect( result ).toMatchObject( {
				outcome: 'optimized',
				width: 1600,
				height: 900,
			} );
			expect( result.outputBytes ).toBeLessThan( source.length );
			expect( inspect( result.output ) ).toMatchObject( {
				width: 1600,
				height: 900,
				mime: result.mime,
			} );
		}
	);

	it( 'applies lossy PNG only when asked', async () => {
		const lossless = await optimize( photo( 'png' ), {}, codecs );
		const lossy = await optimize(
			photo( 'png' ),
			{ pngLossy: true },
			codecs
		);
		expect( lossy.outputBytes ).toBeLessThan( lossless.outputBytes / 2 );
		expect( inspect( lossy.output ).container.ihdr.colorType ).toBe( 3 ); // Palette.
	} );

	it( 'reports how the output was encoded', async () => {
		const run = async ( source, options = {} ) =>
			( await optimize( source, options, codecs ) ).encoding;
		expect( await run( photo( 'jpg' ) ) ).toEqual( {
			mime: 'image/jpeg',
			lossy: true,
			quality: 82,
		} );
		expect( await run( photo( 'webp' ) ) ).toEqual( {
			mime: 'image/webp',
			lossy: true,
			quality: 80,
		} );
		expect( await run( fixture( 'lossless.webp' ) ) ).toEqual( {
			mime: 'image/webp',
			lossy: false,
			quality: null,
		} );
		expect( await run( photo( 'png' ) ) ).toEqual( {
			mime: 'image/png',
			lossy: false,
			quality: null,
		} );
		expect(
			await run( photo( 'png' ), {
				pngLossy: true,
				quality: { png_lossy: 70 },
			} )
		).toEqual( { mime: 'image/png', lossy: true, quality: 70 } );
	} );

	it( 'encodes grayscale JPEG as one component (D6)', async () => {
		const result = await optimize(
			fixture( 'gray.jpg' ),
			{ quality: { jpeg: 60 } },
			codecs
		);
		expect( result.outcome ).toBe( 'optimized' );
		expect( inspect( result.output ).grayscale ).toBe( true );
	} );

	it( 'keeps lossless WebP lossless (D4)', async () => {
		const result = await optimize( fixture( 'lossless.webp' ), {}, codecs );
		expect( result.notes ).toContain( 'lossless WebP kept lossless' );

		const encoded = await codecs.webp( fixture( 'lossless.webp' ), {
			lossless: true,
		} );
		expect( inspect( encoded ).lossless ).toBe( true );
	} );

	it( 'keeps 16-bit PNG at 16 bits when lossless', async () => {
		const encoded = await codecs.png( fixture( 'rgb16.png' ), {} );
		expect( inspect( encoded ).container.ihdr.bitDepth ).toBe( 16 );
	} );
} );

describe( 'skips', () => {
	it.each( [
		[ 'cmyk.jpg', 'cmyk' ],
		[ 'animated.png', 'animated' ],
		[ 'animated.webp', 'animated' ],
		[ 'not-supported.gif', 'unsupported-format' ],
	] )( '%s → %s', async ( name, reason ) => {
		expect( await optimize( fixture( name ), {}, codecs ) ).toMatchObject( {
			outcome: 'skipped',
			reason,
		} );
	} );

	it( 'checks the byte limit before parsing', async () => {
		const result = await optimize(
			photo( 'jpg' ),
			{ limits: { maxBytes: 1000 } },
			codecs
		);
		expect( result ).toMatchObject( {
			outcome: 'skipped',
			reason: 'too-large-bytes',
			width: 0,
		} );
	} );

	it( 'checks the megapixel limit from the header', async () => {
		const result = await optimize(
			photo( 'jpg' ),
			{ limits: { maxMegapixels: 1 } },
			codecs
		);
		expect( result ).toMatchObject( {
			outcome: 'skipped',
			reason: 'too-many-pixels',
			width: 1600,
		} );
	} );

	it( 'never returns a larger file', async () => {
		const source = fixture( 'orient-1.jpg' );
		const bigger = { jpeg: async () => fixture( 'progressive.jpg' ) };
		const result = await optimize( source, {}, bigger );
		expect( result ).toMatchObject( {
			outcome: 'skipped',
			reason: 'not-smaller',
		} );
		expect( result.output ).toBeUndefined();
	} );
} );

describe( 'failures', () => {
	it( 'reports corrupt input', async () => {
		const result = await optimize(
			fixture( 'lossy.webp' ).subarray( 0, 20 ),
			{},
			codecs
		);
		expect( result ).toMatchObject( {
			outcome: 'failed',
			reason: 'corrupt',
		} );
	} );

	it( 'reports codec failures by stage', async () => {
		const broken = {
			jpeg: async () => {
				throw new CodecError(
					'decode-failed',
					new Error( 'bad huffman' )
				);
			},
		};
		expect(
			await optimize( fixture( 'orient-1.jpg' ), {}, broken )
		).toMatchObject( {
			outcome: 'failed',
			reason: 'decode-failed',
		} );
	} );

	it( 'rejects output with different dimensions', async () => {
		const resized = { jpeg: async () => photo( 'jpg' ) }; // 1600×900, not 64×48.
		const result = await optimize( fixture( 'orient-1.jpg' ), {}, resized );
		expect( result ).toMatchObject( {
			outcome: 'failed',
			reason: 'verify-failed',
		} );
	} );
} );

describe.runIf( SAMPLES )( 'real samples', () => {
	it( 'optimizes a Pixel photo', async () => {
		const result = await optimize(
			sample( 'PXL_20260320_131212691.jpg' ),
			{},
			codecs
		);
		expect( result ).toMatchObject( {
			outcome: 'optimized',
			width: 4032,
			height: 2268,
		} );
	}, 60000 );

	it( 'skips the 44.8 MP image by default', async () => {
		const result = await optimize(
			sample( 'portraits-of-modern-dairy-bT1brkJbOgQ-unsplash.jpg' ),
			{},
			codecs
		);
		expect( result ).toMatchObject( {
			outcome: 'skipped',
			reason: 'too-many-pixels',
		} );
	} );
} );
