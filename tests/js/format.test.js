import { describe, expect, it } from 'vitest';

import {
	copyReasonText,
	copyText,
	fileText,
} from '../../src/admin/media/format';

const file = ( changes = {} ) => ( {
	key: '2026/11/photo-300x200.jpg',
	sizeNames: [ 'medium' ],
	bytes: 1200 * 1024,
	eligible: true,
	reason: null,
	optimized: null,
	...changes,
} );

describe( 'fileText', () => {
	it( 'says a size is waiting or being optimized', () => {
		expect( fileText( file(), { status: 'waiting' } ) ).toMatch(
			/^1\.2 MB, waiting$/
		);
		expect( fileText( file(), { status: 'working' } ) ).toMatch(
			/^1\.2 MB, optimizing…$/
		);
	} );

	it( 'shows the result once the size is done', () => {
		const done = file( {
			optimized: { source_bytes: 2048, optimized_bytes: 1024 },
		} );
		expect( fileText( done, { status: 'done' } ) ).toMatch(
			/^2 kB → 1 kB \(−50%\)$/
		);
		expect(
			fileText( file(), { status: 'failed', reason: 'missing' } )
		).toBe( 'Not replaced: file is missing' );
	} );

	it( 'shows the current size outside a job', () => {
		expect( fileText( file() ) ).toMatch( /^1\.2 MB$/ );
	} );
} );

describe( 'copyText', () => {
	const optimized = {
		optimized: { source_bytes: 1000 * 1024, optimized_bytes: 600 * 1024 },
	};

	it( 'shows the copy against the file before optimization', () => {
		const copied = file( {
			...optimized,
			copies: { webp: { bytes: 400 * 1024, lossy: true, quality: 80 } },
		} );
		expect( copyText( copied ) ).toMatch(
			/^WebP version: 400 kB \(−60%\), lossy, quality 80$/
		);
		expect( copyText( copied, { status: 'done' } ) ).toMatch(
			/^WebP version: 400 kB \(−60%\), lossy/
		);
	} );

	it( 'measures a file kept as it was against its current size', () => {
		const kept = file( {
			bytes: 1000 * 1024,
			copies: { webp: { bytes: 900 * 1024, lossy: false } },
		} );
		expect( copyText( kept ) ).toMatch(
			/^WebP version: 900 kB \(−10%\), lossless$/
		);
	} );

	it( 'says why the last run made no copy', () => {
		expect(
			copyText( file( optimized ), {
				status: 'done',
				copies: { webp: { status: 'skipped', reason: 'not-smaller' } },
			} )
		).toBe( 'No WebP version: not smaller than the file' );
		expect(
			copyText( file(), {
				status: 'skipped',
				reason: 'not-smaller',
				copies: { webp: { status: 'skipped', reason: 'offloaded' } },
			} )
		).toBe( 'No WebP version: the image is served from cloud storage' );
	} );

	it( 'says nothing without a copy, or while the file waits', () => {
		expect( copyText( file( optimized ) ) ).toBe( '' );
		expect(
			copyText( file( { copies: { webp: { bytes: 1024 } } } ), {
				status: 'waiting',
			} )
		).toBe( '' );
	} );
} );

describe( 'copyReasonText', () => {
	it( 'explains copy reasons, and falls back to file reasons', () => {
		expect( copyReasonText( 'too-large-for-webp' ) ).toMatch(
			/^over 16.383 pixels wide or high/
		);
		expect( copyReasonText( 'encode-failed' ) ).toBe(
			'file could not be compressed'
		);
		expect( copyReasonText( 'something-new' ) ).toBe( 'something-new' );
	} );
} );
