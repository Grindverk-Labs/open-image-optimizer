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
