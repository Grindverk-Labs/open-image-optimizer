/**
 * What screen readers hear, and where keyboard focus ends, while images are
 * optimized: the start, the end with its result and the user's own actions
 * are announced, progress is not, and an action that removes the focused
 * button leaves focus nearby.
 */
import { expect, test } from './test.mjs';

import {
	cleanUpAfterAll,
	settingsDuringAll,
	uploadClassic,
} from './media-helpers.mjs';
import { recordSpeech, spoken } from './speech.mjs';

test.describe.configure( { mode: 'serial', timeout: 4 * 60 * 1000 } );

cleanUpAfterAll();
settingsDuringAll( { automatic: false } );

// The toolbar widget's own message; step 3 of the announcements plan makes
// it quiet for a job a panel announced.
const panelOnly = ( messages ) =>
	messages.filter( ( m ) => ! m.startsWith( 'Image optimization finished' ) );

/**
 * Opens the edit screen's panel, recording what is spoken.
 *
 * @param {import('@playwright/test').Page} page
 * @param {number}                          id   Attachment ID.
 */
async function openPanel( page, id ) {
	await recordSpeech( page );
	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	const panel = page.locator( '#open-optimizer .open-optimizer-panel' );
	return {
		panel,
		summary: panel.locator( '.open-optimizer-panel__summary' ),
	};
}

/**
 * Presses a button with the keyboard, as a screen reader user would.
 *
 * @param {import('@playwright/test').Locator} button
 */
async function press( button ) {
	await button.focus();
	await button.press( 'Enter' );
}

test( 'optimize and restore: the start, the end, and focus on the summary', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	const { panel, summary } = await openPanel( page, id );

	await press( panel.getByRole( 'button', { name: /^Optimize/ } ) );
	const restore = panel.getByRole( 'button', {
		name: 'Restore original images',
	} );
	await expect( restore ).toBeEnabled( { timeout: 180000 } );
	await expect
		.poll( async () => panelOnly( await spoken( page ) ) )
		.toEqual( [
			'Optimization started.',
			expect.stringMatching(
				/^Optimization finished\. [1-9]\d* of \d+ sizes replaced\.$/
			),
		] );
	await expect( summary ).toBeFocused();

	const before = ( await spoken( page ) ).length;
	await press( restore );
	await expect( summary ).toContainText( 'Not optimized.' );
	await expect
		.poll( async () => ( await spoken( page ) ).slice( before ) )
		.toEqual( [ 'Original images restored.' ] );
	await expect( summary ).toBeFocused();
} );

test( 'cancel: announced with its result, and focus on the summary', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	// Hold the optimized files, so the job is still running when cancelled.
	const held = [];
	let holding = true;
	let answered = 0;
	const results = ( url ) =>
		/items\/\d+\/result/.test( decodeURIComponent( url ) );
	page.on( 'response', ( response ) => {
		answered += results( response.url() ) ? 1 : 0;
	} );
	await page.route(
		( url ) => results( url.href ),
		async ( route ) => {
			if ( holding ) {
				await new Promise( ( resolve ) => held.push( resolve ) );
			}
			await route.continue();
		}
	);
	const { panel, summary } = await openPanel( page, id );

	await press( panel.getByRole( 'button', { name: /^Optimize/ } ) );
	await expect(
		panel.locator( '.open-optimizer-panel__progress' )
	).toContainText( 'Optimizing this image…' );
	await press( panel.getByRole( 'button', { name: 'Cancel optimization' } ) );
	await expect(
		panel.getByRole( 'button', { name: /^Optimize/ } )
	).toBeVisible();
	await expect
		.poll( async () => panelOnly( await spoken( page ) ) )
		.toEqual( [
			'Optimization started.',
			expect.stringMatching(
				/^Optimization cancelled\. 0 of \d+ sizes replaced\.$/
			),
		] );
	await expect( summary ).toBeFocused();

	// The held files arrive after the cancel and are turned away: nothing
	// more is said by the panel.
	holding = false;
	const count = held.length;
	held.splice( 0 ).forEach( ( resolve ) => resolve() );
	await expect.poll( () => answered ).toBeGreaterThanOrEqual( count );
	// The panel refreshes 300 ms after the runner's last event.
	await page.waitForTimeout( 1000 );
	expect( panelOnly( await spoken( page ) ) ).toHaveLength( 2 );
	await expect( summary ).toContainText( 'Not optimized.' );
} );
