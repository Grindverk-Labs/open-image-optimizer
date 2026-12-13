/**
 * Sends the release that built this page with its requests to the plugin's
 * REST routes. After an update, the server answers a page from another
 * release with `open_optimizer_updated`, so it reloads instead of sending
 * data in a shape the server no longer reads.
 *
 * Every admin bundle imports this; the middleware is added once per page.
 */
import apiFetch from '@wordpress/api-fetch';

import { API_BASE } from '../../runner/api';

/**
 * Adds the build header to requests for the plugin's routes.
 *
 * @param {Object}                               options apiFetch options.
 * @param {(options: Object) => Promise<Object>} next    The next middleware.
 * @return {Promise<Object>} The next middleware's result.
 */
export function buildHeader( options, next ) {
	const build = window.openOptimizerBuild;
	const target = options.path ?? options.url ?? '';
	if ( ! build || ! target.includes( `${ API_BASE }/` ) ) {
		return next( options );
	}
	return next( {
		...options,
		headers: { ...options.headers, 'X-Open-Optimizer-Build': build },
	} );
}

if ( ! window.openOptimizerBuildHeader ) {
	window.openOptimizerBuildHeader = true;
	apiFetch.use( buildHeader );
}
