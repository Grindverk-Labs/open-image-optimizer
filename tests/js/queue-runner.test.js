import { describe, expect, it, vi } from 'vitest';

import {
	DEFAULTS,
	initialState,
	maxWorkers,
	step,
} from '../../src/runner/worker-count';
import { electLeader } from '../../src/runner/leader';
import { createPool } from '../../src/runner/pool';
import { createQueueRunner } from '../../src/runner/queue-runner';

const supported = { supported: true, missing: [] };

/**
 * Lets pending promise callbacks run.
 *
 * @param {number} [rounds] Event-loop turns.
 */
const settle = async ( rounds = 20 ) => {
	for ( let i = 0; i < rounds; i++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	}
};

/**
 * A fake server holding queued items in priority order.
 *
 * @param {Object[]} items { id, jobId, width, height }.
 */
function fakeServer( items ) {
	const queue = items.map( ( item ) => ( {
		attachmentId: 1,
		fileKey: `f${ item.id }.jpg`,
		width: 1000,
		height: 1000,
		...item,
		status: 'queued',
		token: '',
	} ) );
	let next = 0;
	const server = {
		queue,
		claims: [],
		extra: {}, // More fields for the next claim answers.
		released: [],
		lost: new Set(),
		claim: vi.fn( async ( count ) => {
			server.claims.push( count );
			const free = queue
				.filter( ( i ) => i.status === 'queued' && ! i.token )
				.slice( 0, count );
			for ( const item of free ) {
				item.token = `t${ ++next }`;
			}
			return {
				items: free.map( ( i ) => ( { ...i, leaseToken: i.token } ) ),
				jobs: {
					7: {
						id: 7,
						name: 'photo.jpg',
						options: { quality: { jpeg: 70 } },
					},
				},
				maxUploadBytes: 1e9,
				...server.extra,
			};
		} ),
		source: vi.fn( async () => new Uint8Array( [ 1, 2, 3 ] ).buffer ),
		result: vi.fn( async ( id, token, report ) => {
			const item = queue.find( ( i ) => i.id === id );
			if ( item.token !== token || server.lost.has( id ) ) {
				throw { status: 409, code: 'open_optimizer_bad_lease' };
			}
			item.status =
				report.outcome === 'optimized' ? 'done' : report.outcome;
			return {
				item: {
					status: item.status,
					reason: report.reason,
					elapsed_ms: 10,
					source_bytes: 100,
					optimized_bytes: 60,
				},
				jobStatus: 'running',
			};
		} ),
		heartbeat: vi.fn( async ( leases ) => ( {
			lost: Object.keys( leases )
				.map( Number )
				.filter( ( id ) => server.lost.has( id ) ),
			claimable: queue.filter( ( i ) => i.status === 'queued' ).length,
		} ) ),
		release: vi.fn( async ( leases ) => {
			server.released.push( leases );
			for ( const id of Object.keys( leases ).map( Number ) ) {
				queue.find( ( i ) => i.id === id ).token = '';
			}
		} ),
	};
	return server;
}

/** Workers that finish when told to, so tests can see items in flight. */
function manualWorkers() {
	const pending = [];
	const created = [];
	return {
		created,
		pending,
		createWorker: () => {
			const worker = {
				optimize: vi.fn(
					() =>
						new Promise( ( resolve ) =>
							pending.push( () =>
								resolve( {
									outcome: 'optimized',
									mime: 'image/jpeg',
									output: new Uint8Array( [ 9 ] ).buffer,
									elapsedMs: 10,
								} )
							)
						)
				),
				terminate: vi.fn(),
			};
			created.push( worker );
			return worker;
		},
		/** Finishes every running optimization. */
		finishAll() {
			pending.splice( 0 ).forEach( ( finish ) => finish() );
		},
	};
}

const fakeTimers = () => ( {
	setTimeout: vi.fn( () => 1 ),
	clearTimeout: vi.fn(),
	setInterval: vi.fn( () => 2 ),
	clearInterval: vi.fn(),
} );

describe( 'worker count', () => {
	const done = ( state, count, mpPerItem, msEach, from = 0 ) => {
		let at = from;
		for ( let i = 0; i < count; i++ ) {
			at += msEach;
			state = step( state, { type: 'done', megapixels: mpPerItem, at } );
		}
		return { state, at };
	};

	it( 'leaves one core for the page, between 1 and 4 workers', () => {
		expect( maxWorkers( 1 ) ).toBe( 1 );
		expect( maxWorkers( 4 ) ).toBe( 3 );
		expect( maxWorkers( 16 ) ).toBe( 4 );
		expect( maxWorkers( 0 ) ).toBe( 1 ); // Unknown core count.
	} );

	it( 'adds a worker while throughput keeps improving', () => {
		let { state, at } = done( initialState( 4, 0 ), 4, 1, 1000 );
		expect( state.concurrency ).toBe( 2 );
		expect( state.rate ).toBeCloseTo( 1 );
		// Twice as fast with two workers: climb again.
		( { state, at } = done( state, 4, 1, 500, at ) );
		expect( state.concurrency ).toBe( 3 );
		// Only 5% better: stay.
		( { state, at } = done( state, 4, 1, 476, at ) );
		expect( state.concurrency ).toBe( 3 );
		( { state } = done( state, 4, 1, 470, at ) );
		expect( state.concurrency ).toBe( 3 );
	} );

	it( 'never goes past the ceiling', () => {
		let state = initialState( 2, 0 );
		let at = 0;
		for ( let round = 1; round < 6; round++ ) {
			( { state, at } = done( state, 4, 1, 1000 / round, at ) );
		}
		expect( state.concurrency ).toBe( 2 );
	} );

	it( 'drops a worker on a slowdown or an error, then holds', () => {
		let { state, at } = done( initialState( 4, 0 ), 4, 1, 1000 );
		( { state, at } = done( state, 4, 1, 500, at ) );
		expect( state.concurrency ).toBe( 3 );
		// Much slower (memory pressure): back off and hold.
		( { state, at } = done( state, 4, 1, 1000, at ) );
		expect( state.concurrency ).toBe( 2 );
		expect( state.cooldown ).toBe( DEFAULTS.hold );
		( { state, at } = done( state, DEFAULTS.hold, 1, 100, at ) );
		expect( state.concurrency ).toBe( 2 );
		expect( state.cooldown ).toBe( 0 );

		state = step( state, { type: 'error', at } );
		expect( state.concurrency ).toBe( 1 );
		state = step( state, { type: 'error', at } );
		expect( state.concurrency ).toBe( 1 );
	} );

	it( 'weighs items by megapixels, not count', () => {
		const small = done( initialState( 4, 0 ), 4, 0.01, 100 ).state.rate;
		const large = done( initialState( 4, 0 ), 4, 12, 4000 ).state.rate;
		expect( large ).toBeGreaterThan( small );
	} );
} );

describe( 'pool', () => {
	it( 'keeps big images from decoding together', async () => {
		const workers = manualWorkers();
		const pool = createPool( {
			createWorker: workers.createWorker,
			pixelBudget: 30e6,
		} );
		expect( pool.canStart( 24e6, 3 ) ).toBe( true );
		const first = pool.run( 24e6, ( w ) => w.optimize() );
		expect( pool.canStart( 24e6, 3 ) ).toBe( false );
		expect( pool.canStart( 1e6, 3 ) ).toBe( true );
		expect( pool.canStart( 1e6, 1 ) ).toBe( false );
		workers.finishAll();
		await first;
		expect( pool.canStart( 24e6, 3 ) ).toBe( true );
		expect( pool.size ).toBe( 1 );
		pool.trim( 0 );
		expect( pool.size ).toBe( 0 );
		expect( workers.created[ 0 ].terminate ).toHaveBeenCalled();
	} );

	it( 'keeps its pixel budget after being terminated mid-item', async () => {
		const workers = manualWorkers();
		const pool = createPool( {
			createWorker: workers.createWorker,
			pixelBudget: 30e6,
		} );
		const old = pool.run( 24e6, ( w ) => w.optimize() );
		pool.terminate();
		workers.finishAll(); // The ended item settles late.
		await old;

		const next = pool.run( 24e6, ( w ) => w.optimize() );
		expect( pool.canStart( 24e6, 3 ) ).toBe( false );
		workers.finishAll();
		await next;
	} );
} );

describe( 'leader election', () => {
	it( 'uses Web Locks when available', async () => {
		let granted;
		const locks = {
			request: vi.fn( ( name, callback ) => {
				granted = callback();
				return granted;
			} ),
		};
		const onLead = vi.fn();
		const handle = electLeader( 'oo-1-2', { onLead }, { locks } );
		expect( handle.mode ).toBe( 'locks' );
		expect( locks.request.mock.calls[ 0 ][ 0 ] ).toBe( 'oo-1-2' );
		expect( onLead ).toHaveBeenCalledTimes( 1 );
		handle.stop();
		await expect( granted ).resolves.toBeUndefined();
	} );

	it( 'falls back to a localStorage lease on http', () => {
		const data = new Map();
		const storage = {
			getItem: ( k ) => data.get( k ) ?? null,
			setItem: ( k, v ) => data.set( k, v ),
			removeItem: ( k ) => data.delete( k ),
		};
		let clock = 0;
		const ticks = [];
		const listeners = new Set();
		const env = () => ( {
			locks: null,
			storage,
			now: () => clock,
			setInterval: ( fn ) => ticks.push( fn ),
			clearInterval: () => {},
			events: {
				addEventListener: ( type, fn ) => listeners.add( fn ),
				removeEventListener: ( type, fn ) => listeners.delete( fn ),
			},
		} );
		const leadA = vi.fn();
		const leadB = vi.fn();
		const a = electLeader( 'oo', { onLead: leadA }, env() );
		const b = electLeader( 'oo', { onLead: leadB }, env() );
		expect( a.mode ).toBe( 'storage' );
		// A claimed first; B sees a live lease and stands back. A leads
		// once its claim survives a tick.
		ticks.forEach( ( tick ) => tick() );
		expect( leadA ).toHaveBeenCalledTimes( 1 );
		expect( leadB ).not.toHaveBeenCalled();

		// A stops renewing (a throttled background tab): B waits out the
		// long expiry rather than taking over after a few missed ticks.
		clock += 60000;
		ticks[ 1 ]();
		expect( leadB ).not.toHaveBeenCalled();

		// A's tab closes and removes the lease; B hears it and takes over.
		a.stop();
		listeners.forEach( ( listener ) =>
			listener( { key: 'oo', newValue: null } )
		);
		ticks[ 1 ]();
		expect( leadB ).toHaveBeenCalledTimes( 1 );

		// A tab whose lease was taken (e.g. it was frozen) steps down.
		const loseA = vi.fn();
		const c = electLeader(
			'oo',
			{ onLead: vi.fn(), onLose: loseA },
			env()
		);
		expect( c.mode ).toBe( 'storage' );
		storage.setItem(
			'oo',
			JSON.stringify( { id: 'other', until: clock + 90000 } )
		);
		ticks[ 1 ]();
		expect( loseA ).not.toHaveBeenCalled(); // C never led.
		b.stop();
	} );
} );

describe( 'queue runner', () => {
	const items = ( count, extra = {} ) =>
		Array.from( { length: count }, ( _, n ) => ( {
			id: n + 1,
			jobId: 7,
			...extra,
		} ) );

	it( 'keeps the progress of the last claim and names the image in flight', async () => {
		const server = fakeServer( items( 2 ) );
		const workers = manualWorkers();
		const runner = createQueueRunner( {
			api: server,
			createWorker: workers.createWorker,
			support: supported,
			maxWorkers: 1,
			timers: fakeTimers(),
		} );
		expect( runner.getState().progress ).toBeNull();

		const progress = ( finished ) => ( {
			batch: { id: 7, total: 1, finished },
			bulk: null,
		} );
		server.extra = { progress: progress( 0 ) };
		runner.start();
		await settle();
		expect( runner.getState().progress ).toEqual( progress( 0 ) );
		expect( runner.getState().inFlight ).toEqual( [
			{
				id: 1,
				jobId: 7,
				attachmentId: 1,
				fileKey: 'f1.jpg',
				name: 'photo.jpg',
			},
		] );

		server.extra = { progress: progress( 1 ) };
		for ( let i = 0; i < 2; i++ ) {
			workers.finishAll();
			await settle();
		}
		expect( runner.getState().status ).toBe( 'idle' );
		expect( runner.getState().progress ).toEqual( progress( 1 ) );
	} );

	it( 'claims, optimizes and posts every item, then goes idle', async () => {
		const server = fakeServer( items( 3 ) );
		const workers = manualWorkers();
		const runner = createQueueRunner( {
			api: server,
			createWorker: workers.createWorker,
			support: supported,
			maxWorkers: 4,
			timers: fakeTimers(),
		} );
		const events = [];
		runner.subscribe(
			( state, event ) => event && events.push( event.type )
		);
		runner.start();
		await settle();

		expect( server.claims[ 0 ] ).toBe( 1 ); // Starts with one worker.
		expect( runner.getState().inFlight ).toHaveLength( 1 );
		expect( Object.keys( runner.leases() ) ).toEqual( [ '1' ] );

		for ( let i = 0; i < 3; i++ ) {
			workers.finishAll();
			await settle();
		}
		const state = runner.getState();
		expect( server.queue.map( ( i ) => i.status ) ).toEqual( [
			'done',
			'done',
			'done',
		] );
		expect( state.status ).toBe( 'idle' );
		expect( state.optimized ).toBe( 3 );
		expect( state.bytesSaved ).toBe( 120 );
		expect( state.avgEncodeMs ).toBe( 10 );
		expect( events.filter( ( e ) => e === 'finished' ) ).toHaveLength( 3 );
		expect( server.result.mock.calls[ 0 ][ 1 ] ).toBe( 't1' );
	} );

	it( 'has counts only once a claim has answered', async () => {
		const server = fakeServer( items( 2 ) );
		let answer;
		const claim = server.claim;
		server.claim = vi.fn(
			( count ) =>
				new Promise( ( resolve ) => {
					answer = () => resolve( claim( count ) );
				} )
		);
		const runner = createQueueRunner( {
			api: server,
			createWorker: manualWorkers().createWorker,
			support: supported,
			maxWorkers: 4,
			timers: fakeTimers(),
		} );
		runner.start();
		await settle();
		expect( runner.getState() ).toMatchObject( {
			status: 'idle',
			counted: false,
		} );

		answer();
		await settle();
		expect( runner.getState().counted ).toBe( true );
	} );

	it( 'gives leases back when stopped', async () => {
		const server = fakeServer( items( 2 ) );
		const workers = manualWorkers();
		const runner = createQueueRunner( {
			api: server,
			createWorker: workers.createWorker,
			support: supported,
			timers: fakeTimers(),
		} );
		runner.start();
		await settle();
		runner.stop();
		expect( server.released ).toEqual( [ { 1: 't1' } ] );
		expect( workers.created[ 0 ].terminate ).toHaveBeenCalled();
		expect( runner.getState().status ).toBe( 'stopped' );
	} );

	it( 'drops items whose lease the server took back', async () => {
		const server = fakeServer( items( 1 ) );
		const workers = manualWorkers();
		const timers = fakeTimers();
		const runner = createQueueRunner( {
			api: server,
			createWorker: workers.createWorker,
			support: supported,
			timers,
		} );
		const closed = [];
		runner.subscribe(
			( state, event ) => event?.type === 'closed' && closed.push( event )
		);
		runner.start();
		await settle();

		server.lost.add( 1 ); // Taken over by an administrator.
		await timers.setInterval.mock.calls[ 0 ][ 0 ](); // Heartbeat.
		workers.finishAll();
		await settle();
		expect( closed ).toHaveLength( 1 );
		expect( runner.getState().processed ).toBe( 0 );
	} );

	it( 'stops when signed out', async () => {
		const server = fakeServer( items( 1 ) );
		server.claim.mockRejectedValueOnce( {
			status: 401,
			message: 'Signed out',
		} );
		const runner = createQueueRunner( {
			api: server,
			createWorker: manualWorkers().createWorker,
			support: supported,
			timers: fakeTimers(),
		} );
		runner.start();
		await settle();
		expect( runner.getState().status ).toBe( 'error' );

		// Signed in again: the next wake (e.g. Heartbeat) restarts it.
		runner.wake( { retry: false } );
		await settle();
		expect( server.claim ).toHaveBeenCalledTimes( 2 );
		expect( runner.getState().status ).toBe( 'working' );
		expect( runner.getState().inFlight ).toHaveLength( 1 );
	} );

	it( 'stops for good when the plugin was updated under the page', async () => {
		const server = fakeServer( items( 1 ) );
		server.claim.mockRejectedValueOnce( {
			status: 409,
			code: 'open_optimizer_updated',
			message: 'Reload the page.',
		} );
		const runner = createQueueRunner( {
			api: server,
			createWorker: manualWorkers().createWorker,
			support: supported,
			timers: fakeTimers(),
		} );
		runner.start();
		await settle();
		expect( runner.getState() ).toMatchObject( {
			status: 'error',
			error: 'Reload the page.',
			updated: true,
		} );

		// Neither a wake nor a new start sends this page's requests again.
		runner.wake();
		runner.start();
		await settle();
		expect( server.claim ).toHaveBeenCalledTimes( 1 );
		expect( runner.getState().status ).toBe( 'error' );
	} );

	it( 'keeps an error backoff on a Heartbeat wake', async () => {
		const server = fakeServer( items( 1 ) );
		server.claim.mockRejectedValueOnce( { status: 503 } );
		const runner = createQueueRunner( {
			api: server,
			createWorker: manualWorkers().createWorker,
			support: supported,
			timers: fakeTimers(),
		} );
		runner.start();
		await settle();
		runner.wake( { retry: false } );
		await settle();
		expect( server.claim ).toHaveBeenCalledTimes( 1 );
		runner.wake();
		await settle();
		expect( server.claim ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'records an item claimed again after its lease was lost', async () => {
		const server = fakeServer( items( 1 ) );
		const workers = manualWorkers();
		const timers = fakeTimers();
		const runner = createQueueRunner( {
			api: server,
			createWorker: workers.createWorker,
			support: supported,
			timers,
		} );
		runner.start();
		await settle();

		// The lease lapses; the late result is refused (closed).
		server.lost.add( 1 );
		await timers.setInterval.mock.calls[ 0 ][ 0 ]();
		workers.finishAll();
		await settle();
		expect( runner.getState().processed ).toBe( 0 );

		// The item is free again, and this runner claims it.
		server.lost.delete( 1 );
		server.queue[ 0 ].token = '';
		runner.wake();
		await settle();
		workers.finishAll();
		await settle();
		expect( server.queue[ 0 ].status ).toBe( 'done' );
		expect( runner.getState().processed ).toBe( 1 );
	} );

	it( 'backs off after a server error and tries again later', async () => {
		const server = fakeServer( items( 1 ) );
		server.claim.mockRejectedValueOnce( { status: 503 } );
		const timers = fakeTimers();
		const runner = createQueueRunner( {
			api: server,
			createWorker: manualWorkers().createWorker,
			support: supported,
			timers,
		} );
		runner.start();
		await settle();
		expect( runner.getState().status ).toBe( 'waiting' );
		expect( timers.setTimeout ).toHaveBeenCalled();
		runner.wake(); // e.g. a new upload in this tab.
		await settle();
		expect( runner.getState().inFlight ).toHaveLength( 1 );
	} );

	it( 'drops an item still downloading when it stops', async () => {
		const server = fakeServer( items( 1 ) );
		let deliver;
		server.source.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					deliver = () => resolve( new Uint8Array( [ 1 ] ).buffer );
				} )
		);
		const workers = manualWorkers();
		const runner = createQueueRunner( {
			api: server,
			createWorker: workers.createWorker,
			support: supported,
			timers: fakeTimers(),
		} );
		runner.start();
		await settle();
		runner.stop(); // e.g. another tab became the leader.
		deliver();
		await settle();
		expect( workers.created[ 0 ].optimize ).not.toHaveBeenCalled();
		expect( server.result ).not.toHaveBeenCalled();
	} );

	it( 'advances a bulk run when it runs low on work', async () => {
		const server = fakeServer( [] );
		let waiting = 2;
		const claim = server.claim.getMockImplementation();
		server.claim.mockImplementation( async ( count ) => ( {
			...( await claim( count ) ),
			claimable: server.queue.filter( ( i ) => i.status === 'queued' )
				.length,
			bulkWaiting: waiting,
		} ) );
		server.bulkAdvance = vi.fn( async () => {
			// The server makes jobs of the next images.
			for ( ; waiting > 0; waiting-- ) {
				server.queue.push( {
					id: 10 + waiting,
					jobId: 7,
					attachmentId: 1,
					fileKey: `b${ waiting }.jpg`,
					width: 100,
					height: 100,
					status: 'queued',
					token: '',
				} );
			}
			return { prepared: 2, waiting: 0 };
		} );
		const workers = manualWorkers();
		const runner = createQueueRunner( {
			api: server,
			createWorker: workers.createWorker,
			support: supported,
			timers: fakeTimers(),
		} );
		runner.start();
		await settle();
		expect( server.bulkAdvance ).toHaveBeenCalledTimes( 1 );
		expect( runner.getState().inFlight ).toHaveLength( 1 );
		for ( let i = 0; i < 2; i++ ) {
			workers.finishAll();
			await settle();
		}
		expect( runner.getState().optimized ).toBe( 2 );
		expect( server.bulkAdvance ).toHaveBeenCalledTimes( 1 ); // Nothing left waiting.
	} );

	it( 'records items as unsupported without starting workers', async () => {
		const server = fakeServer( items( 2 ) );
		const workers = manualWorkers();
		const runner = createQueueRunner( {
			api: server,
			createWorker: workers.createWorker,
			support: { supported: false, missing: [ 'WebAssembly SIMD' ] },
			timers: fakeTimers(),
		} );
		runner.start();
		await settle();
		expect( workers.created ).toHaveLength( 0 );
		expect( server.queue.map( ( i ) => i.status ) ).toEqual( [
			'skipped',
			'skipped',
		] );
		expect( server.result.mock.calls[ 0 ][ 2 ].reason ).toBe(
			'browser-unsupported'
		);
		expect( runner.getState().unsupported ).toBe( true );
	} );

	it( 're-claims when wake() arrives during an in-flight empty claim', async () => {
		const server = fakeServer( [] );
		let releaseFirst;
		const origClaim = server.claim;
		let firstCall = true;
		server.claim = vi.fn( async ( count ) => {
			if ( firstCall ) {
				firstCall = false;
				await new Promise( ( resolve ) => ( releaseFirst = resolve ) );
				return {
					items: [],
					jobs: {},
					maxUploadBytes: 1e9,
					claimable: 0,
				};
			}
			return origClaim( count );
		} );
		const workers = manualWorkers();
		const runner = createQueueRunner( {
			api: server,
			createWorker: workers.createWorker,
			support: supported,
			timers: fakeTimers(),
		} );

		runner.start();
		await settle( 2 );
		expect( server.claim ).toHaveBeenCalledTimes( 1 );

		// New work arrives and wake() fires while the first claim is still in flight.
		server.queue.push( {
			id: 1,
			jobId: 7,
			attachmentId: 1,
			fileKey: 'f1.jpg',
			width: 1000,
			height: 1000,
			status: 'queued',
			token: '',
		} );
		runner.wake( { retry: false } );
		releaseFirst();
		await settle();

		expect( server.claim ).toHaveBeenCalledTimes( 2 );
		expect( runner.getState().inFlight ).toHaveLength( 1 );
		workers.finishAll();
		await settle();
		expect( runner.getState().optimized ).toBe( 1 );
	} );
} );
