/**
 * WebP copies: with the setting on, an upload gets a WebP copy beside each
 * file whose copy is smaller; the settings turn them off and delete them.
 */
import { expect, test } from './test.mjs';

import {
	cleanUpAfterAll,
	settingsDuringAll,
	uploadClassic,
} from './media-helpers.mjs';
import { wp, wpJson } from './wp.mjs';

const SETUP = '/wp-admin/options-general.php?page=open-optimizer-setup';

test.describe.configure( { mode: 'serial' } );

cleanUpAfterAll();
settingsDuringAll( {
	automatic: true,
	setup_complete: true,
	formats: { webp: true },
} );

/**
 * Each file of an attachment, with its WebP copy and the last job's outcome
 * for that copy.
 *
 * @param {number} id Attachment ID.
 * @return {Object[]} { key, url, bytes, copy: { bytes }|null, outcome: { status, reason }|null }.
 */
const copiesOf = ( id ) =>
	wpJson( `
		$base  = wp_get_upload_dir()['baseurl'];
		$items = array();
		foreach ( OpenOptimizer\\Queue\\JobRepository::items( OpenOptimizer\\Media\\State::get( ${ id } )['last_job_id'] ) as $item ) {
			$items[ $item['file_key'] ] = $item['result']['copies']['webp'] ?? null;
		}
		$list = array();
		foreach ( OpenOptimizer\\Media\\FileSet::for_attachment( ${ id }, false ) as $key => $f ) {
			$list[] = array(
				'key'     => $key,
				'url'     => $base . '/' . $key,
				'bytes'   => $f['bytes'],
				'copy'    => $f['copies']['webp'] ?? null,
				'onDisk'  => file_exists( $f['path'] . '.webp' ),
				'outcome' => $items[ $key ] ?? null,
			);
		}
		echo wp_json_encode( $list );
	` );

let id;

test( 'an upload gets WebP copies beside its files', async ( {
	page,
	request,
} ) => {
	// The upload page runs the queue.
	id = await uploadClassic( page, 'photo.jpg' );
	await expect
		.poll(
			() =>
				wpJson(
					`echo wp_json_encode( OpenOptimizer\\Log\\Logger::for_attachment( ${ id } )[0] ?? null );`
				)?.outcome,
			{ timeout: 120000 }
		)
		.toBe( 'optimized' );

	const list = copiesOf( id );
	for ( const file of list ) {
		// Every file was asked for a copy: kept, or skipped as not smaller.
		expect( file.outcome?.status, file.key ).toMatch( /^(done|skipped)$/ );
		if ( file.outcome.status === 'skipped' ) {
			expect( file.outcome.reason, file.key ).toBe( 'not-smaller' );
		}
		expect( file.onDisk, file.key ).toBe( file.outcome.status === 'done' );
	}
	const copied = list.filter( ( file ) => file.copy );
	expect( copied.length ).toBeGreaterThan( 0 );
	for ( const file of copied ) {
		const response = await request.get( `${ file.url }.webp` );
		expect( response.status(), file.key ).toBe( 200 );
		expect( response.headers()[ 'content-type' ] ).toBe( 'image/webp' );
		const body = await response.body();
		expect( body.length ).toBe( file.copy.bytes );
		expect( body.length ).toBeLessThan( file.bytes );
	}
} );

test( 'the settings turn copies off and delete them', async ( { page } ) => {
	// Deleting reaches every image on the site: stubbed, as the site's data
	// isn't the test's (PHPUnit covers the deletion itself).
	let deletes = 0;
	await page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes(
				'/open-optimizer/v1/copies'
			),
		( route ) => {
			if ( route.request().method() === 'GET' ) {
				return route.continue();
			}
			deletes++;
			return route.fulfill( {
				json: { deleted: 1, bytes: 0, files: 0, images: 0 },
			} );
		}
	);
	await page.goto( SETUP );
	const card = page
		.locator( '.components-card' )
		.filter( { hasText: 'Modern formats' } );
	const toggle = card.getByRole( 'checkbox', {
		name: 'Also create WebP copies',
	} );
	await expect( toggle ).toBeChecked();
	await expect(
		card.getByRole( 'radio', { name: /^A picture element/ } )
	).toBeChecked();
	const usage = card.getByText( /^WebP copies currently use / );
	await expect( usage ).toBeVisible();

	// Off: no delivery choice, and saved.
	await toggle.uncheck();
	await expect( card.getByRole( 'radio' ) ).toHaveCount( 0 );
	await page.getByRole( 'button', { name: 'Save settings' } ).click();
	await expect(
		page
			.locator( '.notice-success' )
			.filter( { hasText: 'Settings saved.' } )
	).toBeVisible();
	await expect( toggle ).not.toBeChecked();
	expect(
		JSON.parse(
			wp(
				'eval',
				"echo wp_json_encode( get_option( 'open_optimizer_settings' )['formats'] );"
			)
		)
	).toEqual( { webp: false } );

	// Delete, with a way back, and focus kept on the card.
	const ask = card.getByRole( 'button', { name: 'Delete WebP copies…' } );
	await ask.click();
	const keep = card.getByRole( 'button', { name: 'Keep WebP copies' } );
	await expect( keep ).toBeFocused();
	await keep.click();
	await expect( ask ).toBeFocused();
	await ask.click();
	await card
		.getByRole( 'button', { name: 'Delete WebP copies', exact: true } )
		.click();
	await expect( usage ).toBeFocused();
	await expect( usage ).toHaveText( /^WebP copies currently use 0/ );
	await expect( ask ).toHaveCount( 0 );
	expect( deletes ).toBe( 1 );
	// The stub kept the site's copies.
	expect( copiesOf( id ).some( ( file ) => file.onDisk ) ).toBe( true );
} );
