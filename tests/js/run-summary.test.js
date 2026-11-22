import { describe, expect, it } from 'vitest';

import {
	addFile,
	emptyRun,
	runMessage,
} from '../../src/admin/runner/run-summary';

const nothing = () => ( { jobs: new Set(), runs: new Set() } );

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
		expect( runMessage( run, nothing() ) ).toBe(
			'Image optimization finished: 2 images, 293 kB saved.'
		);
		expect( runMessage( emptyRun(), nothing() ) ).toBe( '' );
	} );

	it( 'has a singular', () => {
		const run = addFile(
			emptyRun(),
			{ jobId: '4', attachmentId: '12' },
			{ status: 'failed' }
		);
		expect( runMessage( run, nothing() ) ).toBe(
			'Image optimization finished: 1 image, 0 kB saved.'
		);
	} );

	it( 'leaves a run of jobs a panel announces to the panel', () => {
		const run = emptyRun();
		addFile( run, { jobId: '5', attachmentId: 13 }, done( 2000, 1000 ) );
		expect(
			runMessage( run, { jobs: new Set( [ 5 ] ), runs: new Set() } )
		).toBe( '' );
		addFile( run, { jobId: 6, attachmentId: 14 }, done( 2000, 1000 ) );
		expect(
			runMessage( run, { jobs: new Set( [ 5 ] ), runs: new Set() } )
		).toMatch( /^Image optimization finished: 2 images, / );
	} );

	it( 'leaves a bulk run to the Bulk page', () => {
		const run = emptyRun();
		addFile(
			run,
			{ jobId: 7, runId: '3', attachmentId: 15 },
			done( 2000, 1000 )
		);
		addFile(
			run,
			{ jobId: 8, runId: 3, attachmentId: 16 },
			done( 2000, 1000 )
		);
		const bulkPage = { jobs: new Set(), runs: new Set( [ 3 ] ) };
		expect( runMessage( run, bulkPage ) ).toBe( '' );
		// An upload optimized meanwhile is not the run's.
		addFile( run, { jobId: 9, runId: 0, attachmentId: 17 }, done( 10, 5 ) );
		expect( runMessage( run, bulkPage ) ).toMatch(
			/^Image optimization finished: 3 images, /
		);
	} );
} );
