/**
 * Runs one job's items in order in one worker, on the page that started
 * it (stage 3). Replaced by the queue runner when the media panel moves
 * onto it (notes/stage-4.md, step 6).
 *
 * For each queued item: fetch the source → optimize in the worker → post
 * the result. The server queues a failed item once more (retry once); a
 * network error stops the run and leaves the job resumable.
 */
import { restApi } from './api';
import { CLOSED, runItem, splitResult, withRetry } from './item';
import { browserSupport } from './support';

export { restApi } from './api';
export { splitResult } from './item';

/**
 * @param {Object}                     job               Job payload: { id, options, items }.
 * @param {Object}                     deps
 * @param {Object}                     deps.worker       From createWorkerClient().
 * @param {Object}                     [deps.api]        REST calls (restApi).
 * @param {Object}                     [deps.support]    browserSupport() result.
 * @param {(progress: Object) => void} [deps.onProgress] Called with { done, total, current?, last? }.
 * @param {Object}                     [deps.signal]     AbortSignal; stops between items.
 * @param {Map<number, Object>}        [deps.prepared]   Item ID → { report, file } already optimized (preview).
 * @return {Promise<{ status: string, results: Object[], jobStatus?: string }>} Outcome.
 */
export async function runJob(
	job,
	{
		worker,
		api = restApi,
		support = browserSupport(),
		onProgress = () => {},
		signal,
		prepared = new Map(),
	}
) {
	const total = job.items.length;
	const queue = job.items.filter( ( item ) => item.status === 'queued' );
	const results = [];
	let done = total - queue.length;
	let jobStatus;

	for ( const item of queue ) {
		if ( signal?.aborted ) {
			return { status: 'stopped', results, jobStatus };
		}
		onProgress( { done, total, current: item } );
		const last = await runItem( item, job.options, {
			worker,
			api,
			support,
			prepared: prepared.get( item.id ),
			maxUploadBytes: job.maxUploadBytes,
		} );
		if ( last === CLOSED ) {
			return { status: 'stopped', results, jobStatus };
		}
		results.push( last );
		jobStatus = last.jobStatus;
		onProgress( { done: ++done, total, last } );
		if ( jobStatus && jobStatus !== 'running' && jobStatus !== 'queued' ) {
			break; // Cancelled elsewhere, or finished.
		}
	}
	return { status: 'finished', results, jobStatus };
}

/**
 * Optimizes the main (full/scaled) file of a job without posting the
 * result, for the before/after preview (S2, S3).
 *
 * @param {Object} job
 * @param {Object} deps
 * @param {Object} deps.worker From createWorkerClient().
 * @param {string} deps.key    File key of the main file.
 * @param {Object} [deps.api]  REST calls (restApi).
 * @return {Promise<{ item: Object, original: Blob, report: Object, file: Blob|null }>} Preview.
 */
export async function previewFirst( job, { worker, key, api = restApi } ) {
	const item = job.items.find(
		( i ) => i.fileKey === key && i.status === 'queued'
	);
	if ( ! item ) {
		throw new Error( 'The main image file cannot be previewed.' );
	}
	const source = await withRetry( () =>
		api.source( item.id, item.leaseToken )
	);
	// Keep a copy to show: the worker takes ownership of `source`.
	const copy = source.slice( 0 );
	const { report, file } = splitResult(
		await worker.optimize( source, job.options )
	);
	const original = new Blob( [ copy ], { type: report.mime || '' } );
	return { item, original, report, file };
}
