/**
 * The largest size WordPress keeps (max image size plan): the Large images
 * settings card, and uploads scaled to another size on both upload pipelines
 * (classic over http, the block editor's client-side processing over https).
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';
import fs from 'node:fs';
import path from 'node:path';

import {
	cleanUpAfterAll,
	settingsDuringAll,
	uploadBlockEditor,
	uploadClassic,
} from './media-helpers.mjs';
import { WP_PATH, wpJson } from './wp.mjs';

const SETUP = '/wp-admin/options-general.php?page=open-optimizer-setup';

test.describe.configure( { mode: 'serial', timeout: 4 * 60 * 1000 } );

cleanUpAfterAll();
settingsDuringAll( {
	automatic: false,
	setup_complete: true,
	max_size: { mode: 'custom', px: 2000 },
} );

/**
 * The attachment's main file and full-size upload, as WordPress records them.
 *
 * @param {number} id Attachment ID.
 * @return {{ file: string, width: number, height: number, original: ?string }} Metadata.
 */
const metaOf = ( id ) =>
	wpJson( `
		$meta = wp_get_attachment_metadata( ${ id } );
		echo wp_json_encode( array(
			'file'     => $meta['file'],
			'width'    => $meta['width'],
			'height'   => $meta['height'],
			'original' => $meta['original_image'] ?? null,
		) );
	` );

/**
 * Checks a 4000×3000 upload was scaled to 2000×1500 and kept its full-size
 * file.
 *
 * @param {number} id  Attachment ID.
 * @param {string} ext File extension.
 */
function expectScaled( id, ext ) {
	const meta = metaOf( id );
	expect( meta.file ).toMatch( new RegExp( `-scaled\\.${ ext }$` ) );
	expect( [ meta.width, meta.height ] ).toEqual( [ 2000, 1500 ] );
	const full = meta.file.replace( `-scaled.${ ext }`, `.${ ext }` );
	expect( meta.original ).toBe( path.basename( full ) );
	expect(
		fs.existsSync( path.join( WP_PATH, 'wp-content/uploads', full ) )
	).toBe( true );
}

test( 'the Large images card saves the limit', async ( { page } ) => {
	await page.goto( SETUP );
	const card = page
		.locator( '.components-card' )
		.filter( { hasText: 'Large images' } );
	const limit = card.getByRole( 'radio', { name: 'Another size' } );
	await expect( limit ).toBeChecked();
	const size = card.getByRole( 'spinbutton', {
		name: 'Largest width or height, in pixels (1,000 to 10,000)',
	} );
	await expect( size ).toHaveValue( '2000' );
	const axe = await new AxeBuilder( { page } )
		.include( '.open-optimizer-setup' )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	await size.fill( '1800' );
	await page.getByRole( 'button', { name: 'Save settings' } ).click();
	await page.waitForURL( /updated=1/ );
	expect(
		wpJson(
			"echo wp_json_encode( OpenOptimizer\\Settings\\Settings::get()['max_size'] );"
		)
	).toEqual( { mode: 'custom', px: 1800 } );

	await card
		.getByRole( 'radio', { name: "Don't scale large images" } )
		.check();
	await expect( size ).toHaveCount( 0 );

	// Back to the spec's settings for the uploads below.
	wpJson(
		"OpenOptimizer\\Settings\\Settings::update( array( 'max_size' => array( 'mode' => 'custom', 'px' => 2000 ) ) ); echo 'null';"
	);
} );

test( 'a classic upload is scaled to the limit', async ( { page } ) => {
	const id = await uploadClassic( page, 'gen/large.jpg' );
	expectScaled( id, 'jpg' );
} );

test.describe( 'block editor pipeline (https)', () => {
	// The compatibility sites (bin/compat) are served over http only.
	test.skip( !! process.env.OO_COMPAT_SITE, 'Needs the https dev site.' );
	test.use( { baseURL: 'https://oio.local', ignoreHTTPSErrors: true } );

	test( 'the browser scales to the limit', async ( { page } ) => {
		const id = await uploadBlockEditor(
			page,
			'gen/large.jpg',
			'image/jpeg'
		);
		expectScaled( id, 'jpg' );
	} );
} );
