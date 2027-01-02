import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';

import { CodecError } from '../../src/codecs';
import { inspect } from '../../src/formats/inspect';
import { targetScore } from '../../src/worker/levels';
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

	it( 'encodes grayscale JPEG as one component', async () => {
		const result = await optimize(
			fixture( 'gray.jpg' ),
			{ quality: { jpeg: 60 } },
			codecs
		);
		expect( result.outcome ).toBe( 'optimized' );
		expect( inspect( result.output ).grayscale ).toBe( true );
	} );

	it( 'keeps lossless WebP lossless', async () => {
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

describe( 'with a quality level', () => {
	it( 'finds the quality of a JPEG and its WebP version', async () => {
		const sizes = [];
		for ( const level of [ 'high', 'low' ] ) {
			const result = await optimize(
				photo( 'jpg' ),
				{ level, targets: [ 'webp' ] },
				codecs
			);
			expect( result ).toMatchObject( {
				outcome: 'optimized',
				notes: [],
				encoding: { mime: 'image/jpeg', lossy: true },
				versions: { webp: { encoding: { lossy: true }, notes: [] } },
			} );
			const target = targetScore( level, 1600, 900 );
			for ( const { quality, score } of [
				result.encoding,
				result.versions.webp.encoding,
			] ) {
				expect( Number.isInteger( quality ) ).toBe( true );
				expect( score ).toBeGreaterThanOrEqual( target - 2.5 );
				// Better than asked only where the search goes no lower.
				expect( score <= target + 2.5 || quality === 20 ).toBe( true );
			}
			sizes.push( result.outputBytes );
		}
		expect( sizes[ 1 ] ).toBeLessThan( sizes[ 0 ] );
	} );

	it( 'applies to lossy WebP and PNG, and leaves lossless files lossless', async () => {
		const level = { level: 'high' };
		const webpFile = await optimize( photo( 'webp' ), level, codecs );
		expect( webpFile.encoding.score ).toBeGreaterThan( 50 );

		const lossless = await optimize(
			fixture( 'lossless.webp' ),
			level,
			codecs
		);
		expect( lossless.encoding ).toEqual( {
			mime: 'image/webp',
			lossy: false,
			quality: null,
		} );

		const png = await optimize(
			fixture( 'rgb8.png' ),
			{ ...level, pngLossy: true },
			codecs
		);
		expect( png.encoding.quality ).toBe( 90 );
	} );

	it( 'still optimizes when nothing can be scored, and notes it', async () => {
		const result = await optimize(
			photo( 'jpg' ),
			{ level: 'high' },
			{
				...codecs,
				scorer: async () => {
					throw new Error( 'no SIMD' );
				},
			}
		);
		expect( result.outcome ).toBe( 'optimized' );
		expect( result.encoding ).not.toHaveProperty( 'score' );
		expect( result.notes ).toEqual( [ 'quality not measured: no SIMD' ] );
	} );
} );

describe( 'versions in another format (WebP)', () => {
	const webp = { targets: [ 'webp' ] };

	it( 'makes a smaller WebP of a JPEG without changing the JPEG', async () => {
		const plain = await optimize( photo( 'jpg' ), {}, codecs );
		const result = await optimize( photo( 'jpg' ), webp, codecs );
		expect( result.output ).toEqual( plain.output );

		const version = result.versions.webp;
		expect( version ).toMatchObject( {
			outcome: 'optimized',
			mime: 'image/webp',
			encoding: { mime: 'image/webp', lossy: true, quality: 80 },
		} );
		expect( inspect( version.output ) ).toMatchObject( {
			format: 'webp',
			width: 1600,
			height: 900,
		} );
		expect( version.outputBytes ).toBe( version.output.length );
		expect( version.outputBytes ).toBeLessThan( result.outputBytes );
	} );

	it( 'makes PNG versions lossless unless the run is lossy', async () => {
		const result = await optimize( photo( 'png' ), webp, codecs );
		const version = result.versions.webp;
		expect( version.encoding ).toEqual( {
			mime: 'image/webp',
			lossy: false,
			quality: null,
		} );
		const original = await codecs.decode( photo( 'png' ), 'png' );
		const copied = await codecs.decode( version.output, 'webp' );
		expect(
			Buffer.from( copied.data ).equals( Buffer.from( original.data ) )
		).toBe( true );

		const lossy = await optimize(
			photo( 'png' ),
			{ ...webp, pngLossy: true },
			codecs
		);
		expect( lossy.versions.webp.encoding ).toEqual( {
			mime: 'image/webp',
			lossy: true,
			quality: 80,
		} );
		expect( lossy.versions.webp.outputBytes ).toBeLessThan(
			version.outputBytes
		);
	} );

	it( 'makes none for WebP sources or without targets', async () => {
		expect(
			( await optimize( photo( 'webp' ), webp, codecs ) ).versions
		).toBeUndefined();
		expect(
			( await optimize( photo( 'jpg' ), {}, codecs ) ).versions
		).toBeUndefined();
	} );

	it.each( [
		[ 'ultrahdr.jpg', 'gain-map' ],
		[ 'orient-6.jpg', 'orientation' ],
	] )( '%s gets no version: %s', async ( name, reason ) => {
		const result = await optimize( fixture( name ), webp, codecs );
		expect( result.outcome ).toBe( 'optimized' );
		expect( result.versions.webp ).toMatchObject( {
			outcome: 'skipped',
			reason,
		} );
		expect( result.versions.webp.output ).toBeUndefined();
	} );

	it( 'skips images wider than WebP allows', async () => {
		// orient-1.jpg with its SOF0 width set to 16400.
		const source = fixture( 'orient-1.jpg' ).slice();
		const sof = source.findIndex(
			( v, i ) => v === 0xff && source[ i + 1 ] === 0xc0
		);
		new DataView( source.buffer ).setUint16( sof + 7, 16400 );
		const same = {
			jpeg: async () => source,
			decode: async () => null,
		};
		const result = await optimize( source, webp, same );
		expect( result.width ).toBe( 16400 );
		expect( result.versions.webp ).toMatchObject( {
			outcome: 'skipped',
			reason: 'too-large-for-webp',
		} );
	} );

	it( 'keeps a version only if smaller than the file served without it', async () => {
		// Against the optimized JPEG.
		const result = await optimize(
			photo( 'jpg' ),
			{ ...webp, quality: { jpeg: 10, webp: 100 } },
			codecs
		);
		expect( result.outcome ).toBe( 'optimized' );
		expect( result.versions.webp ).toMatchObject( {
			outcome: 'skipped',
			reason: 'not-smaller',
		} );
		expect( result.versions.webp.output ).toBeUndefined();

		// Against the source, when the JPEG wasn't made smaller.
		const unchanged = await optimize(
			photo( 'jpg' ),
			{ ...webp, quality: { jpeg: 100 } },
			codecs
		);
		expect( unchanged.reason ).toBe( 'not-smaller' );
		expect( unchanged.versions.webp.outcome ).toBe( 'optimized' );
		expect( unchanged.versions.webp.outputBytes ).toBeLessThan(
			unchanged.sourceBytes
		);
	} );

	it( 'makes only the versions of a file left as it is', async () => {
		let encodedJpeg = false;
		const watching = {
			...codecs,
			jpeg: async ( ...args ) => {
				encodedJpeg = true;
				return codecs.jpeg( ...args );
			},
		};
		const source = photo( 'jpg' );
		const result = await optimize(
			source,
			{ ...webp, versionsOnly: true, servedBytes: source.length },
			watching
		);
		expect( encodedJpeg ).toBe( false );
		expect( result ).toMatchObject( {
			outcome: 'skipped',
			reason: 'versions-only',
			outputBytes: 0,
		} );
		expect( result.output ).toBeUndefined();
		expect( result.versions.webp ).toMatchObject( {
			outcome: 'optimized',
			encoding: { mime: 'image/webp', lossy: true, quality: 80 },
		} );
		expect( inspect( result.versions.webp.output ) ).toMatchObject( {
			width: 1600,
			height: 900,
		} );

		// Measured against the file served now, not the source given.
		const tiny = await optimize(
			source,
			{ ...webp, versionsOnly: true, servedBytes: 1000 },
			codecs
		);
		expect( tiny.versions.webp ).toMatchObject( {
			outcome: 'skipped',
			reason: 'not-smaller',
		} );
	} );

	it( 'a failed version leaves the file alone', async () => {
		const failing = {
			...codecs,
			encodeWebp: async () => {
				throw new CodecError( 'encode-failed', new Error( 'boom' ) );
			},
		};
		const failed = await optimize( photo( 'jpg' ), webp, failing );
		expect( failed.outcome ).toBe( 'optimized' );
		expect( failed.versions.webp ).toMatchObject( {
			outcome: 'failed',
			reason: 'encode-failed',
		} );

		const wrongSize = {
			...codecs,
			encodeWebp: async () => fixture( 'lossy.webp' ),
		};
		const result = await optimize( photo( 'jpg' ), webp, wrongSize );
		expect( result.outcome ).toBe( 'optimized' );
		expect( result.versions.webp ).toMatchObject( {
			outcome: 'failed',
			reason: 'verify-failed',
		} );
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
		const bigger = {
			...codecs,
			jpeg: async () => fixture( 'progressive.jpg' ),
		};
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
			decode: async () => {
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
		// 1600×900, not 64×48.
		const resized = { ...codecs, jpeg: async () => photo( 'jpg' ) };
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
