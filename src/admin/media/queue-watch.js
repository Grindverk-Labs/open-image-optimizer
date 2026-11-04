/**
 * One poll of the queue for every panel on the page. A panel with an active
 * job (run perhaps by another browser) asks to hear when that job changes;
 * the page fetches the queue every few seconds and tells only the panels
 * whose job moved on, instead of each panel polling its own status.
 */
import { restApi } from '../../runner/api';

const INTERVAL_MS = 5000;

const watchers = new Map(); // Job ID → Set of { onChange, seen }.
let timer = null;

/**
 * What a panel shows of a job: its status and item counts.
 *
 * @param {Object} job Queue summary.
 * @return {string} Signature.
 */
const signature = ( job ) => JSON.stringify( [ job.status, job.counts ] );

async function poll() {
	if ( document.hidden || ! watchers.size ) {
		return;
	}
	let active;
	try {
		( { active } = await restApi.queue( {
			scope: window.openOptimizerRunner?.canManage ? 'all' : 'mine',
			bulk: true, // Bulk jobs are few at a time (made just in time).
			perPage: 100,
		} ) );
	} catch {
		return; // Try again next time.
	}
	const byId = new Map( active.map( ( job ) => [ job.id, job ] ) );
	for ( const [ jobId, entries ] of watchers ) {
		const job = byId.get( jobId );
		// Gone from the list: finished, or not one this user can list.
		const now = job ? signature( job ) : null;
		for ( const entry of entries ) {
			if (
				now === null ||
				( entry.seen !== undefined && entry.seen !== now )
			) {
				entry.onChange();
			}
			entry.seen = now;
		}
	}
}

/**
 * Calls `onChange` when a job's status or counts change, or it leaves the
 * active list.
 *
 * @param {number}     jobId
 * @param {() => void} onChange
 * @return {() => void} Stops watching.
 */
export function watchJob( jobId, onChange ) {
	const entry = { onChange, seen: undefined };
	if ( ! watchers.has( jobId ) ) {
		watchers.set( jobId, new Set() );
	}
	watchers.get( jobId ).add( entry );
	timer ??= window.setInterval( poll, INTERVAL_MS );
	return () => {
		const entries = watchers.get( jobId );
		entries?.delete( entry );
		if ( entries && ! entries.size ) {
			watchers.delete( jobId );
		}
		if ( ! watchers.size ) {
			window.clearInterval( timer );
			timer = null;
		}
	};
}
