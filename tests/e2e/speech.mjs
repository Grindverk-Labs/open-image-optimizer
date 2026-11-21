/**
 * What a screen reader hears from the page: the text of WordPress's live
 * regions (`speak()` from `@wordpress/a11y`, which `Notice` uses too) after
 * each change. Two messages spoken in one go leave only the last, as a
 * screen reader would.
 */

/**
 * Starts recording on every page the test opens. Call before `goto`.
 *
 * @param {import('@playwright/test').Page} page
 */
export async function recordSpeech( page ) {
	await page.addInitScript( () => {
		window.__spoken = [];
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
