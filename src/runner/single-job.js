/**
 * Runs one job's items in order in one worker, on the page that started
 * it. Stage 4's queue runner replaces this for site-wide work.
 *
 * For each queued item: fetch the source → optimize in the worker → post
 * the result. The server queues a failed item once more (retry once); a
 * network error stops the run and leaves the job resumable.
 */
import apiFetch from '@wordpress/api-fetch';

import { browserSupport } from './support';

const BASE = '/open-optimizer/v1';

/** Room left in the upload limit for the other multipart fields. */
const UPLOAD_OVERHEAD = 64 * 1024;

/** Returned by runItem when the server closed the item (job cancelled elsewhere). */
const CLOSED = Symbol( 'closed' );

/**
 * @param {Object} error Rejection from apiFetch or restApi.source.
 * @return {number|undefined} HTTP status, if the server answered.
 */
const statusOf = ( error ) => error?.status ?? error?.data?.status;

/**
 * REST calls used by the runner.
 */
export const restApi = {
	/**
	 * @param {number} itemId
	 * @param {string} leaseToken
	 * @return {Promise<ArrayBuffer>} Source bytes.
	 */
	async source( itemId, leaseToken ) {
		const response = await apiFetch( {
			path: `${ BASE }/items/${ itemId }/source?leaseToken=${ encodeURIComponent(
				leaseToken
			) }`,
			parse: false,
		} ).catch( async ( error ) => {
			// With parse: false, apiFetch rejects with the raw Response.
			const body = error?.json
				? await error.json().catch( () => ( {} ) )
				: error;
			throw Object.assign(
				new Error( body?.message || 'Could not read the file.' ),
				{ code: body?.code, data: body?.data, status: error?.status }
			);
		} );
		return response.arrayBuffer();
	},

	/**
	 * @param {number}    itemId
	 * @param {string}    leaseToken
	 * @param {Object}    report     Worker result without its bytes.
	 * @param {Blob|null} file       Optimized file.
	 * @return {Promise<{ item: Object, jobStatus: string }>} Server outcome.
	 */
	result( itemId, leaseToken, report, file ) {
		const body = new FormData();
		body.append( 'leaseToken', leaseToken );
		body.append( 'report', JSON.stringify( report ) );
		if ( file ) {
			body.append( 'file', file, 'optimized' );
		}
		return apiFetch( {
			path: `${ BASE }/items/${ itemId }/result`,
			method: 'POST',
			body,
		} );
	},
};

/**
 * Splits a worker result into the report the server logs and the file.
 *
 * @param {Object} result Worker message.
 * @return {{ report: Object, file: Blob|null }} Report and optimized bytes.
 */
export function splitResult( result ) {
	const { output, type, id, ...report } = result;
	const file =
		report.outcome === 'optimized' && output
			? new Blob( [ output ], { type: report.mime || '' } )
			: null;
	return { report, file };
}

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
 * Processes one item until the server records a final status.
 *
 * @param {Object} item
 * @param {Object} options               Worker options.
 * @param {Object} deps
 * @param {Object} deps.worker           From createWorkerClient().
 * @param {Object} deps.api              REST calls.
 * @param {Object} deps.support          browserSupport() result.
 * @param {Object} [deps.prepared]       { report, file } to post instead of optimizing.
 * @param {number} [deps.maxUploadBytes] Largest file the server accepts.
 * @return {Promise<Object|symbol>} Final item result with fileKey and jobStatus, or CLOSED.
 */
async function runItem(
	item,
	options,
	{ worker, api, support, prepared, maxUploadBytes }
) {
	// The server re-queues a failed item once, so at most two rounds.
	for ( let round = 0; ; round++ ) {
		let report;
		let file = null;
		if ( prepared && round === 0 ) {
			( { report, file } = prepared );
		} else if ( ! support.supported ) {
			report = {
				outcome: 'skipped',
				reason: 'browser-unsupported',
				detail: support.missing.join( ', ' ),
			};
		} else {
			let source;
			try {
				source = await withRetry( () =>
					api.source( item.id, item.leaseToken )
				);
			} catch ( error ) {
				// 404: the file or its backup is gone; record that and go on.
				// 409: the item was closed elsewhere. Anything else (signed
				// out, network down) stops the run, which stays resumable.
				if ( statusOf( error ) === 409 ) {
					return CLOSED;
				}
				if ( statusOf( error ) !== 404 ) {
					throw error;
				}
				const reasons = {
					open_optimizer_backup_missing: 'backup-missing',
					// No longer allowed, e.g. backups deleted mid-job.
					open_optimizer_ineligible: error.data?.reason,
				};
				report = {
					outcome: 'failed',
					reason: reasons[ error.code ] || 'missing',
					detail: error.message,
				};
			}
			if ( source ) {
				try {
					( { report, file } = splitResult(
						await worker.optimize( source, options )
					) );
				} catch ( error ) {
					report = {
						outcome: 'failed',
						reason: 'worker-error',
						detail: String( error?.message || error ),
					};
				}
			}
		}
		if (
			file &&
			maxUploadBytes &&
			file.size > maxUploadBytes - UPLOAD_OVERHEAD
		) {
			// PHP would refuse it, or drop the whole request.
			report = {
				...report,
				outcome: 'skipped',
				reason: 'upload-too-large',
			};
			file = null;
		}
		let response;
		try {
			response = await api.result(
				item.id,
				item.leaseToken,
				report,
				file
			);
		} catch ( error ) {
			if ( statusOf( error ) === 409 ) {
				return CLOSED;
			}
			throw error;
		}
		if ( response.item.status !== 'queued' || round > 0 ) {
			return {
				...response.item,
				fileKey: item.fileKey,
				jobStatus: response.jobStatus,
			};
		}
	}
}

/**
 * Runs a request, retrying once on a network or server (5xx) error.
 *
 * @template T
 * @param {() => Promise<T>} request
 * @return {Promise<T>} Its result.
 */
async function withRetry( request ) {
	try {
		return await request();
	} catch ( error ) {
		if ( statusOf( error ) < 500 ) {
			throw error;
		}
		return request();
	}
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
