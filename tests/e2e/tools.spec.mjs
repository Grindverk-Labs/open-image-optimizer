/**
 * Tools › Image Optimizer: putting the original images back, with progress,
 * one action at a time, and who can open the page. Deleting originals and
 * WebP versions there is covered by a11y.spec and webp-versions.spec.
 */
import { expect, test } from './test.mjs';
import path from 'node:path';

import { disposableSite } from './disposable.mjs';
import { recordSpeech, spoken } from './speech.mjs';
import { authCookies, wp, wpJson } from './wp.mjs';

const TOOLS = '/wp-admin/tools.php?page=open-optimizer-tools';

/**
 * Answers the page's originals usage request.
 *
 * @param {import('@playwright/test').Page} page       Page.
 * @param {number}                          bytes      Space the originals use.
 * @param {number}                          restorable Images still optimized with originals.
 */
const stubUsage = ( page, bytes, restorable ) =>
	page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes( '/originals/usage' ),
		( route ) => route.fulfill( { json: { bytes, restorable } } )
	);

/**
 * The Originals card.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} Card.
 */
const originalsCard = ( page ) =>
	page
		.locator( '.components-card' )
		.filter( { has: page.getByRole( 'heading', { name: 'Originals' } ) } );

test( 'puts the original images back now, with progress', async ( {
	page,
} ) => {
	await stubUsage( page, 5 * 1024 * 1024, 3 );
	// Site-wide and destructive: never let it reach the server.
	let release;
	const held = new Promise( ( resolve ) => ( release = resolve ) );
	const asked = [];
	await page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes(
				'/originals/restore'
			),
		async ( route ) => {
			const after = route.request().postDataJSON()?.after;
			asked.push( after );
			if ( after === 0 ) {
				return route.fulfill( {
					json: {
						after: 5,
						done: false,
						restored: 2,
						partly: 0,
						unchanged: 0,
						failed: 0,
						version_failed: 0,
					},
				} );
			}
			await held;
			return route.fulfill( {
				json: {
					after: 9,
					done: true,
					restored: 1,
					partly: 0,
					unchanged: 0,
					failed: 0,
					version_failed: 0,
				},
			} );
		}
	);
	await recordSpeech( page );
	await page.goto( TOOLS );
	const card = originalsCard( page );
	await expect( card ).toContainText(
		'3 images are optimized and have their originals.'
	);

	const button = card.getByRole( 'button', {
		name: 'Put the original images back now',
	} );
	await button.focus();
	await page.keyboard.press( 'Enter' );
	await expect( card.getByText( '2 of 3 images' ) ).toBeVisible();
	await expect(
		card.getByRole( 'progressbar', {
			name: 'Putting the original images back',
		} )
	).toHaveAttribute( 'value', '2' );
	// Deleting the originals now would leave the rest of the images optimized.
	await expect(
		card.getByRole( 'button', { name: 'Delete all originals…' } )
	).toBeDisabled();
	// Putting images back deletes their WebP versions: their size loads again.
	const reloaded = page.waitForRequest( ( request ) =>
		decodeURIComponent( request.url() ).includes(
			'/open-optimizer/v1/versions'
		)
	);
	release();
	await reloaded;

	const result = card.getByText( 'Original images put back: 3 images.', {
		exact: true,
	} );
	await expect( result ).toBeVisible();
	await expect( button ).toHaveCount( 0 );
	expect( asked ).toEqual( [ 0, 5 ] );
	// Restoring deletes WebP versions, which cached pages still name.
	await expect(
		card.getByText( /^If your site uses a page cache or CDN, purge it/ )
	).toBeVisible();
	// The button is gone: focus goes to the result.
	await expect( result.locator( '..' ) ).toBeFocused();
	expect( await spoken( page ) ).toEqual( [
		'Putting the original images back.',
		'Original images put back: 3 images.',
	] );
} );

test( 'an image put back in part is still to do', async ( { page } ) => {
	await stubUsage( page, 1024, 1 );
	// Site-wide and destructive: never let it reach the server.
	await page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes(
				'/originals/restore'
			),
		( route ) =>
			route.fulfill( {
				json: {
					after: 7,
					done: true,
					restored: 0,
					partly: 1,
					unchanged: 0,
					failed: 0,
					version_failed: 0,
					failed_ids: [],
				},
			} )
	);
	await recordSpeech( page );
	await page.goto( TOOLS );
	const card = originalsCard( page );
	const button = card.getByRole( 'button', {
		name: 'Put the original images back now',
	} );
	await button.focus();
	await page.keyboard.press( 'Enter' );

	const result =
		'Original images put back: 0 images. 1 image was put back in part: files changed since it was optimized were left as they are.';
	await expect( card.getByText( result, { exact: true } ) ).toBeVisible();
	// Its changed file is still optimized: the button stays, with focus.
	await expect( button ).toBeEnabled();
	await expect( button ).toBeFocused();
	expect( await spoken( page ) ).toEqual( [
		'Putting the original images back.',
		result,
	] );
} );

test( 'says why the originals could not be put back', async ( { page } ) => {
	await stubUsage( page, 1024, 1 );
	await page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes(
				'/originals/restore'
			),
		( route ) =>
			route.fulfill( {
				status: 409,
				json: {
					code: 'open_optimizer_busy',
					message:
						'Wait for running optimizations to finish or cancel them first.',
				},
			} )
	);
	await recordSpeech( page );
	await page.goto( TOOLS );
	const button = originalsCard( page ).getByRole( 'button', {
		name: 'Put the original images back now',
	} );
	await button.focus();
	await page.keyboard.press( 'Enter' );
	await expect(
		originalsCard( page ).getByText(
			'Wait for running optimizations to finish or cancel them first.'
		)
	).toBeVisible();
	await expect( button ).toBeFocused();
	await expect
		.poll( () => spoken( page ) )
		.toEqual( [
			'Putting the original images back.',
			'Wait for running optimizations to finish or cancel them first.',
		] );
} );

test( 'puts every image back for real on a throwaway site', async ( {
	page,
} ) => {
	test.skip(
		! disposableSite(),
		'Site-wide: only on a throwaway site (bin/compat test).'
	);
	const id = Number(
		wp(
			'media',
			'import',
			path.resolve( import.meta.dirname, '../fixtures/photo.jpg' ),
			'--porcelain'
		)
	);
	// Cleaned up from here on, whatever fails.
	try {
		const sha1s = () =>
			wpJson(
				`echo wp_json_encode( array_map( fn( $f ) => sha1_file( $f['path'] ), OpenOptimizer\\Media\\FileSet::for_attachment( ${ id }, false ) ) );`
			);
		const before = sha1s();
		// Optimized as far as Restore can tell: originals kept, files
		// rewritten, and a record of what was written.
		wp(
			'eval',
			`foreach ( OpenOptimizer\\Media\\FileSet::for_attachment( ${ id } ) as $key => $f ) {
				OpenOptimizer\\Originals\\OriginalStore::keep( ${ id }, $f );
				file_put_contents( $f['path'], 'optimized ' . $key );
				OpenOptimizer\\Media\\State::record_file( ${ id }, $key, array( 'optimized_sha1' => sha1_file( $f['path'] ) ) );
			}`
		);
		expect( sha1s() ).not.toEqual( before );

		await page.goto( TOOLS );
		const card = originalsCard( page );
		await card
			.getByRole( 'button', {
				name: 'Put the original images back now',
			} )
			.click();
		await expect(
			card.getByText( /^Original images put back: \d+ images?\.$/ )
		).toBeVisible();
		expect( sha1s() ).toEqual( before );
	} finally {
		wp( 'post', 'delete', String( id ), '--force' );
	}
} );

test( 'says when there is nothing to put back or delete', async ( {
	page,
} ) => {
	await stubUsage( page, 0, 0 );
	await page.goto( TOOLS );
	const card = originalsCard( page );
	await expect(
		card.getByText( 'No optimized image has originals to put back.' )
	).toBeVisible();
	await expect( card.getByRole( 'button' ) ).toHaveCount( 0 );
} );

test( 'is for people who manage the plugin', async ( { browser } ) => {
	const login = `ootoolseditor${ Date.now() }`; // Multisite allows a-z and 0-9 only.
	const editor = Number(
		wp(
			'user',
			'create',
			login,
			`${ login }@example.com`,
			'--role=editor',
			'--porcelain'
		)
	);
	const context = await browser.newContext( {
		storageState: { cookies: authCookies( editor ), origins: [] },
	} );
	try {
		const page = await context.newPage();
		const response = await page.goto( TOOLS );
		expect( response.status() ).toBe( 403 );
	} finally {
		await context.close();
		wp( 'user', 'delete', String( editor ), '--yes' );
	}
} );
