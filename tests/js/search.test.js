import fs from 'node:fs';
import path from 'node:path';
import { beforeAll, describe, expect, it } from 'vitest';

import { CodecError } from '../../src/codecs';
import {
	LEVELS,
	PNG_QUALITY,
	targetScore,
	typicalQuality,
} from '../../src/worker/levels';
import { sample } from '../../src/worker/sample';
import { createSearch, nextQuality } from '../../src/worker/search';
import { nodeCodecs } from './node-codecs';

const image = ( width, height ) => ( {
	width,
	height,
	data: new Uint8ClampedArray( width * height * 4 ).fill( 255 ),
} );

describe( 'levels', () => {
	it( 'asks for less the larger an image is, down to a floor', () => {
		for ( const [ level, score ] of Object.entries( LEVELS ) ) {
			expect( targetScore( level, 300, 200 ) ).toBe( score );
			expect( targetScore( level, 768, 512 ) ).toBe( score );
			expect( targetScore( level, 1024, 1536 ) ).toBe( score - 14 );
			expect( PNG_QUALITY[ level ] ).toBeGreaterThan( 0 );
		}
		expect( targetScore( 'high', 8000, 6000 ) ).toBe( 50 );
		expect( targetScore( 'low', 8000, 6000 ) ).toBe( 40 );
	} );

	it( 'knows the quality a score usually needs', () => {
		expect( typicalQuality( 'jpeg', 80 ) ).toBe( 77 );
		expect( typicalQuality( 'jpeg', 75 ) ).toBe( 71 );
		expect( typicalQuality( 'webp', 80 ) ).toBe( 85 );
		// Outside the table it goes on in a straight line.
		expect( typicalQuality( 'jpeg', 20 ) ).toBe( 14 );
		expect( typicalQuality( 'jpeg', 95 ) ).toBe( 96.5 );
	} );
} );

describe( 'sample', () => {
	it( 'leaves images up to a megapixel whole', () => {
		const small = image( 1024, 1024 );
		expect( sample( small ) ).toBe( small );
		// Too narrow for an area.
		const strip = image( 8000, 200 );
		expect( sample( strip ) ).toBe( strip );
	} );

	it( 'joins areas that start on JPEG blocks', () => {
		const large = image( 1600, 900 );
		// Each pixel says where it came from.
		for ( let y = 0; y < 900; y++ ) {
			for ( let x = 0; x < 1600; x++ ) {
				const i = ( y * 1600 + x ) * 4;
				large.data[ i ] = x % 16;
				large.data[ i + 1 ] = y % 16;
			}
		}
		const areas = sample( large );
		expect( [ areas.width, areas.height ] ).toEqual( [ 768, 768 ] );
		for ( const [ x, y ] of [
			[ 0, 0 ],
			[ 256, 512 ],
			[ 700, 301 ],
			[ 767, 767 ],
		] ) {
			const i = ( y * 768 + x ) * 4;
			expect( areas.data[ i ] ).toBe( x % 16 );
			expect( areas.data[ i + 1 ] ).toBe( y % 16 );
		}
	} );
} );

/**
 * Codecs whose score is a function of quality, without real pixels.
 *
 * @param {(quality: number) => number} curve
 * @param {ImageData}                   pixels
 */
function fakeCodecs( curve, pixels ) {
	const tried = [];
	return {
		tried,
		encode: async ( of, quality ) => {
			tried.push( { quality, width: of.width } );
			return new Uint8Array( quality * 10 ).fill( quality );
		},
		codecs: {
			decode: async ( bytes ) => ( { ...pixels, quality: bytes[ 0 ] } ),
			scorer: async () => ( copy ) => curve( copy.quality ),
		},
	};
}

describe( 'createSearch', () => {
	const small = image( 300, 200 );

	it( 'keeps the first try when it is close enough', async () => {
		const { codecs, encode, tried } = fakeCodecs( () => 79, small );
		const found = await createSearch( small, codecs )( 'jpeg', 80, encode );
		expect( found ).toMatchObject( { quality: 77, score: 79 } );
		expect( found.bytes ).toHaveLength( 770 );
		expect( tried ).toHaveLength( 1 );
	} );

	it.each( [
		[ 'easy', ( q ) => 40 + q * 0.7 ],
		[ 'hard', ( q ) => q - 15 ],
		// Flat, then steep: one step down goes much too far.
		[ 'bent', ( q ) => ( q < 70 ? 30 + q / 4 : 47.5 + ( q - 70 ) * 2.5 ) ],
	] )( 'finds the quality of an image that is %s', async ( name, curve ) => {
		for ( const target of [ 60, 70 ] ) {
			const { codecs, encode, tried } = fakeCodecs( curve, small );
			const search = createSearch( small, codecs );
			const { score } = await search( 'webp', target, encode );
			expect( Math.abs( score - target ) ).toBeLessThanOrEqual( 2.5 );
			expect( tried.length ).toBeLessThanOrEqual( 5 );
		}
	} );

	it( 'takes the best it can get when the target is out of reach', async () => {
		const { codecs, encode } = fakeCodecs( ( q ) => q / 2, small );
		const found = await createSearch( small, codecs )( 'jpeg', 80, encode );
		expect( found ).toMatchObject( { quality: 92, score: 46 } );
	} );

	it( 'never goes under the lowest quality', async () => {
		const { codecs, encode } = fakeCodecs( () => 99, small );
		const found = await createSearch( small, codecs )( 'jpeg', 60, encode );
		expect( found.quality ).toBe( 20 );
	} );

	it( 'stops when only a larger file could be good enough', async () => {
		const { codecs, encode, tried } = fakeCodecs( ( q ) => q - 15, small );
		await createSearch( small, codecs )( 'jpeg', 80, encode, 700 );
		expect( tried ).toHaveLength( 1 );
	} );

	it( 'starts from what another size of the image found', async () => {
		const { codecs, encode, tried } = fakeCodecs( ( q ) => q - 15, small );
		const search = createSearch( small, codecs, {
			jpeg: { quality: 90, score: 75 },
		} );
		await search( 'jpeg', 75, encode );
		expect( tried ).toEqual( [ { quality: 90, width: 300 } ] );
	} );

	it( 'works without scores, and says so', async () => {
		const { encode, tried } = fakeCodecs( () => 0, small );
		const codecs = {
			scorer: async () => {
				throw new Error( 'no SIMD' );
			},
			decode: async () => small,
		};
		const found = await createSearch( small, codecs )( 'jpeg', 80, encode );
		expect( found ).toMatchObject( {
			quality: 77,
			score: null,
			error: 'no SIMD',
		} );
		expect( tried ).toHaveLength( 1 );
	} );

	it( 'passes codec errors on', async () => {
		const { codecs } = fakeCodecs( () => 0, small );
		const broken = async () => {
			throw new CodecError( 'encode-failed', 'boom' );
		};
		await expect(
			createSearch( small, codecs )( 'jpeg', 80, broken )
		).rejects.toThrow( 'encode-failed' );
	} );
} );

describe( 'nextQuality', () => {
	it( 'goes between the closest tries around the target', () => {
		const tries = [
			{ quality: 40, score: 50 },
			{ quality: 60, score: 60 },
			{ quality: 80, score: 90 },
		];
		expect( nextQuality( tries, 75, 'jpeg' ) ).toBe( 70 );
	} );
} );

describe( 'with the real codecs', () => {
	const codecs = nodeCodecs();
	const encode = {
		jpeg: ( pixels, quality ) => codecs.jpeg( null, { quality, pixels } ),
		webp: ( pixels, quality ) => codecs.encodeWebp( pixels, { quality } ),
	};
	let photo;
	beforeAll( async () => {
		photo = await codecs.decode(
			new Uint8Array(
				fs.readFileSync(
					path.resolve( import.meta.dirname, '../fixtures/photo.jpg' )
				)
			),
			'jpeg'
		);
	} );

	it( 'scores 100 for the same pixels and less for worse copies', async () => {
		const score = await codecs.scorer( photo, false );
		expect( score( photo ) ).toBeCloseTo( 100, 3 );
		const scores = [];
		for ( const quality of [ 90, 60, 30 ] ) {
			scores.push(
				score(
					await codecs.decode(
						await encode.jpeg( photo, quality ),
						'jpeg'
					)
				)
			);
		}
		expect( scores[ 0 ] ).toBeGreaterThan( scores[ 1 ] );
		expect( scores[ 1 ] ).toBeGreaterThan( scores[ 2 ] );
		expect( () => score( image( 10, 10 ) ) ).toThrow( 'another size' );
	} );

	it.each( [ 'jpeg', 'webp' ] )(
		'reaches the target for the whole %s, not only its sample areas',
		async ( format ) => {
			const found = await createSearch( photo, codecs )(
				format,
				70,
				encode[ format ]
			);
			const score = await codecs.scorer( photo, false );
			const whole = score( await codecs.decode( found.bytes, format ) );
			expect( Math.abs( whole - 70 ) ).toBeLessThanOrEqual( 5 );
		}
	);
} );
