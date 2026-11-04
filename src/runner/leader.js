/**
 * Picks one tab per (site, user) to run the queue (stage 4, Q6).
 *
 * Web Locks only exists in secure contexts, so http admin pages use a
 * `localStorage` lease instead: the leader renews a timestamp every two
 * seconds, and another tab takes over once it is 90 seconds old. The long
 * expiry outlasts the once-a-minute timers of a throttled background tab;
 * a leader that closes removes the lease, and the other tabs hear that
 * through the storage event and take over at once. A tab claims the lease,
 * then leads only if it still holds it on the next tick, so two tabs racing
 * for it settle on one. Server leases keep items from being processed
 * twice even if two tabs ever lead at once.
 */

const RENEW_MS = 2000;
const TTL_MS = 90000;

/**
 * @param {string}                                 name                Lock name (unique per site and user).
 * @param {Object}                                 handlers
 * @param {() => void}                             handlers.onLead     Called when this tab becomes the leader.
 * @param {() => void}                             [handlers.onLose]   Called if it stops being the leader (storage fallback only).
 * @param {Object}                                 [env]               Browser APIs (tests).
 * @param {Object}                                 [env.locks]         navigator.locks, or null.
 * @param {Storage}                                [env.storage]       localStorage, or null.
 * @param {() => number}                           [env.now]           Clock in ms.
 * @param {(fn: () => void, ms: number) => number} [env.setInterval]
 * @param {(timer: number) => void}                [env.clearInterval]
 * @param {Object}                                 [env.events]        Target of `storage` events (window).
 * @return {{ stop: () => void, mode: string }} Handle.
 */
export function electLeader(
	name,
	{ onLead, onLose = () => {} },
	{
		locks = globalThis.navigator?.locks,
		storage = safeStorage(),
		now = Date.now,
		setInterval: every = globalThis.setInterval.bind( globalThis ),
		clearInterval: cancel = globalThis.clearInterval.bind( globalThis ),
		events = globalThis,
	} = {}
) {
	if ( locks ) {
		return withLocks( name, onLead, locks );
	}
	if ( storage ) {
		return withStorage( name, onLead, onLose, {
			storage,
			now,
			every,
			cancel,
			events,
		} );
	}
	// No way to coordinate: lead, and rely on server leases.
	onLead();
	return { stop() {}, mode: 'none' };
}

/**
 * @param {string}     name
 * @param {() => void} onLead
 * @param {Object}     locks  navigator.locks.
 * @return {{ stop: () => void, mode: string }} Handle.
 */
function withLocks( name, onLead, locks ) {
	let stopped = false;
	let release = null;
	locks
		.request( name, () => {
			if ( stopped ) {
				return undefined;
			}
			onLead();
			// Held until stop(), or until the tab goes away.
			return new Promise( ( resolve ) => {
				release = resolve;
			} );
		} )
		.catch( () => {} );
	return {
		stop() {
			stopped = true;
			release?.();
		},
		mode: 'locks',
	};
}

/**
 * @param {string}                                 name
 * @param {() => void}                             onLead
 * @param {() => void}                             onLose
 * @param {Object}                                 env
 * @param {Storage}                                env.storage
 * @param {() => number}                           env.now
 * @param {(fn: () => void, ms: number) => number} env.every   setInterval.
 * @param {(timer: number) => void}                env.cancel  clearInterval.
 * @param {Object}                                 env.events  Target of `storage` events.
 * @return {{ stop: () => void, mode: string }} Handle.
 */
function withStorage(
	name,
	onLead,
	onLose,
	{ storage, now, every, cancel, events }
) {
	const me = Math.random().toString( 36 ).slice( 2 );
	let leading = false;

	const read = () => {
		try {
			return JSON.parse( storage.getItem( name ) || 'null' );
		} catch {
			return null;
		}
	};
	const write = () => {
		try {
			storage.setItem(
				name,
				JSON.stringify( { id: me, until: now() + TTL_MS } )
			);
		} catch {}
	};

	const tick = () => {
		const current = read();
		if ( current && current.id !== me && current.until > now() ) {
			if ( leading ) {
				leading = false;
				onLose();
			}
			return;
		}
		const confirmed = current?.id === me;
		write();
		if ( confirmed && ! leading ) {
			leading = true;
			onLead();
		}
	};

	// The leader let go (its tab closed): claim the lease now.
	const onStorage = ( event ) => {
		if ( event.key === name && event.newValue === null ) {
			tick();
		}
	};

	tick();
	const timer = every( tick, RENEW_MS );
	events?.addEventListener?.( 'storage', onStorage );
	return {
		stop() {
			cancel( timer );
			events?.removeEventListener?.( 'storage', onStorage );
			if ( read()?.id === me ) {
				try {
					storage.removeItem( name );
				} catch {}
			}
			leading = false;
		},
		mode: 'storage',
	};
}

/**
 * localStorage, or null when it's unavailable (blocked, private mode).
 *
 * @return {Storage|null} Storage.
 */
function safeStorage() {
	try {
		const storage = globalThis.localStorage;
		storage.setItem( 'open-optimizer-probe', '1' );
		storage.removeItem( 'open-optimizer-probe' );
		return storage;
	} catch {
		return null;
	}
}
