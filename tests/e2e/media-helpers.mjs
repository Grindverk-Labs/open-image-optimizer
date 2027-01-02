/**
 * Helpers for the Media Library end-to-end tests: uploads through both
 * WordPress pipelines, on-disk file state, and cleanup.
 */
import { expect, test } from './test.mjs';
import fs from 'node:fs';
import path from 'node:path';

import { WP_PATH, wp, wpJson } from './wp.mjs';

const FIXTURES = path.resolve( import.meta.dirname, '../fixtures' );
/**
 * @param {string} name Fixture name, or an absolute path.
 * @return {string} Absolute path.
 */
const source = ( name ) =>
	path.isAbsolute( name ) ? name : path.join( FIXTURES, name );

const HOOK_LOG = path.join(
	WP_PATH,
	'wp-content/open-optimizer-hook-log.jsonl'
);

const maxId = () =>
	Number(
		wp(
			'eval',
			'global $wpdb; echo (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );'
		)
	);

/**
 * Every file of an attachment as stored on disk, plus its version URL.
 *
 * @param {number} id Attachment ID.
 * @return {Object[]} { key, sha1, bytes, width, height, url, originalUrl }.
 */
export const files = ( id ) =>
	wpJson( `
		$base = wp_get_upload_dir();
		$dir  = wp_basename( OpenOptimizer\\Originals\\OriginalStore::dir() );
		echo wp_json_encode( array_map(
			fn( $f ) => array(
				'key'       => $f['key'],
				'sha1'      => sha1_file( $f['path'] ),
				'bytes'     => filesize( $f['path'] ),
				'width'     => $f['width'],
				'height'    => $f['height'],
				'url'       => $base['baseurl'] . '/' . $f['key'],
				'original'  => (bool) $f['original'],
				'originalUrl' => $base['baseurl'] . '/' . $dir . '/' . $f['key'],
			),
			array_values( OpenOptimizer\\Media\\FileSet::for_attachment( ${ id } ) )
		) );
	` );

export const attachmentUrl = ( id ) =>
	wp( 'eval', `echo wp_get_attachment_url( ${ id } );` );

/**
 * Matches the requests that download a file to optimize it. Decoded: with
 * plain permalinks (bin/compat sites) the path is an encoded parameter, which
 * a URL pattern with slashes never matches.
 *
 * @param {URL} url Request address.
 * @return {boolean} Whether it is one.
 */
export const sourceDownloads = ( url ) =>
	/items\/\d+\/source/.test( decodeURIComponent( url.href ) );

/**
 * Uploads a fixture with the classic uploader (Media › Add New).
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          name Fixture file name.
 * @return {Promise<number>} Attachment ID.
 */
export async function uploadClassic( page, name ) {
	await page.goto( '/wp-admin/media-new.php' );
	await page
		.locator( '#plupload-upload-ui input[type=file]' )
		.setInputFiles( source( name ) );
	const item = page.locator(
		'#media-items .media-item:has(.edit-attachment)'
	);
	await expect( item ).toHaveCount( 1, { timeout: 60000 } );
	const href =
		( await item
			.locator( '.edit-attachment' )
			.first()
			.getAttribute( 'href' ) ) || '';
	const match = /[?&]post=(\d+)/.exec( href );
	expect( match, `Edit link has a post ID: ${ href }` ).not.toBeNull();
	const id = Number( match[ 1 ] );
	expect( id ).toBeGreaterThan( 0 );
	return id;
}

/**
 * Uploads a fixture through the block editor. Over https, WordPress 7.1
 * makes the sub-sizes in the browser and finalizes afterwards, where the page
 * is cross-origin isolated: it sends the header only to Chromium 137+, so in
 * Firefox and WebKit the server makes them during the upload.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          name Fixture file name.
 * @param {string}                          type MIME type.
 * @return {Promise<number>} Attachment ID.
 */
export async function uploadBlockEditor( page, name, type ) {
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
	// WordPress's own check (detectClientSideMediaSupport in upload-media).
	const inBrowser = await page.evaluate(
		() => typeof SharedArrayBuffer !== 'undefined'
	);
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
			fileName: path.basename( name ),
			mime: type,
			base64: fs.readFileSync( source( name ) ).toString( 'base64' ),
		}
	);
	// Wait for /finalize (wp_generate_attachment_metadata, context "update"),
	// or for the upload itself when the server made the sizes ("create").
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
							h.context === ( inBrowser ? 'update' : 'create' )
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
export async function optimize( panel ) {
	await panel.getByRole( 'button', { name: /^Optimize/ } ).click();
	await expect(
		panel.locator( '.open-optimizer-panel__progress' )
	).toContainText( 'Optimizing' );
	await waitForOptimized( panel );
}

/**
 * Waits for a panel's whole job. The summary shows after the first file, and
 * the largest files come last.
 *
 * @param {import('@playwright/test').Locator} panel
 */
export async function waitForOptimized( panel ) {
	await expect(
		panel.locator( '.open-optimizer-panel__summary' )
	).toContainText( 'Optimized:', { timeout: 180000 } );
	await expect(
		panel.getByRole( 'button', { name: 'Cancel optimization' } )
	).toHaveCount( 0, { timeout: 180000 } );
}

/**
 * Checks files after optimization: same keys, URLs and dimensions, the
 * main file smaller, nothing larger, versions present and not downloadable.
 *
 * @param {import('@playwright/test').APIRequestContext} request
 * @param {Object[]}                                     before
 * @param {Object[]}                                     after
 */
export async function expectOptimized( request, before, after ) {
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
		expect( f.original, f.key ).toBe( true );
		const response = await request.get( f.originalUrl );
		expect( response.status(), f.originalUrl ).toBe( 403 );
	}
}

/**
 * Overrides plugin settings for the spec file and restores them afterwards.
 *
 * @param {Object} overrides Settings to merge, e.g. { automatic: false }.
 */
export function settingsDuringAll( overrides ) {
	// A fresh site has no stored settings; null restores that.
	let saved;
	test.beforeAll( () => {
		saved = wp(
			'eval',
			`$before = get_option( 'open_optimizer_settings', null );
			update_option( 'open_optimizer_settings', array_merge( (array) ( $before ?? array() ), json_decode( '${ JSON.stringify(
				overrides
			) }', true ) ) );
			echo wp_json_encode( $before );`
		);
	} );
	test.afterAll( () => {
		if ( saved === 'null' ) {
			wp( 'option', 'delete', 'open_optimizer_settings' );
			return;
		}
		wp(
			'option',
			'update',
			'open_optimizer_settings',
			saved,
			'--format=json'
		);
	} );
}

/**
 * Deletes the attachments and auto-drafts created after the suite started
 * (IDs above the starting maximum; earlier drafts are left alone),
 * even when a test failed.
 *
 * @param {() => void} [extra] More cleanup.
 */
export function cleanUpAfterAll( extra = () => {} ) {
	let firstId;
	test.beforeAll( () => {
		firstId = maxId();
	} );
	test.afterAll( () => {
		wp(
			'eval',
			`foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
				if ( $id > ${ firstId } ) { wp_delete_attachment( $id, true ); }
			}
			foreach ( get_posts( array( 'post_status' => 'auto-draft', 'post_type' => 'post', 'numberposts' => -1, 'fields' => 'ids' ) ) as $p ) {
				if ( $p > ${ firstId } ) { wp_delete_post( $p, true ); }
			}`
		);
		extra();
	} );
}
