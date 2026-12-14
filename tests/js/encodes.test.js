import { describe, expect, it } from 'vitest';

import {
	outputName,
	outputsOf,
	qualityKey,
	resultText,
	sideName,
} from '../../src/admin/media/compare/encodes';

const lossy = ( quality, mime = 'image/jpeg' ) => ( {
	mime,
	lossy: true,
	quality,
} );

const jpeg = {
	mime: 'image/jpeg',
	outcome: 'optimized',
	encoding: lossy( 82 ),
	versions: {
		webp: {
			outcome: 'optimized',
			encoding: lossy( 80, 'image/webp' ),
		},
	},
};

const blob = ( bytes ) => ( { size: bytes } );

describe( 'outputs and qualities', () => {
	it( 'offers the file and each version the run makes', () => {
		expect( outputsOf( jpeg ) ).toEqual( [ 'file', 'webp' ] );
		expect( outputsOf( { ...jpeg, versions: undefined } ) ).toEqual( [
			'file',
		] );
		expect( outputName( jpeg, 'file' ) ).toBe( 'JPEG' );
		expect( outputName( jpeg, 'webp' ) ).toBe( 'WebP version' );
	} );

	it( 'names the optimized side by its format', () => {
		expect( sideName( jpeg, 'file' ) ).toBe( 'Optimized JPEG' );
		expect( sideName( { mime: 'image/png' }, 'file' ) ).toBe(
			'Optimized PNG'
		);
		expect( sideName( jpeg, 'webp' ) ).toBe( 'WebP version' );
		expect( sideName( {}, 'file' ) ).toBe( 'Optimized' );
	} );

	it( 'names the quality setting of each lossy output', () => {
		expect( qualityKey( jpeg, 'file' ) ).toBe( 'jpeg' );
		expect( qualityKey( jpeg, 'webp' ) ).toBe( 'webp' );
		const png = {
			mime: 'image/png',
			encoding: lossy( 80, 'image/png' ),
		};
		expect( qualityKey( png, 'file' ) ).toBe( 'png_lossy' );
		const webp = {
			mime: 'image/webp',
			encoding: lossy( 80, 'image/webp' ),
		};
		expect( qualityKey( webp, 'file' ) ).toBe( 'webp' );
	} );

	it( 'has no quality for lossless or unencoded outputs', () => {
		const png = {
			mime: 'image/png',
			encoding: { mime: 'image/png', lossy: false, quality: null },
			versions: {
				webp: {
					outcome: 'optimized',
					encoding: {
						mime: 'image/webp',
						lossy: false,
						quality: null,
					},
				},
			},
		};
		expect( qualityKey( png, 'file' ) ).toBeNull();
		expect( qualityKey( png, 'webp' ) ).toBeNull();
		// A gain-map JPEG: the version was never encoded.
		const hdr = {
			...jpeg,
			versions: { webp: { outcome: 'skipped', reason: 'gain-map' } },
		};
		expect( qualityKey( hdr, 'webp' ) ).toBeNull();
		expect( qualityKey( { mime: 'image/jpeg' }, 'file' ) ).toBeNull();
	} );
} );

describe( 'resultText', () => {
	const result = {
		report: jpeg,
		file: blob( 500 * 1024 ),
		versions: { webp: blob( 400 * 1024 ) },
	};

	it( 'says the size and saving of the output shown', () => {
		expect( resultText( result, 'file', 1000 * 1024 ) ).toBe(
			'JPEG, lossy, quality 82: 500 kB (−50%).'
		);
		expect( resultText( result, 'webp', 1000 * 1024 ) ).toBe(
			'WebP version, lossy, quality 80: 400 kB (−60%).'
		);
	} );

	it( 'says why an output has none', () => {
		const none = {
			report: {
				...jpeg,
				outcome: 'skipped',
				reason: 'not-smaller',
				versions: {
					webp: {
						outcome: 'skipped',
						reason: 'not-smaller',
						encoding: lossy( 95, 'image/webp' ),
					},
				},
			},
			file: null,
			versions: {},
		};
		expect( resultText( none, 'webp', 1000 ) ).toBe(
			'WebP version, lossy, quality 95: not smaller than the file.'
		);
		expect( resultText( none, 'file', 1000 ) ).toMatch(
			/^JPEG, lossy, quality 82: .+\.$/
		);
	} );
} );
