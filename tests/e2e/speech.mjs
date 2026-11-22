/**
 * What a screen reader hears from the page: the text of WordPress's live
 * regions (`speak()` from `@wordpress/a11y`, which `Notice` uses too) after
 * each change. Two messages spoken in one go leave only the last, as a
 * screen reader would.
 */

import { expect } from './test.mjs';

/**
 * Starts recording on every page the test opens, with the runner's status
 * for `runnerIdle`. Call before `goto`.
 *
 * @param {import('@playwright/test').Page} page
 */
export async function recordSpeech( page ) {
	await page.addInitScript( () => {
		window.__spoken = [];
		window.addEventListener( 'open-optimizer:runner', ( { detail } ) => {
			window.__runnerStatus = detail?.state?.status;
		} );
		new window.MutationObserver( ( records ) => {
			const regions = new Set(
				records.map( ( { target } ) =>
					( target.nodeType === 1
						? target
						: target.parentElement
					)?.closest( '.a11y-speak-region' )
				)
			);
			regions.forEach( ( region ) => {
				const text = region?.textContent.trim();
				if ( text ) {
					window.__spoken.push( text );
				}
			} );
		} ).observe( document, {
			childList: true,
			subtree: true,
			characterData: true,
		} );
	} );
}

/**
 * @param {import('@playwright/test').Page} page
 * @return {Promise<string[]>} Everything spoken since the page loaded.
 */
export const spoken = ( page ) => page.evaluate( () => window.__spoken );

/**
 * Waits for the runner to have nothing left to do, which is when the toolbar
 * widget would speak, and a little longer.
 *
 * @param {import('@playwright/test').Page} page
 */
export async function runnerIdle( page ) {
	await expect
		.poll( () => page.evaluate( () => window.__runnerStatus ), {
			timeout: 180000,
		} )
		.toBe( 'idle' );
	await page.waitForTimeout( 1000 );
}
