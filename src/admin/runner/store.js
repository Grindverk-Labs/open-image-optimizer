/**
 * The admin bar widget's state: the store it renders from, how a runner
 * broadcast changes it, and which queue action the widget offers.
 */

/**
 * A tiny observable value for the widget (useSyncExternalStore).
 *
 * @param {Object} initial
 * @return {{ get: () => Object, set: (changes: Object) => void, subscribe: (listener: () => void) => () => void }} Store.
 */
export function createStore( initial ) {
	let value = initial;
	const listeners = new Set();
	return {
		get: () => value,
		set( changes ) {
			value = { ...value, ...changes };
			listeners.forEach( ( listener ) => listener() );
		},
		subscribe( listener ) {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
	};
}

/**
 * Computes store updates for a runner state broadcast. A `hello` snapshot from
 * a non-working leader (`idle`, `waiting` in backoff, `error`, or `stopped`)
 * can predate work this page already saw in its server summary, so keep the
 * fresher counts and progress until a live claim answers.
 *
 * @param {Object}  current
 * @param {Object}  state
 * @param {Object}  [options]
 * @param {boolean} [options.snapshot]     Cached state answered to `hello`.
 * @param {string}  [options.lastProgress] Serialized progress last accepted from the runner.
 * @return {{ changes: Object, lastProgress: string }} Store patch and updated progress key.
 */
export function mergeRunnerState(
	current,
	state,
	{ snapshot = false, lastProgress = '' } = {}
) {
	const changes = { runner: state };
	const staleSnapshot =
		snapshot &&
		state.status !== 'working' &&
		( current.claimable > 0 || current.bulkWaiting > 0 );
	let nextProgress = lastProgress;
	if ( ! staleSnapshot ) {
		if ( state.counted ) {
			changes.claimable = state.claimable;
			changes.bulkWaiting = state.bulkWaiting;
		}
		const reported = JSON.stringify( state.progress ?? null );
		if ( state.progress && reported !== lastProgress ) {
			nextProgress = reported;
			changes.progress = state.progress;
		}
	}
	return { changes, lastProgress: nextProgress };
}

/**
 * Which single queue action the admin bar widget panel should offer:
 * `'pause'` whenever work is running, queued, or waiting in a running bulk
 * run (`BulkService::waiting_for()` already returns 0 when a bulk run is
 * paused), `'resume'` when only paused work exists, or `null` when idle.
 *
 * @param {Object}  counts
 * @param {boolean} counts.working Runner is actively working or waiting.
 * @param {number}  counts.left    Claimable queued items.
 * @param {number}  counts.bulk    Waiting images of a running bulk run.
 * @param {number}  counts.paused  Paused jobs and/or paused bulk run.
 * @return {'pause'|'resume'|null} Action to show, or null when idle.
 */
export function widgetQueueAction( { working, left, bulk, paused } ) {
	if ( working || left > 0 || bulk > 0 ) {
		return 'pause';
	}
	return paused > 0 ? 'resume' : null;
}
