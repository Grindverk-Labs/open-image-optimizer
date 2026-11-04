import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '../../src/runner/api', () => ( {
	restApi: { queue: vi.fn() },
} ) );

const { restApi } = await import( '../../src/runner/api' );
const { watchJob } = await import( '../../src/admin/media/queue-watch' );

const job = ( id, done, status = 'running' ) => ( {
	id,
	status,
	counts: { total: 4, done },
} );

describe( 'queue watch', () => {
	beforeEach( () => {
		vi.useFakeTimers();
		vi.stubGlobal( 'window', globalThis );
		vi.stubGlobal( 'document', { hidden: false } );
		restApi.queue.mockReset();
	} );
	afterEach( () => {
		vi.useRealTimers();
		vi.unstubAllGlobals();
	} );

	it( 'polls once for every panel and calls only the panels whose job moved', async () => {
		restApi.queue.mockResolvedValue( {
			active: [ job( 1, 0 ), job( 2, 0 ) ],
		} );
		const one = vi.fn();
		const two = vi.fn();
		const twoAgain = vi.fn();
		const stops = [
			watchJob( 1, one ),
			watchJob( 2, two ),
			watchJob( 2, twoAgain ),
		];

		await vi.advanceTimersByTimeAsync( 5000 );
		expect( restApi.queue ).toHaveBeenCalledTimes( 1 );
		expect( one ).not.toHaveBeenCalled(); // First sight: nothing moved.

		restApi.queue.mockResolvedValue( {
			active: [ job( 1, 0 ), job( 2, 1 ) ],
		} );
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( restApi.queue ).toHaveBeenCalledTimes( 2 );
		expect( one ).not.toHaveBeenCalled();
		expect( two ).toHaveBeenCalledTimes( 1 );
		expect( twoAgain ).toHaveBeenCalledTimes( 1 );

		// Job 1 finished: it left the active list.
		restApi.queue.mockResolvedValue( { active: [ job( 2, 1 ) ] } );
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( one ).toHaveBeenCalledTimes( 1 );
		expect( two ).toHaveBeenCalledTimes( 1 );

		stops.forEach( ( stop ) => stop() );
		await vi.advanceTimersByTimeAsync( 15000 );
		expect( restApi.queue ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'skips polls while the tab is hidden', async () => {
		restApi.queue.mockResolvedValue( { active: [] } );
		document.hidden = true;
		const stop = watchJob( 1, vi.fn() );
		await vi.advanceTimersByTimeAsync( 10000 );
		expect( restApi.queue ).not.toHaveBeenCalled();
		stop();
	} );
} );
