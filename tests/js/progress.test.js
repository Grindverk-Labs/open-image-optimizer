import { describe, expect, it } from 'vitest';

import {
	batchFraction,
	batchLeft,
	bulkFraction,
	nextShown,
	overallFraction,
	withUploads,
} from '../../src/admin/runner/progress';
import {
	mergeRunnerState,
	widgetQueueAction,
} from '../../src/admin/runner/store';

const batch = ( changes = {} ) => ( {
	id: 5,
	total: 4,
	finished: 1,
	paused: 0,
	uploads: 4,
	filesTotal: 32,
	filesFinished: 12,
	bytesSaved: 1000,
	...changes,
} );
const none = batch( {
	id: 0,
	total: 0,
	finished: 0,
	uploads: 0,
	filesTotal: 0,
	filesFinished: 0,
	bytesSaved: 0,
} );

describe( 'progress', () => {
	it( 'measures the batch by files and the bulk run by images', () => {
		expect( batchLeft( batch() ) ).toBe( true );
		expect( batchLeft( batch( { finished: 4 } ) ) ).toBe( false );
		expect( batchLeft( undefined ) ).toBe( false );
		expect( batchFraction( batch() ) ).toBe( 0.375 );
		expect( batchFraction( none ) ).toBe( 0 );
		expect( bulkFraction( { total: 200, finished: 50 } ) ).toBe( 0.25 );
		expect( bulkFraction( { total: 0, finished: 0 } ) ).toBe( 0 );
	} );

	it( 'shows one meter the batch first, then the bulk run', () => {
		const bulk = { total: 200, finished: 50, status: 'running' };
		expect( overallFraction( { batch: batch(), bulk } ) ).toBe( 0.375 );
		expect( overallFraction( { batch: none, bulk } ) ).toBe( 0.25 );
		expect( overallFraction( { batch: none, bulk: null } ) ).toBeNull();
		expect( overallFraction( null ) ).toBeNull();
	} );
} );

describe( 'withUploads', () => {
	it( 'counts files still uploading as images to come', () => {
		expect( withUploads( batch(), 0 ) ).toEqual( batch() );
		// 8 files per image so far.
		expect( withUploads( batch(), 2 ) ).toEqual(
			batch( { total: 6, uploads: 6, filesTotal: 48 } )
		);
		expect( withUploads( undefined, 2 ) ).toEqual( {
			...none,
			total: 2,
			uploads: 2,
			filesTotal: 2,
		} );
		expect( overallFraction( { batch: none, bulk: null }, 1 ) ).toBe( 0 );
	} );

	it( 'keeps a batch unfinished between two uploads', () => {
		const first = batch( { total: 1, finished: 1, uploads: 1 } );
		expect( batchLeft( first ) ).toBe( false );
		expect( batchLeft( withUploads( first, 1 ) ) ).toBe( true );
		expect( nextShown( first, withUploads( first, 1 ) ).total ).toBe( 2 );
	} );

	it( 'adopts the first job of uploads that had none yet', () => {
		const early = withUploads( none, 2 );
		const shown = nextShown( null, early, 2 );
		expect( shown.id ).toBe( 0 );
		// Uploads finishing before the first claim returns must not show "0 images".
		expect( nextShown( shown, none, 0 ) ).toBeNull();
		const finished = batch( { id: 9, total: 2, finished: 2 } );
		expect( nextShown( shown, finished, 0 ) ).toEqual( finished );
	} );

	it( 'does not flash an earlier finished batch before new uploads are claimed', () => {
		const previous = batch( { id: 5, total: 2, finished: 2, uploads: 2 } );
		const uploading = nextShown( null, withUploads( previous, 2 ), 2 );
		expect( uploading.total ).toBe( 4 );
		// Uploading finished, claim has not returned yet: server still reports `previous`.
		expect( nextShown( uploading, previous, 0 ) ).toBeNull();
	} );

	it( 'does not adopt an unseen finished batch as work for new local uploads', () => {
		const previous = batch( { id: 5, total: 2, finished: 2 } );
		const unseen = batch( { id: 9, total: 1, finished: 1, uploads: 1 } );
		const afterUnseen = nextShown( previous, unseen, 0 );
		expect( afterUnseen ).toEqual( previous );

		const uploading = nextShown( afterUnseen, withUploads( unseen, 2 ), 2 );
		expect( uploading.pendingOnly ).toBe( true );
		// The two uploads finish before their first job is claimed.
		expect( nextShown( uploading, unseen, 0 ) ).toBeNull();
	} );

	it( 'does not re-show a finished same-ID batch while new uploads await claims', () => {
		const done = batch( { id: 5, total: 2, finished: 2 } );
		const uploading = nextShown( done, withUploads( done, 1 ), 1 );
		expect( uploading.pendingOnly ).toBe( true );
		const repeated = nextShown( uploading, withUploads( done, 1 ), 1 );
		expect( repeated.pendingOnly ).toBe( true );
		expect( nextShown( uploading, done, 0 ) ).toBeNull();
	} );

	it( 'keeps the summary when a remaining job is cancelled or a mixed upload has no job', () => {
		// 1 of 2 server jobs finished, then the second job was cancelled.
		const active = nextShown(
			null,
			batch( { id: 10, total: 2, finished: 1 } ),
			0
		);
		const afterCancel = batch( { id: 10, total: 1, finished: 1 } );
		expect( nextShown( active, afterCancel, 0 ) ).toEqual( afterCancel );

		// Mixed upload: first image finishes optimizing while a second (unsupported) file finishes uploading.
		let shown = nextShown( null, withUploads( none, 2 ), 2 );
		const oneDone = batch( { id: 12, total: 1, finished: 1, uploads: 1 } );
		shown = nextShown( shown, withUploads( oneDone, 1 ), 1 );
		expect( nextShown( shown, oneDone, 0 ) ).toEqual( oneDone );
	} );
} );

describe( 'nextShown', () => {
	it( 'shows uploads and batches of several images, not one manual job', () => {
		expect( nextShown( null, batch() ) ).toEqual( batch() );
		const one = batch( { total: 1, finished: 0, uploads: 0 } );
		expect( nextShown( null, one ) ).toBeNull();
		expect( nextShown( null, { ...one, uploads: 1 } ) ).not.toBeNull();
		expect( nextShown( null, { ...one, total: 2 } ) ).not.toBeNull();
	} );

	it( 'follows the batch on screen until it has finished, and keeps it', () => {
		const done = batch( { finished: 4 } );
		expect( nextShown( batch(), batch( { finished: 2 } ) ).finished ).toBe(
			2
		);
		expect( nextShown( batch(), done ) ).toEqual( done );
		// The server stops reporting a finished batch after a while.
		expect( nextShown( done, none ) ).toEqual( done );
		expect( nextShown( done, undefined ) ).toEqual( done );
		// One manual job later doesn't replace the summary; uploads do.
		const manual = batch( { id: 9, total: 1, finished: 0, uploads: 0 } );
		expect( nextShown( done, manual ) ).toEqual( done );
		const uploads = batch( { id: 9 } );
		expect( nextShown( done, uploads ) ).toEqual( uploads );
	} );

	it( 'shows nothing for a batch that finished unseen or was dismissed', () => {
		expect( nextShown( null, batch( { finished: 4 } ) ) ).toBeNull();
		expect( nextShown( null, none ) ).toBeNull();
	} );

	it( 'drops an unfinished batch the server no longer reports', () => {
		expect( nextShown( batch(), none ) ).toBeNull();
		expect(
			nextShown( batch(), batch( { id: 9, finished: 4 } ) )
		).toBeNull();
	} );
} );

describe( 'mergeRunnerState', () => {
	const fresh = {
		claimable: 5,
		bulkWaiting: 0,
		progress: {
			batch: batch( { id: 8, total: 1, finished: 0 } ),
			bulk: null,
		},
	};
	const oldProgress = {
		batch: batch( { id: 7, total: 1, finished: 1 } ),
		bulk: null,
	};

	it( 'keeps fresh page counts when a hello snapshot is idle, waiting, error, or stopped', () => {
		for ( const status of [ 'idle', 'waiting', 'error', 'stopped' ] ) {
			const state = {
				status,
				counted: true,
				claimable: 0,
				bulkWaiting: 0,
				progress: oldProgress,
			};
			const { changes, lastProgress } = mergeRunnerState( fresh, state, {
				snapshot: true,
				lastProgress: '',
			} );
			expect( changes ).toEqual( { runner: state } );
			expect( lastProgress ).toBe( '' );
		}
	} );

	it( 'accepts counts and progress from a working snapshot or any live claim update', () => {
		const working = {
			status: 'working',
			counted: true,
			claimable: 4,
			bulkWaiting: 0,
			progress: fresh.progress,
		};
		expect(
			mergeRunnerState( fresh, working, { snapshot: true } ).changes
		).toEqual( {
			runner: working,
			claimable: 4,
			bulkWaiting: 0,
			progress: fresh.progress,
		} );

		// A live non-snapshot idle answer clears counts when nothing is left to claim.
		const liveIdle = {
			status: 'idle',
			counted: true,
			claimable: 0,
			bulkWaiting: 0,
			progress: oldProgress,
		};
		expect(
			mergeRunnerState( fresh, liveIdle, { snapshot: false } ).changes
		).toEqual( {
			runner: liveIdle,
			claimable: 0,
			bulkWaiting: 0,
			progress: oldProgress,
		} );
	} );
} );

describe( 'widgetQueueAction', () => {
	it( 'returns null when the queue is empty', () => {
		expect(
			widgetQueueAction( {
				working: false,
				left: 0,
				bulk: 0,
				paused: 0,
			} )
		).toBeNull();
	} );

	it( 'returns resume when only paused work exists', () => {
		expect(
			widgetQueueAction( {
				working: false,
				left: 0,
				bulk: 0,
				paused: 1,
			} )
		).toBe( 'resume' );
	} );

	it( 'returns pause when work is active, queued, or a running bulk run coexists with paused jobs', () => {
		expect(
			widgetQueueAction( {
				working: true,
				left: 0,
				bulk: 0,
				paused: 0,
			} )
		).toBe( 'pause' );
		expect(
			widgetQueueAction( {
				working: false,
				left: 3,
				bulk: 0,
				paused: 1,
			} )
		).toBe( 'pause' );
		expect(
			widgetQueueAction( {
				working: false,
				left: 0,
				bulk: 5,
				paused: 1,
			} )
		).toBe( 'pause' );
	} );
} );
