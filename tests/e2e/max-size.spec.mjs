/**
 * The largest size WordPress keeps (max image size plan): the Large images
 * settings card, uploads scaled to another size, and the full-size upload
 * deleted when asked, on both upload pipelines (classic over http, the block
 * editor's client-side processing over https).
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';
import fs from 'node:fs';
import path from 'node:path';

import { guardSiteWide } from './disposable.mjs';
import {
	cleanUpAfterAll,
	files,
	settingsDuringAll,
	uploadBlockEditor,
	uploadClassic,
} from './media-helpers.mjs';
import { recordSpeech, spoken } from './speech.mjs';
import { WP_PATH, wpJson } from './wp.mjs';

const SETUP = '/wp-admin/options-general.php?page=open-optimizer-setup';

test.describe.configure( { mode: 'serial', timeout: 4 * 60 * 1000 } );

cleanUpAfterAll();
settingsDuringAll( {
	automatic: false,
	setup_complete: true,
	max_size: { mode: 'custom', px: 2000, keep_full_size: false },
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
 * Checks a 4000×3000 upload was scaled to 2000×1500 and its full-size file
 * deleted: no original_image, no file on disk, none among the image's files.
 *
 * @param {number} id  Attachment ID.
 * @param {string} ext File extension.
 */
function expectScaledWithoutFullSize( id, ext ) {
	const meta = metaOf( id );
	expect( meta.file ).toMatch( new RegExp( `-scaled\\.${ ext }$` ) );
	expect( [ meta.width, meta.height ] ).toEqual( [ 2000, 1500 ] );
	expect( meta.original ).toBeNull();
	const full = meta.file.replace( `-scaled.${ ext }`, `.${ ext }` );
	expect(
		fs.existsSync( path.join( WP_PATH, 'wp-content/uploads', full ) )
	).toBe( false );
	expect( files( id ).map( ( f ) => f.key ) ).not.toContain( full );
}

test( 'the Large images card saves the limit and the deletion choice', async ( {
	page,
} ) => {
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
	const remove = card.getByRole( 'checkbox', {
		name: 'Delete the full-size upload',
	} );
	await expect( remove ).toBeChecked();
	const axe = await new AxeBuilder( { page } )
		.include( '.open-optimizer-setup' )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	await size.fill( '1800' );
	await remove.uncheck();
	await page.getByRole( 'button', { name: 'Save settings' } ).click();
	await page.waitForURL( /updated=1/ );
	expect(
		wpJson(
			"echo wp_json_encode( OpenOptimizer\\Settings\\Settings::get()['max_size'] );"
		)
	).toEqual( { mode: 'custom', px: 1800, keep_full_size: true } );

	// Without scaling, there is no full-size upload to delete.
	await card
		.getByRole( 'radio', { name: "Don't scale large images" } )
		.check();
	await expect( remove ).toHaveCount( 0 );
	await expect( size ).toHaveCount( 0 );

	// Back to the spec's settings for the uploads below.
	wpJson(
		"OpenOptimizer\\Settings\\Settings::update( array( 'max_size' => array( 'mode' => 'custom', 'px' => 2000, 'keep_full_size' => false ) ) ); echo 'null';"
	);
} );

test( 'a classic upload is scaled to the limit and loses its full-size file', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'gen/large.jpg' );
	expectScaledWithoutFullSize( id, 'jpg' );
} );

test( 'full-size uploads already in the library are deleted after a confirmation', async ( {
	page,
} ) => {
	wpJson(
		"OpenOptimizer\\Settings\\Settings::update( array( 'max_size' => array( 'keep_full_size' => true ) ) ); echo 'null';"
	);
	const id = await uploadClassic( page, 'gen/large.jpg' );
	const full = metaOf( id ).original;
	expect( full ).toMatch( /^large(-\d+)?\.jpg$/ );
	const guard = await guardSiteWide(
		page,
		'/open-optimizer/v1/full-size/delete',
		{
			after: id,
			done: true,
			deleted: 1,
			kept: 0,
			failed: 0,
			bytes: 1048576,
		}
	);

	await recordSpeech( page );
	await page.goto( SETUP );
	const card = page
		.locator( '.components-card' )
		.filter( { hasText: 'Large images' } );
	await expect(
		card.getByText(
			/^\d+ images? keeps? (its|their) full-size uploads?, using .+\.$/
		)
	).toBeVisible();
	await card
		.getByRole( 'button', { name: 'Delete full-size uploads…' } )
		.click();
	const confirm = card.getByRole( 'group', {
		name: 'Confirm deleting the full-size uploads',
	} );
	await expect(
		confirm.getByRole( 'button', { name: 'Keep them' } )
	).toBeFocused();
	await confirm
		.getByRole( 'button', { name: 'Delete full-size uploads' } )
		.click();
	const result = card.getByText(
		/^Deleted the full-size uploads? of \d+ images?, freeing .+\.$/
	);
	await expect( result ).toBeVisible();
	expect( guard.sent ).toEqual( [ 'POST' ] );
	const text = await result.innerText();
	await expect
		.poll( () => spoken( page ) )
		.toEqual( [ 'Deleting the full-size uploads.', text ] );

	if ( guard.real ) {
		expect( metaOf( id ).original ).toBeNull();
		expect(
			fs.existsSync(
				path.join(
					WP_PATH,
					'wp-content/uploads',
					path.dirname( metaOf( id ).file ),
					full
				)
			)
		).toBe( false );
	}
	wpJson(
		"OpenOptimizer\\Settings\\Settings::update( array( 'max_size' => array( 'keep_full_size' => false ) ) ); echo 'null';"
	);
} );

test.describe( 'block editor pipeline (https)', () => {
	// The compatibility sites (bin/compat) are served over http only.
	test.skip( !! process.env.OO_COMPAT_SITE, 'Needs the https dev site.' );
	test.use( { baseURL: 'https://oio.local', ignoreHTTPSErrors: true } );

	test( 'the browser scales to the limit and the full-size file goes at finalize', async ( {
		page,
	} ) => {
		const id = await uploadBlockEditor(
			page,
			'gen/large.jpg',
			'image/jpeg'
		);
		expectScaledWithoutFullSize( id, 'jpg' );
	} );
} );
