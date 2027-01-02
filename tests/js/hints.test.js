import { describe, expect, it } from 'vitest';

import { createHints } from '../../src/runner/hints';

const encoding = ( mime, quality, score ) => ( {
	encoding: { mime, lossy: true, quality, score },
} );

describe( 'createHints', () => {
	it( 'keeps the last quality and score of each format, per job', () => {
		const hints = createHints();
		hints.learn( 1, {
			...encoding( 'image/jpeg', 70, 78 ),
			versions: { webp: encoding( 'image/webp', 81, 79.5 ) },
		} );
		hints.learn( 1, encoding( 'image/jpeg', 60, 66 ) );
		expect( hints.of( 1 ) ).toEqual( {
			jpeg: { quality: 60, score: 66 },
			webp: { quality: 81, score: 79.5 },
		} );
		expect( hints.of( 2 ) ).toBeUndefined();
	} );

	it( 'learns nothing from files without a score', () => {
		const hints = createHints();
		hints.learn( 1, encoding( 'image/jpeg', 82 ) );
		hints.learn( 1, { outcome: 'failed', reason: 'corrupt' } );
		expect( hints.of( 1 ) ).toBeUndefined();
	} );

	it( 'forgets old jobs', () => {
		const hints = createHints();
		for ( let job = 1; job <= 21; job++ ) {
			hints.learn( job, encoding( 'image/jpeg', 70, 78 ) );
		}
		expect( hints.of( 1 ) ).toBeUndefined();
		expect( hints.of( 2 ) ).toBeDefined();
		expect( hints.of( 21 ) ).toBeDefined();
	} );
} );
