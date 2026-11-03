/**
 * Single-item optimization end to end, through both WordPress upload
 * pipelines (classic uploader over http, block editor client-side
 * processing over https): optimize, verify on disk, restore, purge.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

import { WP_PATH, wp, wpJson } from './wp.mjs';

const FIXTURES = path.resolve( import.meta.dirname, '../fixtures' );
const HOOK_LOG = path.join(
	WP_PATH,
	'wp-content/open-optimizer-hook-log.jsonl'
);
const EXPOSED_PLUGIN = path.join(
	WP_PATH,
	'wp-content/mu-plugins/open-optimizer-test-exposed.php'
);

test.describe.configure( { mode: 'serial', timeout: 4 * 60 * 1000 } );

const maxId = () =>
	Number(
		wp(
			'eval',
			'global $wpdb; echo (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );'
		)
	);

/**
 * Every file of an attachment as stored on disk, plus its backup URL.
 *
 * @param {number} id Attachment ID.
 * @return {Object[]} { key, sha1, bytes, width, height, url, backupUrl }.
 */
const files = ( id ) =>
	wpJson( `
		$base = wp_get_upload_dir();
		$dir  = wp_basename( OpenOptimizer\\Backup\\BackupStore::dir() );
		echo wp_json_encode( array_map(
			fn( $f ) => array(
				'key'       => $f['key'],
				'sha1'      => sha1_file( $f['path'] ),
				'bytes'     => filesize( $f['path'] ),
				'width'     => $f['width'],
				'height'    => $f['height'],
				'url'       => $base['baseurl'] . '/' . $f['key'],
				'backup'    => (bool) $f['backup'],
				'backupUrl' => $base['baseurl'] . '/' . $dir . '/' . $f['key'],
			),
			array_values( OpenOptimizer\\Media\\FileSet::for_attachment( ${ id } ) )
		) );
	` );

const attachmentUrl = ( id ) =>
	wp( 'eval', `echo wp_get_attachment_url( ${ id } );` );

/**
 * Uploads a fixture with the classic uploader (Media › Add New).
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          name Fixture file name.
 * @return {Promise<number>} Attachment ID.
 */
async function uploadClassic( page, name ) {
	const since = maxId();
	await page.goto( '/wp-admin/media-new.php' );
	await page
		.locator( '#plupload-upload-ui input[type=file]' )
		.setInputFiles( path.join( FIXTURES, name ) );
	await expect(
		page.locator( '#media-items .media-item:has(.edit-attachment)' )
	).toHaveCount( 1, { timeout: 60000 } );
	const id = maxId();
	expect( id ).toBeGreaterThan( since );
	return id;
}

/**
 * Uploads a fixture through the block editor. Over https, WordPress 7.1
 * makes the sub-sizes in the browser and finalizes afterwards.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          name Fixture file name.
 * @param {string}                          type MIME type.
 * @return {Promise<number>} Attachment ID.
 */
async function uploadBlockEditor( page, name, type ) {
	fs.rmSync( HOOK_LOG, { force: true } );
	await page.goto( '/wp-admin/post-new.php' );
	await page.waitForFunction(
		() =>
			window.wp?.data?.select( 'core/block-editor' )?.getSettings()
				?.mediaUpload
	);
	expect(
		await page.evaluate( () => window.__clientSideMediaProcessing === true )
	).toBe( true );
	const id = await page.evaluate(
		( { fileName, mime, base64 } ) =>
			new Promise( ( resolve, reject ) => {
				const bytes = Uint8Array.from( atob( base64 ), ( c ) =>
					c.charCodeAt( 0 )
				);
				window.wp.data
					.select( 'core/block-editor' )
					.getSettings()
					.mediaUpload( {
						filesList: [
							new File( [ bytes ], fileName, { type: mime } ),
						],
						onFileChange: ( [ media ] ) =>
							media?.id && resolve( media.id ),
						onError: reject,
					} );
			} ),
		{
			fileName: name,
			mime: type,
			base64: fs
				.readFileSync( path.join( FIXTURES, name ) )
				.toString( 'base64' ),
		}
	);
	// Wait for /finalize (wp_generate_attachment_metadata, context "update").
	await expect
		.poll(
			() =>
				fs.existsSync( HOOK_LOG ) &&
				fs
					.readFileSync( HOOK_LOG, 'utf8' )
					.trim()
					.split( '\n' )
					.filter( Boolean )
					.map( JSON.parse )
					.some(
						( h ) =>
							h.hook === 'wp_generate_attachment_metadata' &&
							h.id === id &&
							h.context === 'update'
					),
			{ timeout: 120000 }
		)
		.toBe( true );
	return id;
}

/**
 * Optimizes from a panel and waits for the result.
 *
 * @param {import('@playwright/test').Locator} panel
 */
async function optimize( panel ) {
	await panel.getByRole( 'button', { name: /^Optimize/ } ).click();
	await expect( panel.getByRole( 'status' ) ).toContainText( 'Optimizing' );
	await expect(
		panel.locator( '.open-optimizer-panel__summary' )
	).toContainText( 'Optimized:', { timeout: 180000 } );
}

/**
 * Checks files after optimization: same keys, URLs and dimensions, the
 * main file smaller, nothing larger, backups present and not downloadable.
 *
 * @param {import('@playwright/test').APIRequestContext} request
 * @param {Object[]}                                     before
 * @param {Object[]}                                     after
 */
async function expectOptimized( request, before, after ) {
	expect( after.map( ( f ) => f.key ) ).toEqual(
		before.map( ( f ) => f.key )
	);
	expect( after.map( ( f ) => f.url ) ).toEqual(
		before.map( ( f ) => f.url )
	);
	after.forEach( ( f, n ) => {
		expect( [ f.width, f.height ], f.key ).toEqual( [
			before[ n ].width,
			before[ n ].height,
		] );
		expect( f.bytes, f.key ).toBeLessThanOrEqual( before[ n ].bytes );
	} );
	expect( after[ 0 ].bytes ).toBeLessThan( before[ 0 ].bytes );

	const replaced = after.filter( ( f, n ) => f.sha1 !== before[ n ].sha1 );
	expect( replaced.length ).toBeGreaterThan( 0 );
	for ( const f of replaced ) {
		expect( f.backup, f.key ).toBe( true );
		const response = await request.get( f.backupUrl );
		expect( response.status(), f.backupUrl ).toBe( 403 );
	}
}

let firstId;
test.beforeAll( () => {
	firstId = maxId();
} );
test.afterAll( () => {
	const ids = wpJson(
		`echo wp_json_encode( array_map( 'intval', get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) ) );`
	).filter( ( id ) => id > firstId );
	if ( ids.length ) {
		wp( 'post', 'delete', ...ids.map( String ), '--force' );
	}
	wp(
		'eval',
		`foreach ( get_posts( array( 'post_status' => 'auto-draft', 'post_type' => 'post', 'numberposts' => -1, 'fields' => 'ids' ) ) as $p ) { wp_delete_post( $p, true ); }`
	);
	fs.rmSync( EXPOSED_PLUGIN, { force: true } );
} );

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

	// Restore gives byte-identical originals and keeps the backups.
	await page.goto( '/wp-admin/upload.php?mode=list' );
	await panel.getByRole( 'button', { name: 'Restore original' } ).click();
	await expect( panel ).toContainText( 'Not optimized.' );
	const restored = files( id );
	expect( restored.map( ( f ) => f.sha1 ) ).toEqual(
		before.map( ( f ) => f.sha1 )
	);
	expect( restored.some( ( f ) => f.backup ) ).toBe( true );

	// Optimize again (from the backups), then purge: optimized files stay.
	await optimize( panel );
	const optimizedAgain = files( id );
	expect( optimizedAgain[ 0 ].sha1 ).toBe( after[ 0 ].sha1 );
	await panel.getByRole( 'button', { name: 'Delete backups…' } ).click();
	await panel
		.getByRole( 'button', { name: 'Delete backups', exact: true } )
		.click();
	await expect(
		panel.getByRole( 'button', { name: 'Restore original' } )
	).toHaveCount( 0 );
	const purged = files( id );
	expect( purged.map( ( f ) => f.sha1 ) ).toEqual(
		optimizedAgain.map( ( f ) => f.sha1 )
	);
	expect( purged.every( ( f ) => ! f.backup ) ).toBe( true );
} );

test( 'an interrupted job can be resumed', async ( { page } ) => {
	const id = await uploadClassic( page, 'photo.webp' );
	// Start a job without running it, as if the tab was closed.
	await page.goto( '/wp-admin/upload.php?mode=list' );
	await page.evaluate(
		( attachment ) =>
			window.wp.apiFetch( {
				path: `/open-optimizer/v1/media/${ attachment }/jobs`,
				method: 'POST',
			} ),
		id
	);
	await page.reload();
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	await expect( panel ).toContainText( 'Optimization was interrupted' );
	await panel.getByRole( 'button', { name: 'Resume' } ).click();
	await expect(
		panel.locator( '.open-optimizer-panel__summary' )
	).toContainText( 'Optimized:', { timeout: 180000 } );
	await expect( panel.getByRole( 'button', { name: 'Resume' } ) ).toHaveCount(
		0
	);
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

		const axe = await new AxeBuilder( { page } )
			.include( '.media-modal .open-optimizer-panel' )
			.analyze();
		expect( axe.violations ).toEqual( [] );

		await panel.getByRole( 'button', { name: 'Restore original' } ).click();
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

test( 'setup screen warns when backups are downloadable', async ( {
	page,
} ) => {
	const screen = page.locator( '#open-optimizer-setup' );
	await page.goto(
		'/wp-admin/options-general.php?page=open-optimizer-setup'
	);
	await expect( screen.getByText( /Backups use/ ) ).toBeVisible();
	await expect( screen.getByText( /Backups can be downloaded/ ) ).toHaveCount(
		0
	);

	// A backup directory the nginx rule doesn't cover.
	fs.writeFileSync(
		EXPOSED_PLUGIN,
		`<?php add_filter( 'open_optimizer_backup_dir', fn() => wp_get_upload_dir()['basedir'] . '/oo-e2e-exposed' );`
	);
	try {
		await page.reload();
		await expect(
			screen.getByText( /Backups can be downloaded/ )
		).toBeVisible();
		await expect( screen.locator( 'pre code' ) ).toContainText(
			'deny all;'
		);

		await page.goto( '/wp-admin/site-health.php' );
		await expect(
			page.getByText(
				'Image optimizer backups can be downloaded from the web'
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
