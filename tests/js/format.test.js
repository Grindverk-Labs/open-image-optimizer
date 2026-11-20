import { describe, expect, it } from 'vitest';

import { fileText } from '../../src/admin/media/format';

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
