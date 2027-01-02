/**
 * Processes one leased item: fetch the source, optimize it in a worker,
 * post the result. Shared by the page runner and the queue runner.
 */
import { restApi } from './api';

/** Room left in the upload limit for the other multipart fields. */
const UPLOAD_OVERHEAD = 64 * 1024;

/** Returned by runItem when the server closed the item (cancelled, taken over, lease lost). */
export const CLOSED = Symbol( 'closed' );

/**
 * @param {Object} error Rejection from apiFetch or restApi.source.
 * @return {number|undefined} HTTP status, if the server answered.
 */
export const statusOf = ( error ) => error?.status ?? error?.data?.status;

/** How often, and how far apart, a request is retried while the image is busy. */
const BUSY_TRIES = 3;
const BUSY_WAIT_MS = 2000;

/**
 * Whether the server is busy with the same attachment (its lock is held by
 * a restore or another file of the image), so the request can be retried.
 *
 * @param {Object} error
 * @return {boolean} Busy.
 */
const isBusy = ( error ) => error?.code === 'open_optimizer_locked';

/**
 * Whether an error means the item is no longer ours: 409 (closed, lease
 * revoked) or 403 because the job now belongs to someone else.
 *
 * @param {Object} error
 * @return {boolean} Closed.
 */
const isClosed = ( error ) =>
	( statusOf( error ) === 409 && ! isBusy( error ) ) ||
	( statusOf( error ) === 403 && error?.code === 'open_optimizer_not_owner' );

/**
 * Runs a request again while the image is busy, a few times.
 *
 * @template T
 * @param {() => Promise<T>}              request
 * @param {(ms: number) => Promise<void>} wait
 * @param {AbortSignal}                   [signal] Stops retrying.
 * @return {Promise<T>} Its result.
 */
async function whileBusy( request, wait, signal ) {
	for ( let attempt = 1; ; attempt++ ) {
		try {
			return await request();
		} catch ( error ) {
			if ( ! isBusy( error ) || attempt >= BUSY_TRIES ) {
				throw error;
			}
			await wait( BUSY_WAIT_MS );
			if ( signal?.aborted ) {
				throw error;
			}
		}
	}
}

const sleep = ( ms ) =>
	new Promise( ( resolve ) => globalThis.setTimeout( resolve, ms ) );

/**
 * Splits a worker result into the report the server logs, the file and its
 * versions in other formats.
 *
 * @param {Object} result Worker message.
 * @return {{ report: Object, file: Blob|null, versions: Object<string, Blob> }} Report, optimized bytes and versions by format.
 */
export function splitResult( result ) {
	const { output, type, id, versions: made, ...report } = result;
	const file =
		report.outcome === 'optimized' && output
			? new Blob( [ output ], { type: report.mime || '' } )
			: null;
	const versions = {};
	if ( made ) {
		report.versions = {};
		for ( const [ format, version ] of Object.entries( made ) ) {
			const { output: bytes, ...versionReport } = version;
			report.versions[ format ] = versionReport;
			if ( version.outcome === 'optimized' && bytes ) {
				versions[ format ] = new Blob( [ bytes ], {
					type: `image/${ format }`,
				} );
			}
		}
	}
	return { report, file, versions };
}

/**
 * The worker options for one item: the job's, with the version formats the
 * server asks for this file (none for `original_image`), and whether the
 * file only needs them (a bulk run, `versionsOnly`).
 *
 * @param {Object} options Job options.
 * @param {Object} item    Lease payload.
 * @return {Object} Worker options.
 */
export const itemOptions = ( options, item ) => ( {
	...options,
	targets: item.targets ?? [],
	versionsOnly: Boolean( item.versionsOnly ),
	servedBytes: item.servedBytes ?? 0,
} );

/**
 * Drops what would push the request over the server's upload limit: the
 * versions first, then the file.
 *
 * @param {Object}               report
 * @param {Blob|null}            file
 * @param {Object<string, Blob>} versions
 * @param {number}               [maxUploadBytes]
 * @return {{ report: Object, file: Blob|null, versions: Object<string, Blob> }} What fits.
 */
function fitUpload( report, file, versions, maxUploadBytes ) {
	if ( ! maxUploadBytes ) {
		return { report, file, versions };
	}
	const room = maxUploadBytes - UPLOAD_OVERHEAD;
	const fileBytes = file?.size ?? 0;
	const total = Object.values( versions ).reduce(
		( sum, blob ) => sum + blob.size,
		fileBytes
	);
	if ( total > room && Object.keys( versions ).length ) {
		const tooLarge = { outcome: 'skipped', reason: 'upload-too-large' };
		report = {
			...report,
			versions: Object.fromEntries(
				Object.entries( report.versions ).map(
					( [ format, version ] ) => [
						format,
						versions[ format ]
							? { ...version, ...tooLarge }
							: version,
					]
				)
			),
		};
		versions = {};
	}
	if ( fileBytes > room ) {
		// PHP would refuse it, or drop the whole request.
		report = { ...report, outcome: 'skipped', reason: 'upload-too-large' };
		file = null;
	}
	return { report, file, versions };
}

/**
 * Processes one item until the server records a final status.
 *
 * @param {Object}                        item
 * @param {Object}                        options               Worker options.
 * @param {Object}                        deps
 * @param {Object}                        deps.worker           From createWorkerClient().
 * @param {Object}                        [deps.api]            REST calls (restApi).
 * @param {Object}                        deps.support          browserSupport() result.
 * @param {Object}                        [deps.prepared]       { report, file, versions } to post instead of optimizing.
 * @param {number}                        [deps.maxUploadBytes] Largest file the server accepts.
 * @param {(ms: number) => Promise<void>} [deps.wait]           Delay between busy retries (tests).
 * @param {Object}                        [deps.hints]          createHints(): what the image's other sizes found.
 * @param {AbortSignal}                   [deps.signal]         Aborted when the runner stops: the item is dropped.
 * @return {Promise<Object|symbol>} Final item result with fileKey and jobStatus, or CLOSED.
 */
export async function runItem(
	item,
	options,
	{
		worker,
		api = restApi,
		support,
		prepared,
		maxUploadBytes,
		wait = sleep,
		hints,
		signal,
	}
) {
	// The server re-queues a failed item once, so at most two rounds. Once
	// the runner stops (signal), the item is dropped at the next step: no
	// encoding with a fresh worker, no retry, no result.
	for ( let round = 0; ; round++ ) {
		if ( signal?.aborted ) {
			return CLOSED;
		}
		let report;
		let file = null;
		let versions = {};
		if ( prepared && round === 0 ) {
			( { report, file, versions = {} } = prepared );
		} else if ( ! support.supported ) {
			report = {
				outcome: 'skipped',
				reason: 'browser-unsupported',
				detail: support.missing.join( ', ' ),
			};
		} else {
			let source;
			try {
				source = await whileBusy(
					() =>
						withRetry( () =>
							api.source( item.id, item.leaseToken )
						),
					wait,
					signal
				);
			} catch ( error ) {
				// 404: the file or its original is gone; record that and go on.
				// 409: the item was closed elsewhere. Anything else (signed
				// out, network down) stops the run, which stays resumable.
				if ( isClosed( error ) || signal?.aborted ) {
					return CLOSED;
				}
				if ( statusOf( error ) !== 404 ) {
					throw error;
				}
				const reasons = {
					open_optimizer_original_missing: 'original-missing',
					// No longer allowed, e.g. originals deleted mid-job.
					open_optimizer_ineligible: error.data?.reason,
				};
				report = {
					outcome: 'failed',
					reason: reasons[ error.code ] || 'missing',
					detail: error.message,
				};
			}
			if ( signal?.aborted ) {
				return CLOSED;
			}
			if ( source ) {
				const known = hints?.of( item.jobId );
				try {
					( { report, file, versions } = splitResult(
						await worker.optimize( source, {
							...itemOptions( options, item ),
							...( known && { hints: known } ),
						} )
					) );
					hints?.learn( item.jobId, report );
				} catch ( error ) {
					report = {
						outcome: 'failed',
						reason: 'worker-error',
						detail: String( error?.message || error ),
					};
				}
			}
		}
		( { report, file, versions } = fitUpload(
			report,
			file,
			versions,
			maxUploadBytes
		) );
		// Also covers a worker ended by stop() mid-encode ("worker-error").
		if ( signal?.aborted ) {
			return CLOSED;
		}
		let response;
		try {
			response = await whileBusy(
				() =>
					api.result(
						item.id,
						item.leaseToken,
						report,
						file,
						versions
					),
				wait,
				signal
			);
		} catch ( error ) {
			if ( isClosed( error ) || signal?.aborted ) {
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
export async function withRetry( request ) {
	try {
		return await request();
	} catch ( error ) {
		if ( statusOf( error ) < 500 ) {
			throw error;
		}
		return request();
	}
}
