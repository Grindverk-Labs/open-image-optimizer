/**
 * The site-wide queue runner. Runs in the leader tab: claims the
 * user's queued items in priority order, optimizes them in a pool of
 * workers sized by the adaptive controller, renews leases while they run,
 * and gives them back when stopped.
 *
 * It holds no queue of its own: everything is leased from the server, so a
 * closed tab, a navigation or another device just means some leases are
 * released (or expire) and the next runner picks them up.
 */
import { restApi } from './api';
import { initialState, maxWorkers as deviceMax, step } from './worker-count';
import { createHints } from './hints';
import { CLOSED, runItem, statusOf } from './item';
import { createPool } from './pool';
import { browserSupport } from './support';

const HEARTBEAT_MS = 30000;
const BACKOFF_MS = 30000;

/**
 * @param {Object}       config
 * @param {() => Object} config.createWorker  Returns a worker client.
 * @param {Object}       [config.api]         REST calls (restApi).
 * @param {Object}       [config.support]     browserSupport() result.
 * @param {number}       [config.maxWorkers]  Ceiling; defaults to the device's.
 * @param {number}       [config.pixelBudget] Pixels in flight (default 48 MP).
 * @param {() => number} [config.now]         Clock in ms.
 * @param {Object}       [config.timers]      { setTimeout, clearTimeout, setInterval, clearInterval }.
 * @return {Object} Runner: start, stop, wake, leases, subscribe, getState.
 */
export function createQueueRunner( {
	createWorker,
	api = restApi,
	support = browserSupport(),
	maxWorkers = deviceMax(),
	pixelBudget = 48e6,
	now = () => globalThis.performance.now(),
	timers = globalThis,
} ) {
	const pool = createPool( { createWorker, pixelBudget } );
	const listeners = new Set();
	const jobs = {};
	const buffer = []; // Claimed, not started.
	const active = new Map(); // Item ID → item, running now.
	const lost = new Set();
	let control = initialState( support.supported ? maxWorkers : 1, now() );
	let maxUploadBytes = 0;
	let stopped = true;
	let claiming = false;
	let wakePending = false;
	let advancing = false;
	let bulkWaiting = 0; // Images of the user's bulk run not yet made into jobs.
	let heartbeat = null;
	let retryTimer = null;
	let backoffUntil = 0;
	let signedOut = false;
	let updated = false; // The server speaks another REST protocol: stopped until the page reloads.
	let run = new AbortController(); // Aborted by stop(); renewed by start().
	let encodeMs = 0;
	const hints = createHints();

	let state = {
		status: 'stopped',
		workers: 0,
		concurrency: control.concurrency,
		maxWorkers: control.max,
		// claimable and bulkWaiting come from a claim answer yet; until then
		// the page's summary has the counts.
		counted: false,
		claimable: 0,
		bulkWaiting: 0,
		// The queue in images ({ batch, bulk }), from the last claim answer.
		progress: null,
		inFlight: [],
		processed: 0,
		optimized: 0,
		skipped: 0,
		failed: 0,
		bytesSaved: 0,
		mpPerSecond: 0,
		avgEncodeMs: 0,
		unsupported: ! support.supported,
		error: null,
		updated: false,
	};

	const emit = ( event ) => {
		state = {
			...state,
			workers: pool.busy,
			concurrency: control.concurrency,
			mpPerSecond: control.rate,
			inFlight: [ ...active.values() ].map( ( item ) => ( {
				id: item.id,
				jobId: item.jobId,
				attachmentId: item.attachmentId,
				fileKey: item.fileKey,
				name: jobs[ item.jobId ]?.name ?? '',
			} ) ),
		};
		listeners.forEach( ( listener ) => listener( state, event ) );
	};
	const set = ( changes, event ) => {
		state = { ...state, ...changes };
		emit( event );
	};

	const leases = () =>
		Object.fromEntries(
			[ ...buffer, ...active.values() ].map( ( item ) => [
				item.id,
				item.leaseToken,
			] )
		);

	const schedule = ( ms ) => {
		timers.clearTimeout( retryTimer );
		retryTimer = timers.setTimeout( pump, ms );
	};

	/** Starts buffered items while workers and the pixel budget allow. */
	const startBuffered = () => {
		while ( buffer.length && ! stopped ) {
			const pixels = buffer[ 0 ].width * buffer[ 0 ].height;
			if ( ! pool.canStart( pixels, control.concurrency ) ) {
				return;
			}
			runLeased( buffer.shift(), pixels );
		}
	};

	/** Claims more work when there's room for it. */
	async function pump() {
		if ( stopped || claiming ) {
			return;
		}
		startBuffered();
		const room = control.concurrency - active.size - buffer.length;
		if ( room <= 0 ) {
			return;
		}
		if ( backoffUntil > now() ) {
			schedule( backoffUntil - now() );
			return;
		}
		claiming = true;
		let claim;
		try {
			claim = await api.claim( room );
		} catch ( error ) {
			claiming = false;
			failed( error );
			return;
		}
		claiming = false;
		if ( stopped ) {
			api.release(
				Object.fromEntries(
					claim.items.map( ( i ) => [ i.id, i.leaseToken ] )
				)
			).catch( () => {} );
			return;
		}
		Object.assign( jobs, claim.jobs );
		maxUploadBytes = claim.maxUploadBytes;
		buffer.push( ...claim.items );
		startBuffered();
		const claimable = claim.claimable ?? state.claimable;
		const progress = claim.progress ?? state.progress;
		bulkWaiting = claim.bulkWaiting ?? 0;
		// Keep a few bulk images lined up ahead of the workers.
		if ( bulkWaiting > 0 && claimable < 2 * control.concurrency ) {
			advance();
		}
		if ( ! active.size && ! buffer.length ) {
			if ( wakePending ) {
				wakePending = false;
				pump();
				return;
			}
			set( {
				status: 'idle',
				counted: true,
				claimable,
				bulkWaiting,
				progress,
				error: null,
			} );
			return;
		}
		wakePending = false;
		set( {
			status: 'working',
			counted: true,
			claimable,
			bulkWaiting,
			progress,
			error: null,
		} );
		if ( claim.items.length === room ) {
			pump(); // There may be more.
		}
	}

	/** Asks the server to make jobs of the next bulk images, then claims them. */
	async function advance() {
		if ( advancing || stopped ) {
			return;
		}
		advancing = true;
		let result;
		try {
			result = await api.bulkAdvance();
		} catch ( error ) {
			advancing = false;
			failed( error );
			return;
		}
		advancing = false;
		bulkWaiting = result.waiting;
		set( { bulkWaiting } );
		if ( result.prepared > 0 ) {
			pump();
		}
	}

	/**
	 * Runs one item on a worker.
	 *
	 * @param {Object} item   Lease payload.
	 * @param {number} pixels Width × height.
	 */
	function runLeased( item, pixels ) {
		active.set( item.id, item );
		const options = jobs[ item.jobId ]?.options ?? {};
		const { signal } = run;
		const process = ( worker ) =>
			runItem( item, options, {
				worker,
				api,
				support,
				maxUploadBytes,
				hints,
				signal,
			} );
		const task = support.supported
			? pool.run( pixels, process )
			: process( null );
		emit( { type: 'started', item } );

		task.then(
			( result ) => {
				active.delete( item.id );
				const wasLost = lost.delete( item.id );
				if ( result === CLOSED || wasLost ) {
					emit( { type: 'closed', item } );
					return;
				}
				record( item, result );
			},
			( error ) => {
				active.delete( item.id );
				if ( stopped ) {
					return;
				}
				// The item stays queued on the server; give it back.
				api.release( { [ item.id ]: item.leaseToken } ).catch(
					() => {}
				);
				failed( error );
			}
		).finally( () => {
			pool.trim( control.concurrency );
			emit();
			pump();
		} );
	}

	/**
	 * Updates the stats and the controller with a finished item.
	 *
	 * @param {Object} item   Lease payload.
	 * @param {Object} result Server's final item result.
	 */
	function record( item, result ) {
		const crashed = result.reason === 'worker-error';
		control = step(
			control,
			crashed
				? { type: 'error', at: now() }
				: {
						type: 'done',
						megapixels: ( item.width * item.height ) / 1e6,
						at: now(),
					}
		);
		const processed = state.processed + 1;
		encodeMs += Number( result.elapsed_ms ) || 0;
		const optimized = result.status === 'done';
		set(
			{
				processed,
				optimized: state.optimized + ( optimized ? 1 : 0 ),
				skipped:
					state.skipped + ( result.status === 'skipped' ? 1 : 0 ),
				failed: state.failed + ( result.status === 'failed' ? 1 : 0 ),
				bytesSaved:
					state.bytesSaved +
					( optimized
						? Math.max(
								0,
								( result.source_bytes || 0 ) -
									( result.optimized_bytes || 0 )
							)
						: 0 ),
				avgEncodeMs: Math.round( encodeMs / processed ),
			},
			{ type: 'finished', item, result }
		);
	}

	/**
	 * A page built for another REST protocol (the plugin was updated): stop
	 * until the page reloads; its leases expire.
	 * Signed out or the nonce expired: stop until the next wake (Heartbeat
	 * only ticks while signed in). Anything else (network, 5xx): one worker
	 * fewer, and try again later.
	 *
	 * @param {Object} error
	 */
	function failed( error ) {
		if ( error?.code === 'open_optimizer_updated' ) {
			stop( { release: false } );
			updated = true;
			set( { status: 'error', error: error.message, updated: true } );
			return;
		}
		const status = statusOf( error );
		if ( status === 401 || status === 403 ) {
			stop( { release: false } );
			signedOut = true;
			set( { status: 'error', error: error?.message || 'auth' } );
			return;
		}
		control = step( control, { type: 'error', at: now() } );
		backoffUntil = now() + BACKOFF_MS;
		set( {
			status: active.size ? 'working' : 'waiting',
			error: error?.message || String( error ),
		} );
		schedule( BACKOFF_MS );
	}

	/** Renews leases; drops the ones the server took back. */
	async function beat() {
		const held = leases();
		if ( ! Object.keys( held ).length ) {
			return;
		}
		let answer;
		try {
			answer = await api.heartbeat( held );
		} catch {
			return; // The next beat tries again; leases last 120 s.
		}
		for ( const id of answer.lost ) {
			const index = buffer.findIndex( ( item ) => item.id === id );
			if ( index >= 0 ) {
				buffer.splice( index, 1 );
			} else if ( active.has( id ) ) {
				lost.add( id ); // Its result will be refused; ignore it.
			}
		}
		set( { counted: true, claimable: answer.claimable } );
		pump();
	}

	/**
	 * Stops claiming, ends the workers and gives the leases back.
	 *
	 * @param {Object}  [options]
	 * @param {boolean} [options.release] Release leases over REST (false when the caller sends a beacon).
	 */
	function stop( { release = true } = {} ) {
		if ( stopped ) {
			return;
		}
		stopped = true;
		wakePending = false;
		run.abort();
		timers.clearInterval( heartbeat );
		timers.clearTimeout( retryTimer );
		const held = leases();
		if ( release && Object.keys( held ).length ) {
			api.release( held ).catch( () => {} );
		}
		buffer.length = 0;
		active.clear();
		pool.terminate();
		set( { status: 'stopped' } );
	}

	/** Starts claiming work. */
	function start() {
		if ( ! stopped || updated ) {
			return;
		}
		stopped = false;
		signedOut = false;
		run = new AbortController();
		heartbeat = timers.setInterval( beat, HEARTBEAT_MS );
		set( { status: 'idle', error: null } );
		pump();
	}

	return {
		start,
		stop,
		/**
		 * Looks for work now. Restarts a runner stopped by an auth error.
		 *
		 * @param {Object}  [options]
		 * @param {boolean} [options.retry] Skip an error backoff (default; false for Heartbeat).
		 */
		wake( { retry = true } = {} ) {
			if ( updated ) {
				return;
			}
			if ( signedOut ) {
				start();
				return;
			}
			if ( retry ) {
				backoffUntil = 0;
			}
			if ( claiming ) {
				wakePending = true;
				return;
			}
			pump();
		},
		leases,
		/**
		 * @param {(state: Object, event?: Object) => void} listener
		 * @return {() => void} Unsubscribe.
		 */
		subscribe( listener ) {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
		/** @return {Object} Current state. */
		getState: () => state,
	};
}
