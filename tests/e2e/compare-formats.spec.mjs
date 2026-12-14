/**
 * The compare view's output and quality controls (output formats plan,
 * step 8): with WebP versions on, the preview shows the file or its version at
 * qualities chosen there, says each result once, and the run uses them.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';
import fs from 'node:fs';

import {
	cleanUpAfterAll,
	optimize,
	settingsDuringAll,
	uploadClassic,
} from './media-helpers.mjs';
import { recordSpeech, spoken } from './speech.mjs';
import { wpJson } from './wp.mjs';

test.describe.configure( { mode: 'serial', timeout: 4 * 60 * 1000 } );

cleanUpAfterAll();
settingsDuringAll( {
	automatic: false,
	setup_complete: true,
	formats: { webp: true },
} );

/**
 * Speech after a point, once it has `count` messages.
 *
 * @param {import('@playwright/test').Page} page
 * @param {number}                          from  Messages before.
 * @param {number}                          count Messages expected.
 * @return {Promise<string[]>} The new messages.
 */
async function said( page, from, count ) {
	await expect
		.poll( async () => ( await spoken( page ) ).length - from, {
			timeout: 60000,
		} )
		.toBeGreaterThanOrEqual( count );
	return ( await spoken( page ) ).slice( from );
}

test( 'the preview encodes the file and its WebP version at the qualities chosen', async ( {
	page,
} ) => {
	await recordSpeech( page );
	const id = await uploadClassic( page, 'photo.jpg' );
	await page.goto( '/wp-admin/upload.php?mode=list' );
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	await panel.getByRole( 'button', { name: 'Preview…' } ).click();
	const dialog = page.getByRole( 'dialog', {
		name: 'Compare before and after',
	} );
	await expect( dialog ).toBeVisible( { timeout: 60000 } );
	// The optimized side's label: its name, size, saving and encoding.
	const sizes = dialog.locator( '.open-optimizer-compare__label' ).last();
	const missing = dialog.locator( '.open-optimizer-compare__missing' );
	const outputs = dialog.getByRole( 'group', { name: 'Output' } );
	const jpeg = outputs.getByRole( 'button', { name: 'JPEG' } );
	const webp = outputs.getByRole( 'button', { name: 'WebP version' } );

	// Opens on the file, at the settings' quality.
	await expect( jpeg ).toHaveAttribute( 'aria-pressed', 'true' );
	await expect( sizes ).toHaveText(
		/^Optimized JPEG [\d.]+\s[kM]B, −\d+%, lossy, quality 82$/
	);
	await expect( missing ).toHaveCount( 0 );
	const jpegQuality = dialog.getByRole( 'spinbutton', {
		name: 'JPEG quality',
	} );
	await expect( jpegQuality ).toHaveValue( '82' );
	const axe = await new AxeBuilder( { page } )
		.include( '.open-optimizer-compare' )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	// The version, at its own quality.
	await webp.click();
	await expect( webp ).toHaveAttribute( 'aria-pressed', 'true' );
	await expect( sizes ).toHaveText(
		/^WebP version [\d.]+\s[kM]B, −\d+%, lossy, quality 80$/
	);
	await expect(
		dialog.getByRole( 'region', { name: 'Original and WebP version' } )
	).toBeVisible();
	const webpQuality = dialog.getByRole( 'spinbutton', {
		name: 'WebP version quality',
	} );
	await expect( webpQuality ).toHaveValue( '80' );

	// A new quality is encoded and said once, when it settles. A version that
	// isn't smaller than the file leaves the original alone in the view.
	let before = ( await spoken( page ) ).length;
	await webpQuality.fill( '100' );
	expect( await said( page, before, 1 ) ).toEqual( [
		'WebP version, lossy, quality 100: not smaller than the file.',
	] );
	await expect( missing ).toHaveText(
		'No WebP version: not smaller than the file.'
	);
	await expect(
		dialog.getByRole( 'region', { name: 'Original' } )
	).toBeVisible();

	before = ( await spoken( page ) ).length;
	await webpQuality.fill( '50' );
	expect( await said( page, before, 1 ) ).toEqual( [
		expect.stringMatching(
			/^WebP version, lossy, quality 50: [\d.]+ [kM]B \(−\d+%\)\.$/
		),
	] );

	// The file, at another quality.
	await jpeg.click();
	before = ( await spoken( page ) ).length;
	await jpegQuality.fill( '75' );
	expect( await said( page, before, 1 ) ).toEqual( [
		expect.stringMatching(
			/^JPEG, lossy, quality 75: [\d.]+ [kM]B \(−\d+%\)\.$/
		),
	] );
	await expect( sizes ).toHaveText(
		/^Optimized JPEG [\d.]+\s[kM]B, −\d+%, lossy, quality 75$/
	);

	// Every result so far can be shown again without encoding.
	const results = dialog.getByRole( 'combobox', { name: 'Results so far' } );
	await expect( results.locator( 'option' ) ).toHaveCount( 4 );
	before = ( await spoken( page ) ).length;
	await results.selectOption( { index: 0 } );
	expect( await said( page, before, 1 ) ).toEqual( [
		expect.stringMatching( /^JPEG, lossy, quality 82: / ),
	] );
	await expect( jpegQuality ).toHaveValue( '82' );
	await results.selectOption( { index: 3 } );
	await expect( jpegQuality ).toHaveValue( '75' );
	await expect( sizes ).toHaveText( /quality 75$/ );

	// The run uses the qualities chosen, for every file; the settings stay.
	await dialog.getByRole( 'button', { name: 'Optimize this image' } ).click();
	await expect( dialog ).toHaveCount( 0 );
	await expect(
		panel.locator( '.open-optimizer-panel__summary' )
	).toContainText( 'Optimized:', { timeout: 180000 } );
	await expect
		.poll(
			() =>
				wpJson(
					`echo wp_json_encode( OpenOptimizer\\Queue\\JobRepository::active_job_for( ${ id } ) );`
				),
			{ timeout: 180000 }
		)
		.toBeNull();
	const state = wpJson(
		`echo wp_json_encode( OpenOptimizer\\Media\\State::get( ${ id } ) );`
	);
	const qualities = Object.values( state.files ).map(
		( file ) => file.encoding?.quality
	);
	expect( qualities.length ).toBeGreaterThan( 0 );
	expect( new Set( qualities ) ).toEqual( new Set( [ 75 ] ) );
	const versions = Object.values( state.versions ).map(
		( version ) => version.webp.quality
	);
	expect( versions.length ).toBeGreaterThan( 0 );
	expect( new Set( versions ) ).toEqual( new Set( [ 50 ] ) );
	expect(
		wpJson(
			"echo wp_json_encode( OpenOptimizer\\Settings\\Settings::get()['quality'] );"
		)
	).toMatchObject( { jpeg: 82, webp: 80 } );
} );

test( 'a quality update that fails leaves the preview for Continue or Cancel', async ( {
	page,
} ) => {
	await recordSpeech( page );
	const id = await uploadClassic( page, 'photo.jpg' );
	await page.goto( '/wp-admin/upload.php?mode=list' );
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	await panel.getByRole( 'button', { name: 'Preview…' } ).click();
	const dialog = page.getByRole( 'dialog', {
		name: 'Compare before and after',
	} );
	await expect( dialog ).toBeVisible( { timeout: 60000 } );

	// Taken over meanwhile: the job is no longer held.
	const message =
		'This job has changed meanwhile. Reload to see its current state.';
	// Decoded: with plain permalinks the route is in ?rest_route=, encoded.
	const quality = ( url ) =>
		/\/jobs\/\d+\/quality/.test( decodeURIComponent( url.toString() ) );
	await page.route( quality, ( route ) =>
		route.fulfill( {
			status: 409,
			contentType: 'application/json',
			body: JSON.stringify( {
				code: 'open_optimizer_job_state',
				message,
				data: { status: 409 },
			} ),
		} )
	);
	const before = ( await spoken( page ) ).length;
	await dialog.getByRole( 'button', { name: 'Optimize this image' } ).click();
	await expect( dialog ).toHaveCount( 0 );
	await expect(
		panel.locator(
			'.components-notice.is-error .components-notice__content'
		)
	).toHaveText( message );
	expect( await said( page, before, 1 ) ).toEqual( [ message ] );
	await page.unroute( quality );

	// Nothing was posted; the preview is no longer open in this page.
	await expect(
		panel.getByRole( 'button', { name: 'Cancel optimization' } )
	).toBeEnabled();
	const job = wpJson(
		`echo wp_json_encode( OpenOptimizer\\Queue\\JobRepository::active_job_for( ${ id } ) );`
	);
	expect( job.status ).toBe( 'held' );

	// Once the preview's lease lapses, the run can be continued, at the
	// settings' qualities.
	wpJson(
		`foreach ( OpenOptimizer\\Queue\\JobRepository::items( ${ job.id } ) as $item ) { OpenOptimizer\\Queue\\JobRepository::update_item( $item['id'], array( 'lease_expires' => OpenOptimizer\\Queue\\JobRepository::now( -1 ) ) ); } echo 'null';`
	);
	await page.reload();
	await panel.getByRole( 'button', { name: 'Continue optimizing' } ).click();
	await expect(
		panel.locator( '.open-optimizer-panel__summary' )
	).toContainText( 'Optimized:', { timeout: 180000 } );
	const state = wpJson(
		`echo wp_json_encode( OpenOptimizer\\Media\\State::get( ${ id } ) );`
	);
	expect(
		new Set(
			Object.values( state.files ).map(
				( file ) => file.encoding?.quality
			)
		)
	).toEqual( new Set( [ 82 ] ) );
} );

test( 'comparing an optimized image starts on its file and WebP version on disk', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	await page.goto( '/wp-admin/upload.php?mode=list' );
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	await optimize( panel );
	const version = `${ wpJson( `echo wp_json_encode( get_attached_file( ${ id } ) );` ) }.webp`;
	await panel
		.getByRole( 'button', { name: 'Compare with original…' } )
		.click();
	const dialog = page.getByRole( 'dialog', {
		name: 'Compare before and after',
	} );
	const label = dialog.locator( '.open-optimizer-compare__label' ).last();
	const missing = dialog.locator( '.open-optimizer-compare__missing' );
	const outputs = dialog.getByRole( 'group', { name: 'Output' } );
	const jpeg = outputs.getByRole( 'button', { name: 'JPEG' } );
	const webp = outputs.getByRole( 'button', { name: 'WebP version' } );
	const results = dialog.getByRole( 'combobox', { name: 'Results so far' } );

	// Both outputs on disk from the start, nothing encoded: the choice is
	// there before any quality changes, so nothing moves when one does.
	await expect( jpeg ).toHaveAttribute( 'aria-pressed', 'true' );
	await expect( label ).toHaveText( /^Optimized JPEG .+, quality 82$/ );
	await webp.click();
	await expect( label ).toHaveText( /^WebP version .+, quality 80$/ );
	await expect( missing ).toHaveCount( 0 );
	await expect( results ).toHaveCount( 0 );
	await expect(
		dialog.getByRole( 'spinbutton', { name: 'WebP version quality' } )
	).toHaveValue( '80' );
	// The WebP version shown is the one on disk.
	const shown = await dialog
		.getByRole( 'img', { name: 'WebP version' } )
		.evaluate( async ( img ) =>
			Array.from(
				new Uint8Array( await ( await fetch( img.src ) ).arrayBuffer() )
			)
		);
	expect( Buffer.from( shown ).equals( fs.readFileSync( version ) ) ).toBe(
		true
	);

	// A new encode keeps the output chosen; the results on disk and new
	// each show their own WebP version.
	await dialog
		.getByRole( 'spinbutton', { name: 'WebP version quality' } )
		.fill( '60' );
	await expect( label ).toHaveText( /^WebP version .+, quality 60$/, {
		timeout: 60000,
	} );
	await results.selectOption( { index: 0 } );
	await expect( label ).toHaveText( /^WebP version .+, quality 80$/ );
	await expect( webp ).toHaveAttribute( 'aria-pressed', 'true' );
	await results.selectOption( { index: 1 } );
	await expect( label ).toHaveText( /^WebP version .+, quality 60$/ );
	await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( dialog ).toHaveCount( 0 );

	// A version whose record doesn't say how it was encoded isn't called
	// lossless, or not encoded.
	wpJson(
		`$state = OpenOptimizer\\Media\\State::get( ${ id } );
		$count = 0;
		foreach ( $state['versions'] as $key => $versions ) {
			unset( $versions['webp']['lossy'], $versions['webp']['quality'] );
			OpenOptimizer\\Media\\State::record_version( ${ id }, $key, 'webp', $versions['webp'] );
			++$count;
		}
		echo wp_json_encode( $count );`
	);
	await page.reload();
	await panel
		.getByRole( 'button', { name: 'Compare with original…' } )
		.click();
	await webp.click();
	await expect( label ).toHaveText( /^WebP version .+%$/ );
	await expect(
		dialog.getByText( 'no quality to choose', { exact: false } )
	).toHaveCount( 0 );
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toHaveCount( 0 );
} );
