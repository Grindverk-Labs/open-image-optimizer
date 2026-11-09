/**
 * Diagnostics (stage 8): the runner reports this browser once per session,
 * and Site Health › Info shows the report in the plugin's section.
 */
import { expect, test } from './test.mjs';

const REPORT = '/open-optimizer/v1/diagnostics/browser';
const reported = ( response ) =>
	decodeURIComponent( response.url() ).includes( REPORT ) &&
	response.request().method() === 'POST';

test( 'the browser report reaches Site Health › Info', async ( { page } ) => {
	const sent = page.waitForResponse( reported );
	await page.goto( '/wp-admin/index.php' );
	const response = await sent;
	expect( response.status() ).toBe( 200 );
	const saved = await response.json();
	expect( saved ).toMatchObject( { supported: true, missing: [] } );
	expect( saved.cores ).toBeGreaterThan( 0 );
	expect( saved.user_agent ).toBe(
		await page.evaluate( () => navigator.userAgent )
	);

	// Once per session: the next page doesn't send it again.
	let again = false;
	page.on( 'response', ( r ) => {
		again ||= reported( r );
	} );
	await page.goto( '/wp-admin/site-health.php?tab=debug' );
	const section = page.getByRole( 'button', { name: 'Image Optimizer' } );
	await section.click();
	const panel = page.locator(
		'#health-check-accordion-block-open-optimizer'
	);
	await expect( panel.getByText( 'Your browser' ) ).toBeVisible();
	await expect( panel ).toContainText( `${ saved.user_agent }; supported;` );
	await expect( panel ).toContainText( 'Original copies location' );
	expect( again ).toBe( false );
} );
