/**
 * The optimization log: records of optimized and skipped uploads,
 * the per-file details, own-only visibility for authors, filters, paging and
 * the page size in Screen Options, and deleting all records.
 *
 * The dev site's log holds real records, so tests look only at records of
 * images they import, and "Delete all" is answered by a stub.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';
import path from 'node:path';

import { guardSiteWide } from './disposable.mjs';
import { cleanUpAfterAll, settingsDuringAll } from './media-helpers.mjs';
import { adminId, authCookies, importMedia, wp, wpJson } from './wp.mjs';

test.describe.configure( { mode: 'serial', timeout: 3 * 60 * 1000 } );

cleanUpAfterAll();
settingsDuringAll( { automatic: true, setup_complete: true } );

const FIXTURES = path.resolve( import.meta.dirname, '../fixtures' );
const LOGS = '/wp-admin/upload.php?page=open-optimizer-logs';
const ADMIN = adminId;

/**
 * Imports a fixture with WP-CLI as a user, which queues an upload job.
 *
 * @param {number|string} user User ID.
 * @param {string}        name Fixture name.
 * @return {number} Attachment ID.
 */
const importAs = ( user, name ) =>
	importMedia( [ path.join( FIXTURES, name ) ], { user } )[ 0 ];

/**
 * @param {number} id Attachment ID.
 * @return {number} Records the attachment has.
 */
const recordCount = ( id ) =>
	wpJson(
		`echo wp_json_encode( count( OpenOptimizer\\Log\\Logger::for_attachment( ${ id } ) ) );`
	);

/**
 * @param {import('@playwright/test').Page} page
 * @return {import('@playwright/test').Locator} The records table.
 */
const records = ( page ) =>
	page.getByRole( 'table', { name: 'Optimization log records' } );

test( 'optimized and animated uploads are logged with their files', async ( {
	page,
} ) => {
	const photo = importAs( ADMIN(), 'photo.jpg' );
	const animated = importAs( ADMIN(), 'gen/animated.webp' );
	expect( recordCount( animated ), 'Logged without a runner' ).toBe( 1 );

	// Any admin page runs the upload job.
	await page.goto( `${ LOGS }&attachment=${ photo }` );
	await expect
		.poll( () => recordCount( photo ), { timeout: 60000 } )
		.toBe( 1 );
	await page.reload();
	const row = records( page ).locator( 'tbody > tr' ).first();
	await expect( row ).toContainText( 'Optimized' );
	await expect( row ).toContainText( 'JPEG 82' );
	await expect(
		page.getByText( 'Showing records of one image.' )
	).toBeVisible();

	const toggle = row.getByRole( 'button', {
		name: /^(Show|Hide) \d+ files?$/,
	} );
	await toggle.click();
	await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
	const files = page.getByRole( 'table', { name: 'Files' } );
	await expect( files.getByRole( 'rowheader' ).first() ).toHaveText( 'full' );
	await expect( files ).toContainText( 'Kept: icc' );
	const scan = await new AxeBuilder( { page } )
		.include( '#open-optimizer-logs' )
		.analyze();
	expect( scan.violations ).toEqual( [] );

	await page.goto( `${ LOGS }&attachment=${ animated }` );
	await expect( records( page ) ).toContainText( 'Skipped' );
	await expect( records( page ) ).toContainText(
		'animated images are not optimized'
	);

	// The media screen links to the image's records.
	await page.goto( `/wp-admin/post.php?post=${ photo }&action=edit` );
	await expect(
		page.getByRole( 'link', { name: 'View log' } )
	).toHaveAttribute( 'href', new RegExp( `attachment=${ photo }$` ) );
} );

test( 'a rename conflict shows its recovery details without job settings', async ( {
	page,
} ) => {
	const image = importAs( ADMIN(), 'gen/animated.webp' );
	wp(
		'eval',
		`OpenOptimizer\\Log\\Logger::log_original_rename_failure( ${ image }, '2025/01/old.jpg', '2025/01/new.jpg' );`
	);

	await page.goto( `${ LOGS }&attachment=${ image }` );
	const row = records( page ).locator( 'tbody > tr' ).first();
	await expect( row ).toContainText( 'Failed' );
	await expect( row.locator( 'td' ).nth( 5 ) ).toBeEmpty();
	await row.getByRole( 'button', { name: 'Show 1 file' } ).click();
	await expect( page.getByRole( 'table', { name: 'Files' } ) ).toContainText(
		'The original could not be moved from 2025/01/old.jpg to 2025/01/new.jpg. Check the originals folder.'
	);
} );

test( 'a rewrite marker failure explains the risk in the log', async ( {
	page,
} ) => {
	const image = importAs( ADMIN(), 'gen/animated.webp' );
	wp(
		'eval',
		`OpenOptimizer\\Log\\Logger::log_rewrite_failure( ${ image }, '2025/01/size.jpg', true );`
	);

	await page.goto( `${ LOGS }&attachment=${ image }` );
	const row = records( page ).locator( 'tbody > tr' ).first();
	await expect( row ).toContainText( 'a rewritten size could not be marked' );
	await row.getByRole( 'button', { name: 'Show 1 file' } ).click();
	await expect( page.getByRole( 'table', { name: 'Files' } ) ).toContainText(
		'The rewritten size could not be marked. Its old original or WebP may still be used.'
	);
} );

test( 'an author sees only their records, filters and pages them', async ( {
	browser,
} ) => {
	const login = `oologauthor${ Date.now() }`; // Multisite allows a-z and 0-9 only.
	const author = Number(
		wp(
			'user',
			'create',
			login,
			`${ login }@example.com`,
			'--role=author',
			'--porcelain'
		)
	);
	const context = await browser.newContext( {
		storageState: { cookies: authCookies( author ), origins: [] },
	} );
	try {
		const animated = importAs( author, 'gen/animated.webp' );
		// 51 failed records too, enough for a second page.
		wp(
			'eval',
			`global $wpdb; for ( $i = 0; $i < 51; $i++ ) { $wpdb->insert( "{$wpdb->prefix}oo_log", array( 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'attachment_id' => ${ animated }, 'user_id' => ${ author }, 'outcome' => 'failed', 'reason' => 'decode-failed', 'settings' => '{}', 'files' => '[]' ) ); }`
		);

		const page = await context.newPage();
		await page.goto( LOGS );
		await expect( page.getByText( '52 records' ) ).toBeVisible();
		await expect( page.getByLabel( 'User' ) ).toHaveCount( 0 );
		await expect(
			page.getByRole( 'button', { name: 'Delete all log records…' } )
		).toHaveCount( 0 );

		const pager = page.getByRole( 'navigation', { name: 'Log pages' } );
		await expect( pager ).toContainText( 'Page 1 of 2' );
		await pager.getByRole( 'button', { name: 'Next page' } ).click();
		await expect( pager ).toContainText( 'Page 2 of 2' );
		await expect( records( page ).locator( 'tbody > tr' ) ).toHaveCount(
			2
		);

		await page.getByLabel( 'Outcome' ).selectOption( 'skipped' );
		await expect(
			page.getByText( '1 record', { exact: true } )
		).toBeVisible();
		await expect( records( page ) ).toContainText(
			'animated images are not optimized'
		);
		await expect( pager ).toHaveCount( 0 );

		// Screen Options sets the page size per user, up to 100.
		await page.getByRole( 'button', { name: 'Screen Options' } ).click();
		const perPage = page.getByLabel( 'Number of items per page:' );
		await expect( perPage ).toHaveValue( '50' );
		await perPage.fill( '20' );
		await page.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( pager ).toContainText( 'Page 1 of 3' );
		await expect( records( page ).locator( 'tbody > tr' ) ).toHaveCount(
			20
		);
		await page.getByRole( 'button', { name: 'Screen Options' } ).click();
		await perPage.fill( '500' );
		await page.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( page.getByText( '52 records' ) ).toBeVisible();
		await expect( pager ).toHaveCount( 0 );
		await page.getByRole( 'button', { name: 'Screen Options' } ).click();
		await expect( perPage ).toHaveValue( '100' );
	} finally {
		await context.close();
		wp(
			'eval',
			`global $wpdb; $wpdb->delete( "{$wpdb->prefix}oo_log", array( 'user_id' => ${ author } ) );`
		);
		wp( 'user', 'delete', String( author ), '--yes' );
	}
} );

test( 'a slow answer for an earlier filter is not shown', async ( {
	page,
} ) => {
	const animated = importAs( ADMIN(), 'gen/animated.webp' );
	await page.goto( `${ LOGS }&attachment=${ animated }` );
	await expect( records( page ) ).toContainText( 'Skipped' );

	// The answer for "Failed" (no records) arrives after the one for "Skipped".
	await page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes( 'outcome=failed' ),
		async ( route ) => {
			await new Promise( ( resolve ) => setTimeout( resolve, 1500 ) );
			await route.continue();
		}
	);
	const outcome = page.getByLabel( 'Outcome' );
	await outcome.selectOption( 'failed' );
	await outcome.selectOption( 'skipped' );
	await expect( records( page ) ).toContainText( 'Skipped' );
	await page.waitForTimeout( 2500 );
	await expect( records( page ) ).toContainText( 'Skipped' );
	await expect( page.getByText( '1 record', { exact: true } ) ).toBeVisible();
} );

test( 'an administrator deletes all records after confirming', async ( {
	page,
} ) => {
	const id = importAs( ADMIN(), 'gen/animated.webp' );
	// The dev site's own records must survive, so on the dev site a stub answers.
	const guard = await guardSiteWide( page, '/open-optimizer/v1/logs', {
		deleted: 3,
	} );

	await page.goto( LOGS );
	await expect( page.getByLabel( 'User' ) ).toBeVisible();
	await page
		.getByRole( 'button', { name: 'Delete all log records…' } )
		.click();
	const confirm = page.getByRole( 'group', { name: 'Confirm deleting' } );
	await expect( confirm ).toContainText( 'This cannot be undone.' );
	await confirm.getByRole( 'button', { name: 'Keep them' } ).click();
	expect( guard.sent ).toEqual( [] );

	await page
		.getByRole( 'button', { name: 'Delete all log records…' } )
		.click();
	await confirm.getByRole( 'button', { name: 'Delete records' } ).click();
	await expect( confirm ).toHaveCount( 0 );
	expect( guard.sent ).toEqual( [ 'DELETE' ] );
	// On a throwaway site the records are really gone; the dev site keeps them.
	expect( recordCount( id ) ).toBe( guard.real ? 0 : 1 );
} );
