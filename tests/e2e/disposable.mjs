/**
 * Site-wide destructive actions (delete every log record, every original,
 * put every image back) reach the server only on a throwaway site. The dev
 * site's data belongs to its owner, so there they are answered by a stub.
 *
 * `bin/compat test` sets OO_DISPOSABLE_SITE=1 for its sites, which
 * `bin/compat destroy` drops. Set by hand, it is refused for the dev site.
 */
import fs from 'node:fs';
import path from 'node:path';

import { WP_PATH } from './wp.mjs';

/**
 * A path with its symbolic links resolved, so a link to the dev site is
 * recognized; the plain path when it doesn't exist.
 *
 * @param {string} where Path.
 * @return {string} Canonical path.
 */
const canonical = ( where ) => {
	try {
		return fs.realpathSync( where );
	} catch {
		return path.resolve( where );
	}
};

/** The dev site, never disposable. */
const DEV_HOST = 'oio.local';
const DEV_PATH = canonical(
	path.resolve( import.meta.dirname, '../../../../..' )
);

/**
 * Whether the site under test is a throwaway one.
 *
 * @return {boolean} Disposable.
 * @throws {Error} When the flag is set for the dev site.
 */
export function disposableSite() {
	if ( process.env.OO_DISPOSABLE_SITE !== '1' ) {
		return false;
	}
	const base = process.env.WP_BASE_URL;
	const host = base ? new URL( base ).hostname : DEV_HOST;
	if ( host === DEV_HOST || canonical( WP_PATH ) === DEV_PATH ) {
		throw new Error(
			'OO_DISPOSABLE_SITE is set, but the tests point at the dev site. Run them through bin/compat test.'
		);
	}
	return true;
}

/**
 * Lets reads of an endpoint through and stands between the page and
 * anything else sent to it: a stub answers on the dev site, the server
 * on a disposable one. apiFetch sends DELETE as a POST with an
 * X-HTTP-Method-Override header, so every non-GET request counts.
 *
 * @param {import('@playwright/test').Page} page   Page.
 * @param {string}                          match  Part of the decoded URL, e.g. "/open-optimizer/v1/logs".
 * @param {Object}                          answer The stub's JSON answer.
 * @return {Promise<{ real: boolean, sent: string[] }>} Whether requests reach the server, and the methods sent (the override when there is one).
 */
export async function guardSiteWide( page, match, answer ) {
	const guard = { real: disposableSite(), sent: [] };
	await page.route(
		( url ) => decodeURIComponent( url.toString() ).includes( match ),
		( route ) => {
			const request = route.request();
			if ( request.method() === 'GET' ) {
				return route.continue();
			}
			guard.sent.push(
				request.headers()[ 'x-http-method-override' ] ||
					request.method()
			);
			return guard.real
				? route.continue()
				: route.fulfill( { json: answer } );
		}
	);
	return guard;
}
