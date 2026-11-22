/**
 * What screen readers hear, and where keyboard focus ends, while images are
 * optimized: the start, the end with its result and the user's own actions
 * are announced once, progress is not, and an action that removes the
 * focused button leaves focus nearby.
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

/**
 * Opens the edit screen's panel, recording what is spoken.
 *
 * @param {import('@playwright/test').Page} page
 * @param {number}                          id   Attachment ID.
 */
async function openPanel( page, id ) {
	await recordSpeech( page );
	await page.addInitScript( () =>
		window.addEventListener( 'open-optimizer:runner', ( { detail } ) => {
			window.__runnerStatus = detail?.state?.status;
		} )
	);
	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	const panel = page.locator( '#open-optimizer .open-optimizer-panel' );
	return {
		panel,
		summary: panel.locator( '.open-optimizer-panel__summary' ),
	};
}

/**
 * Waits for the runner to have nothing left to do, which is when the toolbar
 * widget would speak, and a little longer.
 *
 * @param {import('@playwright/test').Page} page
 */
async function runnerIdle( page ) {
	await expect
		.poll( () => page.evaluate( () => window.__runnerStatus ), {
			timeout: 180000,
		} )
		.toBe( 'idle' );
	await page.waitForTimeout( 1000 );
}

/**
 * Matches the requests that send an optimized file.
 *
 * @param {URL} url
 * @return {boolean} Whether it is one.
 */
const results = ( url ) =>
	/items\/\d+\/result/.test( decodeURIComponent( url.href ) );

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
	// The panel says it; the toolbar widget leaves it to the panel.
	await runnerIdle( page );
	expect( await spoken( page ) ).toEqual( [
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
	await page.route( results, async ( route ) => {
		if ( holding ) {
			await new Promise( ( resolve ) => held.push( resolve ) );
		}
		await route.continue();
	} );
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
		.poll( () => spoken( page ) )
		.toEqual( [
			'Optimization started.',
			expect.stringMatching(
				/^Optimization cancelled\. 0 of \d+ sizes replaced\.$/
			),
		] );
	await expect( summary ).toBeFocused();

	// The held files arrive after the cancel and are turned away: nothing
	// more is said, by the panel or the toolbar widget.
	holding = false;
	held.splice( 0 ).forEach( ( resolve ) => resolve() );
	await runnerIdle( page );
	expect( await spoken( page ) ).toHaveLength( 2 );
	await expect( summary ).toContainText( 'Not optimized.' );
} );

test( 'a job left running is announced by the toolbar widget, in images', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	// Hold the optimized files, so the job is not done before the page is
	// left; leaving releases them to the next page's runner.
	await page.route( results, () => new Promise( () => {} ) );
	const { panel } = await openPanel( page, id );
	await press( panel.getByRole( 'button', { name: /^Optimize/ } ) );
	await expect(
		panel.locator( '.open-optimizer-panel__progress' )
	).toContainText( 'Optimizing this image…' );
	await page.unrouteAll( { behavior: 'ignoreErrors' } );

	// No panel for it here: the widget says it, once, for this run only.
	await page.goto( '/wp-admin/index.php' );
	await expect
		.poll( () => spoken( page ), { timeout: 180000 } )
		.toEqual( [
			expect.stringMatching(
				/^Image optimization finished: 1 image, [\d.]+ (kB|MB) saved\.$/
			),
		] );
	await runnerIdle( page );
	expect( await spoken( page ) ).toHaveLength( 1 );
} );

test.describe( 'a failed load is an error notice, and is announced', () => {
	// Answered after the page has loaded, as a real failure would be: a
	// message spoken before then is lost (WordPress adds its live regions
	// when the page is ready), and a screen reader is reading the new page.
	const failed = ( message ) => async ( route ) => {
		if ( route.request().method() !== 'GET' ) {
			return route.fallback();
		}
		await new Promise( ( resolve ) => setTimeout( resolve, 1000 ) );
		return route.fulfill( {
			status: 500,
			json: { code: 'test_failed', message, data: { status: 500 } },
		} );
	};

	test( 'the panel in the Attachment details modal', async ( { page } ) => {
		const id = await uploadClassic( page, 'photo.jpg' );
		await recordSpeech( page );
		await page.route(
			( url ) =>
				new RegExp( `open-optimizer/v1/media/${ id }(?![\\d/])` ).test(
					decodeURIComponent( url.href )
				),
			failed( 'Test: the status did not load.' )
		);
		await page.goto( '/wp-admin/upload.php?mode=grid' );
		await page.locator( `.attachment[data-id="${ id }"]` ).click();
		const panel = page.locator( '.media-modal .open-optimizer-panel' );
		await expect(
			panel.locator( '.components-notice.is-error' )
		).toHaveText( /Test: the status did not load\./ );
		await expect
			.poll( () => spoken( page ) )
			.toContain( 'Test: the status did not load.' );
	} );

	test( 'the Originals card on the Settings page', async ( { page } ) => {
		await recordSpeech( page );
		await page.route(
			( url ) =>
				decodeURIComponent( url.href ).includes(
					'open-optimizer/v1/originals/usage'
				),
			failed( 'Test: the originals did not load.' )
		);
		await page.goto(
			'/wp-admin/options-general.php?page=open-optimizer-setup'
		);
		await expect(
			page.locator( '.components-notice.is-error', {
				hasText: 'Test: the originals did not load.',
			} )
		).toBeVisible();
		await expect
			.poll( () => spoken( page ) )
			.toContain( 'Test: the originals did not load.' );
	} );
} );
