/**
 * Adaptive worker count (stage 4, Q12). A pure state machine so it can be
 * tested without timers or workers.
 *
 * Starts with one worker. After every `windowSize` completed items it
 * measures throughput in megapixels per second (items vary too much in size
 * for items per minute) and adds a worker while throughput keeps improving
 * by at least `gain`. A worker error, or throughput falling below `drop` of
 * the last window, removes one and holds for `hold` items.
 */

export const DEFAULTS = Object.freeze( {
	windowSize: 4,
	hold: 8,
	gain: 1.1,
	drop: 0.75,
} );

/**
 * Most workers for this device: one core is left for the page.
 *
 * @param {number} [cores] navigator.hardwareConcurrency.
 * @return {number} 1 to 4.
 */
export function maxWorkers(
	cores = globalThis.navigator?.hardwareConcurrency
) {
	return Math.max( 1, Math.min( ( cores || 2 ) - 1, 4 ) );
}

/**
 * @param {number} max Most workers.
 * @param {number} now Current time in ms.
 * @return {Object} Initial state.
 */
export function initialState( max, now ) {
	return {
		concurrency: 1,
		max,
		window: [],
		windowStart: now,
		previous: null,
		rate: 0,
		cooldown: 0,
	};
}

/**
 * Applies one event.
 *
 * @param {Object}                                                                         state
 * @param {{ type: 'done', megapixels: number, at: number }|{ type: 'error', at: number }} event
 * @param {Object}                                                                         [options] Thresholds (DEFAULTS).
 * @return {Object} Next state.
 */
export function step( state, event, options = DEFAULTS ) {
	if ( event.type === 'error' ) {
		return {
			...state,
			concurrency: Math.max( 1, state.concurrency - 1 ),
			window: [],
			windowStart: event.at,
			previous: null,
			cooldown: options.hold,
		};
	}
	if ( state.cooldown > 0 ) {
		return {
			...state,
			cooldown: state.cooldown - 1,
			window: [],
			windowStart: event.at,
		};
	}

	const window = [ ...state.window, event.megapixels ];
	if ( window.length < options.windowSize ) {
		return { ...state, window };
	}

	const seconds = Math.max( 0.001, ( event.at - state.windowStart ) / 1000 );
	const rate = window.reduce( ( sum, mp ) => sum + mp, 0 ) / seconds;
	const next = { ...state, window: [], windowStart: event.at, rate };

	if ( state.previous === null || rate >= state.previous * options.gain ) {
		return {
			...next,
			previous: rate,
			concurrency: Math.min( state.max, state.concurrency + 1 ),
		};
	}
	if ( rate < state.previous * options.drop ) {
		return {
			...next,
			previous: null,
			concurrency: Math.max( 1, state.concurrency - 1 ),
			cooldown: options.hold,
		};
	}
	return next; // A plateau: keep this many workers.
}
