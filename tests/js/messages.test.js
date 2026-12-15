import { afterEach, describe, expect, it } from 'vitest';

import {
	versionReasonText,
	versionText,
	fileText,
	reasonText,
	setLimits,
	summaryText,
} from '../../src/admin/media/messages';

const file = ( changes = {} ) => ( {
	key: '2026/11/photo-300x200.jpg',
	sizeNames: [ 'medium' ],
	bytes: 1200 * 1024,
	eligible: true,
	reason: null,
	optimized: null,
	...changes,
} );

describe( 'summaryText', () => {
	const totals = ( changes = {} ) => ( {
		files: 6,
		eligible: 6,
		optimized: 0,
		sourceBytes: 0,
		optimizedBytes: 0,
		originals: 0,
		restorable: 0,
		...changes,
	} );

	it( 'says what Restore does for an image edited after optimizing', () => {
		expect(
			summaryText( {
				totals: totals( { originals: 6, restorable: 6 } ),
				files: [ file() ],
			} )
		).toBe(
			'Not optimized since it was edited. Restoring puts back the files from before the edit; the edited image stays.'
		);
		expect( summaryText( { totals: totals(), files: [ file() ] } ) ).toBe(
			'Not optimized.'
		);
	} );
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

describe( 'versionText', () => {
	const optimized = {
		optimized: { source_bytes: 1000 * 1024, optimized_bytes: 600 * 1024 },
	};

	it( 'shows the version against the file before optimization', () => {
		const copied = file( {
			...optimized,
			versions: { webp: { bytes: 400 * 1024, lossy: true, quality: 80 } },
		} );
		expect( versionText( copied ) ).toMatch(
			/^WebP version: 400 kB \(−60%\), lossy, quality 80$/
		);
		expect( versionText( copied, { status: 'done' } ) ).toMatch(
			/^WebP version: 400 kB \(−60%\), lossy/
		);
	} );

	it( 'measures a file kept as it was against its current size', () => {
		const kept = file( {
			bytes: 1000 * 1024,
			versions: { webp: { bytes: 900 * 1024, lossy: false } },
		} );
		expect( versionText( kept ) ).toMatch(
			/^WebP version: 900 kB \(−10%\), lossless$/
		);
	} );

	it( 'says why the last run made no version', () => {
		expect(
			versionText( file( optimized ), {
				status: 'done',
				versions: {
					webp: { status: 'skipped', reason: 'not-smaller' },
				},
			} )
		).toBe( 'No WebP version: not smaller than the file' );
		expect(
			versionText( file(), {
				status: 'skipped',
				reason: 'not-smaller',
				versions: { webp: { status: 'skipped', reason: 'offloaded' } },
			} )
		).toBe( 'No WebP version: the image is served from cloud storage' );
	} );

	it( 'says nothing without a version, or while the file waits', () => {
		expect( versionText( file( optimized ) ) ).toBe( '' );
		expect(
			versionText( file( { versions: { webp: { bytes: 1024 } } } ), {
				status: 'waiting',
			} )
		).toBe( '' );
	} );
} );

describe( 'versionReasonText', () => {
	it( 'explains version reasons, and falls back to file reasons', () => {
		expect( versionReasonText( 'too-large-for-webp' ) ).toMatch(
			/^over 16.383 pixels wide or high/
		);
		expect( versionReasonText( 'encode-failed' ) ).toBe(
			'file could not be compressed'
		);
		expect( versionReasonText( 'something-new' ) ).toBe( 'something-new' );
	} );
} );

describe( 'reasonText for the limits', () => {
	afterEach( () => setLimits( null ) );

	it( 'names each limit when the page gives it', () => {
		setLimits( { maxBytes: 25 * 1024 * 1024, maxMegapixels: 24 } );
		expect( reasonText( 'too-many-pixels' ) ).toBe(
			'image is over the 24-megapixel limit'
		);
		expect( reasonText( 'too-large-bytes' ) ).toMatch(
			/^file is over the 25\sMB limit$/
		);
	} );

	it( 'says what the full-size upload is, in the Sizes list too', () => {
		setLimits( { maxBytes: 25 * 1024 * 1024, maxMegapixels: 24 } );
		const upload = file( {
			key: '2026/11/photo.jpg',
			sizeNames: [ 'original_image' ],
			eligible: false,
			reason: 'too-many-pixels',
		} );
		const expected =
			'the full-size upload, not shown on the site, is over the 24-megapixel limit';
		expect( fileText( upload ) ).toBe( expected );
		expect(
			fileText( upload, {
				status: 'skipped',
				reason: 'too-many-pixels',
			} )
		).toBe( `Not replaced: ${ expected }` );
		// A file that is also another size is not only the upload.
		expect(
			reasonText( 'too-many-pixels', [ 'original_image', 'full' ] )
		).toBe( 'image is over the 24-megapixel limit' );
	} );

	it( 'keeps the general words without limits', () => {
		expect( reasonText( 'too-many-pixels', [ 'original_image' ] ) ).toBe(
			'image is over the pixel limit'
		);
		expect( reasonText( 'too-large-bytes' ) ).toBe(
			'file is over the size limit'
		);
	} );
} );
