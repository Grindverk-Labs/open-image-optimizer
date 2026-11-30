/**
 * Uploads over WordPress's big image threshold (2560 px, not filtered here):
 * WordPress keeps the upload as original_image and makes a "-scaled" copy the
 * main file. Both upload pipelines (classic over http, the block editor's
 * client-side processing over https), JPEG and PNG, and the megapixel limit,
 * which stops the 12 MP upload but not the scaled file or its sizes. Real
 * photos over the default limits run when OO_LARGE_IMAGES is set (see the end).
 */
import { expect, test } from './test.mjs';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

import {
	cleanUpAfterAll,
	expectOptimized,
	files,
	optimize,
	settingsDuringAll,
	uploadBlockEditor,
	uploadClassic,
} from './media-helpers.mjs';
import { wpAtLeast, wpJson } from './wp.mjs';

const MIME = { jpg: 'image/jpeg', png: 'image/png' };
const sha1 = ( name ) =>
	crypto
		.createHash( 'sha1' )
		.update(
			fs.readFileSync(
				path.resolve( import.meta.dirname, '../fixtures', name )
			)
		)
		.digest( 'hex' );

test.describe.configure( { mode: 'serial', timeout: 6 * 60 * 1000 } );

cleanUpAfterAll();
// These tests optimize by hand; automatic uploads are covered in queue.spec.
settingsDuringAll( { automatic: false } );

/**
 * Checks that WordPress scaled a 4000×3000 fixture: the 2560×1920 "-scaled"
 * file is the main file and listed first, the upload is original_image and
 * listed last.
 *
 * @param {number}   id   Attachment ID.
 * @param {Object[]} list files() of the attachment.
 * @param {string}   ext  File extension.
 */
function expectScaled( id, list, ext ) {
	const meta = wpJson( `
		$meta = wp_get_attachment_metadata( ${ id } );
		echo wp_json_encode( array(
			'file'     => $meta['file'],
			'width'    => $meta['width'],
			'height'   => $meta['height'],
			'original' => $meta['original_image'] ?? null,
		) );
	` );
	expect( meta.file ).toMatch( new RegExp( `-scaled\\.${ ext }$` ) );
	expect( [ meta.width, meta.height ] ).toEqual( [ 2560, 1920 ] );
	expect( meta.original ).toMatch(
		new RegExp( `^large(-\\d+)?\\.${ ext }$` )
	);

	expect( list[ 0 ].key ).toBe( meta.file );
	expect( [ list[ 0 ].width, list[ 0 ].height ] ).toEqual( [ 2560, 1920 ] );
	const upload = list.at( -1 );
	expect( upload.key.endsWith( `/${ meta.original }` ) ).toBe( true );
	expect( [ upload.width, upload.height ] ).toEqual( [ 4000, 3000 ] );
}

for ( const ext of [ 'jpg', 'png' ] ) {
	test( `classic upload: a large ${ ext } is scaled, optimized with its original_image, and restored`, async ( {
		page,
		request,
	} ) => {
		// WordPress scales large PNGs from 6.8 (6.6 and 6.7 leave them, #48736).
		test.skip(
			ext === 'png' && ! wpAtLeast( '6.8' ),
			'This WordPress does not scale PNGs.'
		);
		const id = await uploadClassic( page, `gen/large.${ ext }` );
		const before = files( id );
		expectScaled( id, before, ext );

		await page.goto( '/wp-admin/upload.php?mode=list' );
		const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
		await expect( panel ).toContainText( 'Not optimized.' );
		await optimize( panel );

		const after = files( id );
		await expectOptimized( request, before, after );
		// The 12 MP upload itself was replaced too, not only the sizes.
		expect( after.at( -1 ).bytes ).toBeLessThan( before.at( -1 ).bytes );

		await panel
			.getByRole( 'button', { name: 'Restore original images' } )
			.click();
		await expect( panel ).toContainText( 'Not optimized.' );
		expect( files( id ).map( ( f ) => f.sha1 ) ).toEqual(
			before.map( ( f ) => f.sha1 )
		);
	} );
}

// Automatic, as a large upload usually arrives: upload jobs log the files they
// skip up front (manual jobs leave them out).
test.describe( 'megapixel limit, automatic upload', () => {
	settingsDuringAll( {
		automatic: true,
		setup_complete: true,
		limits: { max_bytes: 25 * 1024 * 1024, max_megapixels: 10 },
	} );

	test( 'the 12 MP upload is skipped and logged; the scaled file is optimized', async ( {
		page,
		request,
	} ) => {
		// The upload page runs the queue.
		const id = await uploadClassic( page, 'gen/large.jpg' );
		const lastLog = () =>
			wpJson(
				`echo wp_json_encode( OpenOptimizer\\Log\\Logger::for_attachment( ${ id } )[0] ?? null );`
			);
		await expect
			.poll( () => lastLog()?.outcome, { timeout: 180000 } )
			.toBe( 'optimized' );

		const after = files( id );
		expectScaled( id, after, 'jpg' );
		const upload = after.at( -1 );
		// Untouched: still the fixture, byte for byte, with no original copy.
		expect( upload.sha1 ).toBe( sha1( 'gen/large.jpg' ) );
		expect( upload.original ).toBe( false );
		// The scaled main file (4.9 MP) is under the limit and was replaced.
		expect( after[ 0 ].original ).toBe( true );
		const response = await request.get( after[ 0 ].originalUrl );
		expect( response.status() ).toBe( 403 );

		const log = lastLog();
		// Only the upload is over the limit.
		expect(
			log.files
				.filter( ( f ) => f.reason === 'too-many-pixels' )
				.map( ( f ) => f.key )
		).toEqual( [ upload.key ] );
		const entry = log.files.find( ( f ) => f.key === upload.key );
		expect( entry ).toMatchObject( {
			status: 'skipped',
			reason: 'too-many-pixels',
		} );
	} );
} );

test.describe( 'block editor pipeline (https)', () => {
	// The compatibility sites (bin/compat) are served over http only.
	test.skip( !! process.env.OO_COMPAT_SITE, 'Needs the https dev site.' );
	test.use( { baseURL: 'https://oio.local', ignoreHTTPSErrors: true } );

	for ( const ext of [ 'jpg', 'png' ] ) {
		test( `a large ${ ext } is scaled and optimized with its original_image`, async ( {
			page,
			request,
		} ) => {
			const id = await uploadBlockEditor(
				page,
				`gen/large.${ ext }`,
				MIME[ ext ]
			);
			const before = files( id );
			expectScaled( id, before, ext );

			await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
			const panel = page.locator(
				'#open-optimizer .open-optimizer-panel'
			);
			await expect( panel ).toContainText( 'Not optimized.' );
			await optimize( panel );

			const after = files( id );
			await expectOptimized( request, before, after );
			expect( after.at( -1 ).bytes ).toBeLessThan(
				before.at( -1 ).bytes
			);
		} );
	}
} );

/*
 * Opt-in: real photos far over the threshold, some over the default limits
 * (25 MB, 24 MP). Not committed (tens of MB each).
 *
 *   OO_LARGE_IMAGES=/path/to/images npx playwright test large-images
 */
const LARGE = process.env.OO_LARGE_IMAGES;
const LIMITS = { bytes: 25 * 1024 * 1024, pixels: 24 * 1000 * 1000 };

test.describe( 'real large photos, automatic upload, default limits', () => {
	test.skip( ! LARGE, 'Set OO_LARGE_IMAGES to run real large photos.' );
	test.describe.configure( { timeout: 10 * 60 * 1000 } );
	settingsDuringAll( { automatic: true, setup_complete: true } );

	const photos = LARGE
		? fs
				.readdirSync( LARGE )
				.filter( ( name ) => /\.(jpe?g|png)$/i.test( name ) )
				.sort()
		: [];

	for ( const name of photos ) {
		test( name, async ( { page } ) => {
			const file = path.join( LARGE, name );
			const id = await uploadClassic( page, file );
			const lastLog = () =>
				wpJson(
					`echo wp_json_encode( OpenOptimizer\\Log\\Logger::for_attachment( ${ id } )[0] ?? null );`
				);
			await expect
				.poll( () => lastLog()?.outcome, { timeout: 8 * 60 * 1000 } )
				.toBe( 'optimized' );

			// WordPress scaled it: the longer side of the main file is 2560.
			const list = files( id );
			const main = list[ 0 ];
			expect( main.key ).toMatch( /-scaled\.\w+$/ );
			expect( Math.max( main.width, main.height ) ).toBe( 2560 );
			expect( main.original ).toBe( true );

			// The upload, as original_image, is optimized unless it is over
			// a limit, which the log names.
			const upload = list.at( -1 );
			const bytes = fs.statSync( file ).size;
			const pixels = upload.width * upload.height;
			expect( Math.max( upload.width, upload.height ) ).toBeGreaterThan(
				2560
			);
			const entry = lastLog().files.find( ( f ) => f.key === upload.key );
			if ( bytes > LIMITS.bytes ) {
				expect( entry ).toMatchObject( {
					status: 'skipped',
					reason: 'too-large-bytes',
				} );
			} else if ( pixels > LIMITS.pixels ) {
				expect( entry ).toMatchObject( {
					status: 'skipped',
					reason: 'too-many-pixels',
				} );
			} else {
				expect( entry.status ).toBe( 'done' );
				expect( upload.bytes ).toBeLessThan( bytes );
			}
		} );
	}
} );
