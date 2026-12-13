/**
 * Sends the REST protocol this page was built for with its requests to the
 * plugin's routes. After an update that changed what the browser and the
 * server exchange (Plugin::REST_PROTOCOL), the server answers a page built
 * for the old protocol with `open_optimizer_updated`, so it reloads instead
 * of sending data the server no longer reads. Updates that change nothing
 * there leave open pages working.
 *
 * Every admin bundle imports this; the middleware is added once per page.
 */
import apiFetch from '@wordpress/api-fetch';

import { API_BASE } from '../../runner/api';

/**
 * Adds the protocol header to requests for the plugin's routes.
 *
 * @param {Object}                               options apiFetch options.
 * @param {(options: Object) => Promise<Object>} next    The next middleware.
 * @return {Promise<Object>} The next middleware's result.
 */
export function protocolHeader( options, next ) {
	const protocol = window.openOptimizerProtocol;
	const target = options.path ?? options.url ?? '';
	if ( ! protocol || ! target.includes( `${ API_BASE }/` ) ) {
		return next( options );
	}
	return next( {
		...options,
		headers: {
			...options.headers,
			'X-Open-Optimizer-Protocol': String( protocol ),
		},
	} );
}

if ( ! window.openOptimizerProtocolHeader ) {
	window.openOptimizerProtocolHeader = true;
	apiFetch.use( protocolHeader );
}
