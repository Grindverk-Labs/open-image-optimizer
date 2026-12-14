/**
 * Single-item optimization end to end, through both WordPress upload
 * pipelines (classic uploader over http, block editor client-side
 * processing over https): optimize, verify on disk, restore, purge.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';
import fs from 'node:fs';
import path from 'node:path';

import {
	attachmentUrl,
	cleanUpAfterAll,
	settingsDuringAll,
	expectOptimized,
	files,
	optimize,
	uploadBlockEditor,
	uploadClassic,
} from './media-helpers.mjs';
import { WP_PATH, wpJson } from './wp.mjs';

const EXPOSED_PLUGIN = path.join(
	WP_PATH,
	'wp-content/mu-plugins/open-optimizer-test-exposed.php'
);

test.describe.configure( { mode: 'serial', timeout: 4 * 60 * 1000 } );

cleanUpAfterAll( () => fs.rmSync( EXPOSED_PLUGIN, { force: true } ) );
// These tests optimize by hand; automatic uploads are covered in queue.spec.
settingsDuringAll( { automatic: false } );

test( 'classic upload: optimize from the list view, restore, purge', async ( {
	page,
	request,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	const url = attachmentUrl( id );
	const before = files( id );
	expect( before.length ).toBeGreaterThan( 2 );

	await page.goto( '/wp-admin/upload.php?mode=list' );
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	await expect( panel ).toContainText( 'Not optimized.' );
	await expect( panel.getByText( 'Use lossy PNG compression' ) ).toHaveCount(
		0
	);

	await optimize( panel );
	await expect( panel ).toContainText(
		'purge it to serve the smaller files'
	);

	const after = files( id );
	await expectOptimized( request, before, after );
	expect( attachmentUrl( id ) ).toBe( url );

	const axe = await new AxeBuilder( { page } )
		.include( `#post-${ id } .open-optimizer-panel` )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	// The cache notice shows once on the next admin page.
	await page.goto( '/wp-admin/index.php' );
	await expect( page.locator( '.open-optimizer-cache-notice' ) ).toHaveCount(
		1
	);
	await page.goto( '/wp-admin/index.php' );
	await expect( page.locator( '.open-optimizer-cache-notice' ) ).toHaveCount(
		0
	);

	// Restore puts back byte-identical originals and keeps them.
	await page.goto( '/wp-admin/upload.php?mode=list' );
	await panel
		.getByRole( 'button', { name: 'Restore original images' } )
		.click();
	await expect( panel ).toContainText( 'Not optimized.' );
	const restored = files( id );
	expect( restored.map( ( f ) => f.sha1 ) ).toEqual(
		before.map( ( f ) => f.sha1 )
	);
	expect( restored.some( ( f ) => f.original ) ).toBe( true );

	// Optimize again (from the originals), then purge: optimized files stay.
	await optimize( panel );
	const optimizedAgain = files( id );
	expect( optimizedAgain[ 0 ].sha1 ).toBe( after[ 0 ].sha1 );
	await panel.getByRole( 'button', { name: 'Delete originals…' } ).click();
	await panel
		.getByRole( 'button', { name: 'Delete originals', exact: true } )
		.click();
	await expect(
		panel.getByRole( 'button', { name: 'Restore original images' } )
	).toHaveCount( 0 );
	const purged = files( id );
	expect( purged.map( ( f ) => f.sha1 ) ).toEqual(
		optimizedAgain.map( ( f ) => f.sha1 )
	);
	expect( purged.every( ( f ) => ! f.original ) ).toBe( true );
} );

test( 'an image edited after optimizing: Restore puts back the files from before the edit', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	const before = files( id );
	await page.goto( '/wp-admin/upload.php?mode=list' );
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	await optimize( panel );

	// Rotated in WordPress's image editor: new files, and the optimized ones
	// kept for its own "Restore original image".
	const edited = wpJson( `
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';
		$_REQUEST = array( 'history' => '[{"r":90}]', 'target' => 'all', 'do' => 'save' );
		$saved = wp_save_image( ${ id } );
		echo wp_json_encode( array( 'error' => $saved->error ?? null, 'file' => get_attached_file( ${ id } ) ) );` );
	expect( edited.error ).toBeNull();
	const editedSha1 = wpJson(
		`echo wp_json_encode( sha1_file( '${ edited.file }' ) );`
	);

	await page.reload();
	const summary = panel.locator( '.open-optimizer-panel__summary' );
	await expect( summary ).toHaveText(
		'Not optimized since it was edited. Restoring puts back the files from before the edit; the edited image stays.'
	);
	await panel
		.getByRole( 'button', { name: 'Restore original images' } )
		.click();
	await expect( summary ).toHaveText( 'Not optimized.' );
	await expect(
		panel.getByRole( 'button', { name: 'Restore original images' } )
	).toHaveCount( 0 );

	const sums = wpJson( `
		echo wp_json_encode( array_map(
			fn( $key ) => sha1_file( OpenOptimizer\\Media\\FileSet::path_for( $key ) ),
			json_decode( '${ JSON.stringify( before.map( ( f ) => f.key ) ) }', true )
		) );` );
	expect( sums ).toEqual( before.map( ( f ) => f.sha1 ) );
	expect(
		wpJson( `echo wp_json_encode( sha1_file( '${ edited.file }' ) );` ),
		'The edited image stays.'
	).toBe( editedSha1 );
} );

test( 'a job carries on after the page is left', async ( { page } ) => {
	const id = await uploadClassic( page, 'photo.webp' );
	await page.goto( '/wp-admin/upload.php?mode=list' );
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	await panel.getByRole( 'button', { name: /^Optimize/ } ).click();
	await expect(
		panel.locator( '.open-optimizer-panel__progress' )
	).toContainText( 'Optimizing' );
	// No "leave page?" prompt: the queue resumes on the next page.
	await page.reload();
	await expect(
		panel.locator( '.open-optimizer-panel__summary' )
	).toContainText( 'Optimized:', { timeout: 180000 } );
	await expect( panel.getByRole( 'button', { name: 'Resume' } ) ).toHaveCount(
		0
	);
	// The whole job, not only its first file: in WebKit the rest would still
	// be queued, ahead of the next test's job.
	await expect(
		panel.getByRole( 'button', { name: 'Restore original images' } )
	).toBeEnabled( { timeout: 180000 } );
} );

test( 'the panel shows each size while the image is optimized', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	// Hold the optimized files, so the sizes being worked on can be seen,
	// and let them through one at a time or all at once.
	const held = [];
	let holding = true;
	const releaseOne = () => held.shift()?.();
	const releaseAll = () => {
		holding = false;
		held.splice( 0 ).forEach( ( resolve ) => resolve() );
	};
	const results = ( url ) =>
		/items\/\d+\/result/.test( decodeURIComponent( url.href ) );
	await page.route( results, async ( route ) => {
		if ( holding ) {
			await new Promise( ( resolve ) => held.push( resolve ) );
		}
		await route.continue();
	} );
	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	const panel = page.locator( '#open-optimizer .open-optimizer-panel' );
	await panel.getByRole( 'button', { name: /^Optimize/ } ).click();

	// Shown, not a live region: the panel announces the start and the end.
	const progress = panel.locator( '.open-optimizer-panel__progress' );
	await expect( progress ).toContainText( 'Optimizing this image…' );
	await expect( progress ).toContainText( /0 of \d+ sizes done/ );
	const live = '@aria-live or @role="status" or @role="alert" or @role="log"';
	await expect(
		progress.locator(
			`xpath=ancestor-or-self::*[${ live }] | descendant::*[${ live }]`
		)
	).toHaveCount( 0 );
	await expect(
		panel.getByRole( 'progressbar', { name: 'Sizes optimized' } )
	).toBeVisible();
	// The list opens by itself; a size being encoded has a spinner. The
	// runner claims once its workers have started (slower in Firefox and
	// WebKit).
	const list = panel.locator( '.open-optimizer-panel__files' );
	await expect( list ).toHaveAttribute( 'open', '' );
	await expect( list ).toContainText( 'optimizing…', { timeout: 30000 } );
	await expect(
		list.locator( 'li .components-spinner' ).first()
	).toBeVisible();
	const axe = await new AxeBuilder( { page } )
		.include( '#open-optimizer .open-optimizer-panel' )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	// The user can close it, and a refresh while the job runs leaves it so.
	// The toggle is a full-width row with a pointer.
	const toggle = list.getByText( 'Sizes', { exact: true } );
	const box = await toggle.boundingBox();
	const listBox = await list.boundingBox();
	expect( box.width ).toBeGreaterThan( listBox.width - 2 );
	expect( box.height ).toBeGreaterThanOrEqual( 32 );
	await expect( toggle ).toHaveCSS( 'cursor', 'pointer' );
	await toggle.click();
	await expect( list ).not.toHaveAttribute( 'open' );
	// One size at a time until the panel counts one: a size can be sent
	// again (the image was busy, or it is encoded a second time).
	await expect( async () => {
		releaseOne();
		await expect( progress ).toContainText( /[1-9]\d* of \d+ sizes done/, {
			timeout: 10000,
		} );
	} ).toPass( { timeout: 90000 } );
	await expect( list ).not.toHaveAttribute( 'open' );
	// Released, not unrouted: unrouting would drop the held requests.
	releaseAll();
	await expect(
		panel.getByRole( 'button', { name: 'Restore original images' } )
	).toBeEnabled( { timeout: 180000 } );
	await expect( list ).not.toHaveAttribute( 'open' );
	await toggle.click();
	await expect( list ).toHaveAttribute( 'open', '' );
	await expect( list ).toContainText( '→' );
	await expect( list ).not.toContainText( /waiting|optimizing…/ );
	await expect( progress ).toHaveCount( 0 );
	// Empty, and so hidden from the accessibility tree.
	await expect( panel.locator( '.open-optimizer-panel__wait' ) ).toBeEmpty();

	// The keyboard toggles it as any details, with an outline on focus
	// (reached with Tab: a click before leaves no outline in Firefox).
	await toggle.focus();
	await page.keyboard.press( 'Shift+Tab' );
	await page.keyboard.press( 'Tab' );
	await expect( toggle ).toBeFocused();
	await page.keyboard.press( 'Enter' );
	await expect( list ).not.toHaveAttribute( 'open' );
	await page.keyboard.press( 'Space' );
	await expect( list ).toHaveAttribute( 'open', '' );
	await expect( toggle ).toHaveCSS( 'outline-style', 'solid' );
} );

test( 'a file deleted mid-job fails alone and the job finishes', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	await page.goto( '/wp-admin/upload.php?mode=list' );
	// Queue a job without waking the runner, then remove one of its files.
	await page.evaluate(
		( attachment ) =>
			window.wp.apiFetch( {
				path: `/open-optimizer/v1/media/${ attachment }/jobs`,
				method: 'POST',
			} ),
		id
	);
	const gone = files( id )[ 1 ];
	fs.rmSync( path.join( WP_PATH, 'wp-content/uploads', gone.key ) );

	await page.reload();
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	await page.evaluate( () => window.openOptimizerRunner.wake() );
	await expect(
		panel.locator( '.open-optimizer-panel__summary' )
	).toContainText( 'Optimized:', { timeout: 180000 } );
	await panel.locator( 'summary' ).click();
	await expect( panel ).toContainText( 'Not replaced: file is missing' );
	// Shown once the job has finished; the first optimized file shows the
	// summary while the rest are still encoding (seconds each in WebKit).
	await expect(
		panel.getByRole( 'button', { name: 'Restore original images' } )
	).toBeEnabled( { timeout: 180000 } );

	const log = wpJson(
		`echo wp_json_encode( OpenOptimizer\\Log\\Logger::for_attachment( ${ id } )[0] );`
	);
	expect( log.outcome ).toBe( 'optimized' );
	expect( log.reason ).toBe( 'partial' );
} );

test.describe( 'a file over a limit', () => {
	// The 1600 x 900 photo is 1.4 megapixels; its smaller sizes are under 1.
	settingsDuringAll( {
		limits: { max_bytes: 25 * 1024 * 1024, max_megapixels: 1 },
	} );

	test( 'the panel and the log name the limit', async ( { page } ) => {
		const id = await uploadClassic( page, 'photo.jpg' );
		await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
		const panel = page.locator( '#open-optimizer .open-optimizer-panel' );
		const list = panel.locator( '.open-optimizer-panel__files' );
		await list.getByText( 'Sizes', { exact: true } ).click();
		await expect(
			list.locator( 'li' ).filter( { hasText: /^full:/ } )
		).toHaveText( 'full: image is over the 1-megapixel limit' );

		// The log names them with the same words.
		await page.goto( '/wp-admin/upload.php?page=open-optimizer-logs' );
		expect(
			await page.evaluate( () => window.openOptimizerLogs.limits )
		).toEqual( { maxBytes: 25 * 1024 * 1024, maxMegapixels: 1 } );
	} );
} );

test( 'unsupported files get no controls', async ( { page } ) => {
	const id = await uploadClassic( page, 'gen/not-supported.gif' );
	await page.goto( '/wp-admin/upload.php?mode=list' );
	await expect( page.locator( `#post-${ id }` ) ).toHaveCount( 1 );
	await expect(
		page.locator( `#post-${ id } .open-optimizer-panel` )
	).toHaveCount( 0 );
} );

test.describe( 'block editor pipeline (https)', () => {
	// The compatibility sites (bin/compat) are served over http only.
	test.skip( !! process.env.OO_COMPAT_SITE, 'Needs the https dev site.' );
	test.use( { baseURL: 'https://oio.local', ignoreHTTPSErrors: true } );

	test( 'optimize a PNG from the Attachment details modal', async ( {
		page,
		request,
	} ) => {
		const id = await uploadBlockEditor( page, 'photo.png', 'image/png' );
		const before = files( id );

		await page.goto( '/wp-admin/upload.php?mode=grid' );
		await page.locator( `.attachment[data-id="${ id }"]` ).click();
		await expect( page.locator( '.media-modal' ) ).toBeVisible();
		const panel = page.locator( '.media-modal .open-optimizer-panel' );
		await expect( panel ).toContainText( 'Not optimized.', {
			timeout: 30000,
		} );
		// Ticking the checkbox must not make the modal re-render the panel.
		const lossy = panel.getByLabel( 'Use lossy PNG compression' );
		await lossy.check();
		await expect( lossy ).toBeChecked();

		await optimize( panel );
		await expectOptimized( request, before, files( id ) );
		const log = wpJson(
			`echo wp_json_encode( OpenOptimizer\\Log\\Logger::for_attachment( ${ id } )[0] );`
		);
		expect( log.outcome ).toBe( 'optimized' );
		expect( log.settings.pngLossy ).toBe( true );

		// The record says how the PNG was encoded, the panel shows it, and
		// the checkbox starts as it was optimized. Compare shows the files on
		// disk while the choice matches them; otherwise Preview makes a new
		// file.
		const records = wpJson(
			`echo wp_json_encode( array_values( OpenOptimizer\\Media\\State::get( ${ id } )['files'] ) );`
		);
		expect( records.length ).toBeGreaterThan( 0 );
		for ( const record of records ) {
			expect( record.encoding ).toEqual( {
				mime: 'image/png',
				lossy: true,
				quality: 80,
			} );
		}
		await page.goto( '/wp-admin/upload.php?mode=grid' );
		await page.locator( `.attachment[data-id="${ id }"]` ).click();
		await expect( panel ).toContainText( 'Lossy PNG compression.' );
		await expect( lossy ).toBeChecked();
		await panel.getByText( 'Sizes', { exact: true } ).click();
		await expect( panel ).toContainText( 'lossy, quality 80' );
		const compare = panel.getByRole( 'button', {
			name: 'Compare with original…',
		} );
		await compare.click();
		const dialog = page.getByRole( 'dialog', {
			name: 'Compare before and after',
		} );
		await expect(
			dialog.locator( '.open-optimizer-compare__label' ).last()
		).toHaveText( /^Optimized PNG .+, lossy, quality 80$/ );
		await page.keyboard.press( 'Escape' );
		await expect( dialog ).toHaveCount( 0 );
		await lossy.uncheck();
		await expect(
			panel.getByRole( 'button', { name: 'Preview…' } )
		).toBeVisible();
		await lossy.check();
		await expect( compare ).toBeVisible();

		const axe = await new AxeBuilder( { page } )
			.include( '.media-modal .open-optimizer-panel' )
			.analyze();
		expect( axe.violations ).toEqual( [] );

		await panel
			.getByRole( 'button', { name: 'Restore original images' } )
			.click();
		await expect( panel ).toContainText( 'Not optimized.' );
		expect( files( id ).map( ( f ) => f.sha1 ) ).toEqual(
			before.map( ( f ) => f.sha1 )
		);
	} );

	test( 'optimize a JPEG from the edit screen meta box', async ( {
		page,
		request,
	} ) => {
		const id = await uploadBlockEditor( page, 'photo.jpg', 'image/jpeg' );
		const before = files( id );

		await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
		const panel = page.locator( '#open-optimizer .open-optimizer-panel' );
		await expect( page.locator( '.open-optimizer-panel' ) ).toHaveCount(
			1
		);
		await optimize( panel );
		await expectOptimized( request, before, files( id ) );
	} );
} );

test( 'setup screen warns when originals are downloadable', async ( {
	page,
} ) => {
	const screen = page.locator( '#open-optimizer-setup' );
	await page.goto(
		'/wp-admin/options-general.php?page=open-optimizer-setup'
	);
	// The plugin's own folder, and moving it is optional.
	await expect(
		screen.getByText(
			/^The plugin made this folder for them in the uploads folder, with a random name: wp-content\/uploads\/(sites\/\d+\/)?open-optimizer-originals-\w+\./
		)
	).toBeVisible();
	// Setting the constant alone leaves the originals behind.
	await expect(
		screen.getByText(
			/^Optional: To keep originals outside the web root, move everything in wp-content\/uploads\/(sites\/\d+\/)?open-optimizer-originals-\w+ to a folder/
		)
	).toBeVisible();
	await expect(
		screen.getByText( /Originals can be downloaded/ )
	).toHaveCount( 0 );

	// An originals directory the nginx rule doesn't cover.
	fs.writeFileSync(
		EXPOSED_PLUGIN,
		`<?php add_filter( 'open_optimizer_originals_dir', fn() => wp_get_upload_dir()['basedir'] . '/oo-e2e-exposed' );`
	);
	try {
		await page.reload();
		await expect(
			screen.getByText( /Originals can be downloaded/ )
		).toBeVisible();
		await expect( screen.locator( 'pre code' ) ).toContainText(
			'location ^~ /wp-content/uploads/oo-e2e-exposed/ {'
		);
		await expect(
			screen.getByText(
				/^They are kept in the folder set by the open_optimizer_originals_dir filter\.$/
			)
		).toBeVisible();
		// Not optional any more.
		await expect(
			screen.getByText( /^To keep originals outside the web root/ )
		).toBeVisible();

		await page.goto( '/wp-admin/site-health.php' );
		await expect(
			page.getByText(
				"The image optimizer's originals can be downloaded from the web"
			)
		).toBeVisible( { timeout: 60000 } );
	} finally {
		fs.rmSync( EXPOSED_PLUGIN, { force: true } );
		fs.rmSync( path.join( WP_PATH, 'wp-content/uploads/oo-e2e-exposed' ), {
			recursive: true,
			force: true,
		} );
	}
} );
