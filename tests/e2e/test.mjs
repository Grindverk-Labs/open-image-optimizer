/**
 * The Playwright `test` for every spec, with one addition: a test fails when
 * a page in it requested anything from another origin than the site under
 * test. The plugin makes no outbound requests; what WordPress itself loads
 * from WordPress.org services (avatars, emoji) is allowed.
 *
 * In Firefox it also hides `ariaLabelledByElements`: reading it crashes
 * Firefox 159 on some of our pages. Only axe reads it, and without it uses the
 * `aria-labelledby` attribute. Try removing this when Playwright is updated.
 */
import { expect, test as base } from '@playwright/test';

/** Hosts WordPress core loads from in wp-admin, not the plugin. */
const CORE_HOSTS = [ /(^|\.)gravatar\.com$/, /^s\.w\.org$/ ];

export const test = base.extend( {
	// The second argument is Playwright's `use`, renamed for the React lint.
	context: async ( { context, baseURL, browserName }, provide ) => {
		if ( browserName === 'firefox' ) {
			await context.addInitScript( () => {
				delete window.Element.prototype.ariaLabelledByElements;
			} );
		}
		const site = new URL( baseURL );
		// The dev site answers on http and https.
		const local = ( url ) =>
			url.hostname === site.hostname && url.port === site.port;
		const outside = [];
		context.on( 'request', ( request ) => {
			const url = new URL( request.url() );
			if (
				[ 'http:', 'https:', 'ws:', 'wss:' ].includes( url.protocol ) &&
				! local( url ) &&
				! CORE_HOSTS.some( ( host ) => host.test( url.hostname ) )
			) {
				outside.push( request.url() );
			}
		} );
		await provide( context );
		expect( outside, 'Requests outside the site' ).toEqual( [] );
	},
} );

export { expect };
