/**
 * Reports this browser's capability check to the site once per session, for
 * Site Health › Info (stage 8). It stays on the site: the user copies it
 * into a report.
 */
import apiFetch from '@wordpress/api-fetch';

import { API_BASE } from './api';
import { browserSupport } from './support';

/**
 * @param {string}                 key            sessionStorage key (per site and user).
 * @param {Object}                 [deps]
 * @param {Object}                 [deps.scope]   Global object (defaults to globalThis).
 * @param {Object}                 [deps.storage] sessionStorage.
 * @param {(o: Object) => Promise} [deps.fetch]   apiFetch.
 * @return {Promise<boolean>} Whether a report was sent.
 */
export async function reportBrowser(
	key,
	{
		scope = globalThis,
		storage = scope.sessionStorage,
		fetch = apiFetch,
	} = {}
) {
	try {
		if ( storage?.getItem( key ) ) {
			return false;
		}
	} catch {
		// Storage blocked: report every page instead.
	}
	const { supported, missing } = browserSupport( scope );
	try {
		await fetch( {
			path: `${ API_BASE }/diagnostics/browser`,
			method: 'POST',
			data: {
				supported,
				missing,
				cores: scope.navigator?.hardwareConcurrency || 0,
			},
		} );
	} catch {
		return false; // Try again on the next page.
	}
	try {
		storage?.setItem( key, '1' );
	} catch {}
	return true;
}
