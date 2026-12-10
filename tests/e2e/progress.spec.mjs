/**
 * Progress of the queue on the Media pages: the notice under the heading
 * while uploads are optimized, its summary once they are done, and nothing
 * on a page loaded after that.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';
import path from 'node:path';

import { cleanUpAfterAll, settingsDuringAll } from './media-helpers.mjs';

test.describe.configure( { mode: 'serial', timeout: 5 * 60 * 1000 } );

cleanUpAfterAll();
settingsDuringAll( { automatic: true, setup_complete: true } );

const FIXTURES = path.resolve( import.meta.dirname, '../fixtures' );

/**
 * @param {import('@playwright/test').Page} page
 * @return {import('@playwright/test').Locator} The progress notice.
 */
const strip = ( page ) =>
	page.getByRole( 'region', { name: 'Image optimization progress' } );

test( 'uploads show their progress on Media › Add New, then a summary', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/media-new.php' );
	await expect( strip( page ) ).toBeHidden();

	await page
		.locator( '#plupload-upload-ui input[type=file]' )
		.setInputFiles( [
			path.join( FIXTURES, 'photo.jpg' ),
			path.join( FIXTURES, 'graphic-alpha.png' ),
		] );

	// Under the heading, counted in images. Jobs finished in the last minute
	// (an earlier spec) may belong to the same batch.
	await expect( strip( page ) ).toContainText( 'Optimizing images', {
		timeout: 60000,
	} );
	await expect( strip( page ) ).toContainText( /\d+ of \d+ images/ );
	await expect(
		page.locator( 'h1 ~ .open-optimizer-progress' ),
		'Moved under the heading'
	).toHaveCount( 1 );
	await expect(
		strip( page ).getByRole( 'progressbar', { name: 'Images optimized' } )
	).toBeVisible();
	const axe = await new AxeBuilder( { page } )
		.include( '.open-optimizer-progress' )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	// Once done, a summary stays until it is dismissed.
	const done = strip( page ).getByText(
		/^Optimization finished: \d+ images, .+ saved\.$/
	);
	await expect( done ).toBeVisible( { timeout: 180000 } );
	await expect(
		strip( page ).getByRole( 'progressbar', { name: 'Images optimized' } )
	).toHaveCount( 0 );
	await strip( page )
		.getByRole( 'button', { name: 'Dismiss this notice.' } )
		.click();
	await expect( strip( page ) ).toBeHidden();

	// A page loaded after the batch finished shows nothing.
	await page.goto( '/wp-admin/upload.php?mode=list' );
	await expect( page.locator( '.open-optimizer-progress' ) ).toHaveCount( 1 );
	await expect( strip( page ) ).toBeHidden();
} );

test.describe( 'client-side media pipeline (https)', () => {
	test.skip( !! process.env.OO_COMPAT_SITE, 'Needs the https dev site.' );
	test.use( { baseURL: 'https://oio.local', ignoreHTTPSErrors: true } );

	test( 'multi-file uploads on Media › Add New over https keep the batch open and finish cleanly', async ( {
		page,
	} ) => {
		await page.goto( '/wp-admin/media-new.php' );
		await expect( strip( page ) ).toBeHidden();

		await page
			.locator( '#plupload-upload-ui input[type=file]' )
			.setInputFiles( [
				path.join( FIXTURES, 'photo.jpg' ),
				path.join( FIXTURES, 'graphic-alpha.png' ),
			] );

		await expect( strip( page ) ).toContainText( 'Optimizing images', {
			timeout: 60000,
		} );
		await expect(
			strip( page ).getByText(
				/^Optimization finished: \d+ images, .+ saved\.$/
			)
		).toBeVisible( { timeout: 180000 } );
	} );
} );
