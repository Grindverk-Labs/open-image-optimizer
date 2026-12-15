/**
 * REST calls the runners make (open-optimizer/v1).
 */
import apiFetch from '@wordpress/api-fetch';

export const API_BASE = '/open-optimizer/v1';

const BASE = API_BASE;

/**
 * Fetches a file's bytes from a route that sends them instead of JSON.
 *
 * @param {string} path Route path with its query.
 * @return {Promise<ArrayBuffer>} Bytes.
 */
async function fetchBytes( path ) {
	const response = await apiFetch( { path, parse: false } ).catch(
		async ( error ) => {
			// With parse: false, apiFetch rejects with the raw Response.
			const body = error?.json
				? await error.json().catch( () => ( {} ) )
				: error;
			throw Object.assign(
				new Error( body?.message || 'Could not read the file.' ),
				{ code: body?.code, data: body?.data, status: error?.status }
			);
		}
	);
	return response.arrayBuffer();
}

/**
 * REST calls used by the runner.
 */
export const restApi = {
	/**
	 * @param {number} itemId
	 * @param {string} leaseToken
	 * @return {Promise<ArrayBuffer>} Source bytes.
	 */
	source( itemId, leaseToken ) {
		return fetchBytes(
			`${ BASE }/items/${ itemId }/source?leaseToken=${ encodeURIComponent(
				leaseToken
			) }`
		);
	},

	/**
	 * One of an attachment's files as it is now, its original, or its
	 * version in another format.
	 *
	 * @param {number}  attachmentId
	 * @param {string}  key              File key.
	 * @param {Object}  [which]
	 * @param {boolean} [which.original] The original instead.
	 * @param {string}  [which.format]   Its version in this format ('webp') instead.
	 * @return {Promise<ArrayBuffer>} File bytes.
	 */
	mediaFile( attachmentId, key, { original = false, format = '' } = {} ) {
		const params = new URLSearchParams( { key } );
		if ( original ) {
			params.set( 'original', '1' );
		}
		if ( format ) {
			params.set( 'format', format );
		}
		return fetchBytes(
			`${ BASE }/media/${ attachmentId }/file?${ params }`
		);
	},

	/**
	 * @param {number}               itemId
	 * @param {string}               leaseToken
	 * @param {Object}               report     Worker result without its bytes.
	 * @param {Blob|null}            file       Optimized file.
	 * @param {Object<string, Blob>} [versions] Versions in other formats, by format.
	 * @return {Promise<{ item: Object, jobStatus: string }>} Server outcome.
	 */
	result( itemId, leaseToken, report, file, versions = {} ) {
		const body = new FormData();
		body.append( 'leaseToken', leaseToken );
		body.append( 'report', JSON.stringify( report ) );
		if ( file ) {
			body.append( 'file', file, 'optimized' );
		}
		for ( const [ format, version ] of Object.entries( versions ) ) {
			body.append( format, version, `version.${ format }` );
		}
		return apiFetch( {
			path: `${ BASE }/items/${ itemId }/result`,
			method: 'POST',
			body,
		} );
	},

	/**
	 * Leases up to `count` items of the user's queued jobs.
	 *
	 * @param {number} count
	 * @return {Promise<{ items: Object[], jobs: Object, claimable: number, bulkWaiting: number, progress: Object, maxUploadBytes: number, leaseSeconds: number }>} Claim.
	 */
	claim( count ) {
		return apiFetch( {
			path: `${ BASE }/queue/claim`,
			method: 'POST',
			data: { count },
		} );
	},

	/**
	 * @param {Object<number, string>} leases Item ID → lease token.
	 * @return {Promise<{ lost: number[], claimable: number }>} Lost leases and queue size.
	 */
	heartbeat( leases ) {
		return apiFetch( {
			path: `${ BASE }/queue/heartbeat`,
			method: 'POST',
			data: { leases },
		} );
	},

	/**
	 * @param {Object<number, string>} leases Item ID → lease token.
	 * @return {Promise} Done.
	 */
	release( leases ) {
		return apiFetch( {
			path: `${ BASE }/queue/release`,
			method: 'POST',
			data: { leases },
			parse: false,
		} );
	},

	/**
	 * Turns the next images of the user's bulk run into jobs.
	 *
	 * @return {Promise<{ prepared: number, waiting: number }>} Images prepared and still waiting.
	 */
	bulkAdvance() {
		return apiFetch( {
			path: `${ BASE }/bulk/advance`,
			method: 'POST',
		} );
	},

	/**
	 * Leases one item (a held job's preview).
	 *
	 * @param {number} itemId
	 * @return {Promise<Object>} The lease.
	 */
	claimItem( itemId ) {
		return apiFetch( {
			path: `${ BASE }/items/${ itemId }/claim`,
			method: 'POST',
		} );
	},

	/**
	 * Sets the qualities a held (preview) job's run uses.
	 *
	 * @param {number} jobId
	 * @param {Object} quality Any of { jpeg, webp, png_lossy }.
	 * @return {Promise<{ options: Object }>} The job's options.
	 */
	setQuality( jobId, quality ) {
		return apiFetch( {
			path: `${ BASE }/jobs/${ jobId }/quality`,
			method: 'POST',
			data: { quality },
		} );
	},

	/**
	 * @param {number}                                         jobId
	 * @param {'pause'|'resume'|'release'|'takeover'|'cancel'} action
	 * @return {Promise<Object>} The job's summary.
	 */
	jobAction( jobId, action ) {
		return apiFetch( {
			path: `${ BASE }/jobs/${ jobId }/${ action }`,
			method: 'POST',
		} );
	},

	/**
	 * @param {{ scope?: string, finished?: boolean, bulk?: boolean, page?: number, perPage?: number }} [query]
	 * @return {Promise<{ active: Object[], total: number, pages: number, runs: Object[], finished?: Object[], claimable: number }>} Jobs.
	 */
	queue( {
		scope = 'mine',
		finished = false,
		bulk = false,
		page = 1,
		perPage = 50,
	} = {} ) {
		const query = new URLSearchParams( {
			scope,
			page: String( page ),
			per_page: String( perPage ),
		} );
		if ( finished ) {
			query.set( 'finished', '1' );
		}
		if ( bulk ) {
			query.set( 'bulk', '1' );
		}
		return apiFetch( { path: `${ BASE }/queue?${ query }` } );
	},

	/**
	 * Pauses or resumes everything the user's runner works on, or cancels
	 * the user's own unfinished jobs and bulk run.
	 *
	 * @param {'pause'|'resume'|'cancel'} action
	 * @return {Promise<{ changed: number, claimable: number, active: number, paused: number, bulkWaiting: number }>} What changed, and the new summary.
	 */
	queueAction( action ) {
		return apiFetch( {
			path: `${ BASE }/queue/${ action }`,
			method: 'POST',
		} );
	},

	/**
	 * @param {number}                               runId
	 * @param {'pause'|'resume'|'cancel'|'takeover'} action
	 * @return {Promise<Object>} The run's summary.
	 */
	runAction( runId, action ) {
		return apiFetch( {
			path: `${ BASE }/bulk/${ runId }/${ action }`,
			method: 'POST',
		} );
	},
};

/**
 * Posts form fields while the page unloads. sendBeacon can't send headers,
 * so the REST nonce goes in the form data.
 *
 * @param {string}                 path            Route under open-optimizer/v1.
 * @param {Object<string, string>} fields          Form fields.
 * @param {Object}                 config
 * @param {string}                 config.restRoot REST API root URL.
 * @param {string}                 config.nonce    wp_rest nonce.
 * @return {boolean} Whether the browser queued the request.
 */
function beacon( path, fields, { restRoot, nonce } ) {
	if ( ! navigator.sendBeacon ) {
		return false;
	}
	const body = new FormData();
	body.append( '_wpnonce', apiFetch.nonceMiddleware?.nonce || nonce );
	for ( const [ name, value ] of Object.entries( fields ) ) {
		body.append( name, value );
	}
	return navigator.sendBeacon(
		`${ restRoot.replace( /\/$/, '' ) }${ BASE }${ path }`,
		body
	);
}

/**
 * Gives leases back while the page unloads.
 *
 * @param {Object<number, string>} leases Item ID → lease token.
 * @param {Object}                 config { restRoot, nonce }.
 * @return {boolean} Whether the browser queued the request.
 */
export function releaseOnUnload( leases, config ) {
	return (
		Object.keys( leases ).length > 0 &&
		beacon( '/queue/release', { leases: JSON.stringify( leases ) }, config )
	);
}

/**
 * Cancels jobs while the page unloads (previews left open).
 *
 * @param {number[]} jobIds
 * @param {Object}   config { restRoot, nonce }.
 */
export function cancelOnUnload( jobIds, config ) {
	for ( const id of jobIds ) {
		beacon( `/jobs/${ id }/cancel`, {}, config );
	}
}
