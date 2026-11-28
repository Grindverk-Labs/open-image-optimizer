/**
 * The before/after preview (stage 3, S2/S3): optimizes the main file of a
 * held job without posting the result.
 */
import { restApi } from './api';
import { itemOptions, splitResult, withRetry } from './item';

/**
 * Optimizes the main (full/scaled) file of a job without posting the
 * result, for the before/after preview (S2, S3).
 *
 * @param {Object} job
 * @param {Object} deps
 * @param {Object} deps.worker From createWorkerClient().
 * @param {string} deps.key    File key of the main file.
 * @param {Object} [deps.api]  REST calls (restApi).
 * @return {Promise<{ item: Object, original: Blob, report: Object, file: Blob|null, copies: Object<string, Blob> }>} Preview.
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
	const { report, file, copies } = splitResult(
		await worker.optimize( source, itemOptions( job.options, item ) )
	);
	const original = new Blob( [ copy ], { type: report.mime || '' } );
	return { item, original, report, file, copies };
}
