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
