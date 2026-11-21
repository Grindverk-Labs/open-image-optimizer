import { describe, expect, it } from 'vitest';

import {
	addFile,
	emptyRun,
	runMessage,
} from '../../src/admin/runner/run-summary';

const done = ( source, optimized ) => ( {
	status: 'done',
	source_bytes: source,
	optimized_bytes: optimized,
} );

describe( 'runMessage', () => {
	it( 'counts images, not files, and only this run', () => {
		const run = emptyRun();
		addFile( run, { jobId: 1, attachmentId: 10 }, done( 300000, 100000 ) );
		addFile( run, { jobId: 1, attachmentId: 10 }, done( 200000, 100000 ) );
		addFile( run, { jobId: 2, attachmentId: 11 }, { status: 'skipped' } );
		expect( runMessage( run, new Set() ) ).toBe(
			'Image optimization finished: 2 images, 293 kB saved.'
		);
		expect( runMessage( emptyRun(), new Set( [ 3 ] ) ) ).toBe( '' );
	} );

	it( 'has a singular', () => {
		const run = addFile(
			emptyRun(),
			{ jobId: '4', attachmentId: '12' },
			{ status: 'failed' }
		);
		expect( runMessage( run, new Set() ) ).toBe(
			'Image optimization finished: 1 image, 0 kB saved.'
		);
	} );

	it( 'leaves a run of jobs a panel announces to the panel', () => {
		const run = emptyRun();
		addFile( run, { jobId: '5', attachmentId: 13 }, done( 2000, 1000 ) );
		expect( runMessage( run, new Set( [ 5 ] ) ) ).toBe( '' );
		addFile( run, { jobId: 6, attachmentId: 14 }, done( 2000, 1000 ) );
		expect( runMessage( run, new Set( [ 5 ] ) ) ).toMatch(
			/^Image optimization finished: 2 images, /
		);
	} );
} );
