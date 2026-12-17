/**
 * WebP versions: with the setting on, an upload gets a WebP version beside each
 * file whose version is smaller; the settings turn them off and delete them.
 */
import { expect, test } from './test.mjs';

import { disposableSite, guardSiteWide } from './disposable.mjs';
import { recordSpeech, spoken } from './speech.mjs';
import {
	cleanUpAfterAll,
	settingsDuringAll,
	uploadClassic,
} from './media-helpers.mjs';
import { wp, wpJson } from './wp.mjs';

const SETUP = '/wp-admin/options-general.php?page=open-optimizer-setup';
const TOOLS = '/wp-admin/tools.php?page=open-optimizer-tools';

test.describe.configure( { mode: 'serial' } );

cleanUpAfterAll();
settingsDuringAll( {
	automatic: true,
	setup_complete: true,
	formats: { webp: true },
} );

/**
 * Each file of an attachment, with its WebP version and the last job's outcome
 * for that version.
 *
 * @param {number} id Attachment ID.
 * @return {Object[]} { key, url, bytes, version: { bytes }|null, outcome: { status, reason }|null }.
 */
const versionsOf = ( id ) =>
	wpJson( `
		$base  = wp_get_upload_dir()['baseurl'];
		$items = array();
		foreach ( OpenOptimizer\\Queue\\JobRepository::items( OpenOptimizer\\Media\\State::get( ${ id } )['last_job_id'] ) as $item ) {
			$items[ $item['file_key'] ] = $item['result']['versions']['webp'] ?? null;
		}
		$list = array();
		foreach ( OpenOptimizer\\Media\\FileSet::for_attachment( ${ id }, false ) as $key => $f ) {
			$list[] = array(
				'key'     => $key,
				'url'     => $base . '/' . $key,
				'bytes'   => $f['bytes'],
				'version'    => $f['versions']['webp'] ?? null,
				'onDisk'  => file_exists( $f['path'] . '.webp' ),
				'outcome' => $items[ $key ] ?? null,
			);
		}
		echo wp_json_encode( $list );
	` );

let id;

test( 'an upload gets WebP versions beside its files', async ( {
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

	const list = versionsOf( id );
	for ( const file of list ) {
		// Every file was asked for a version: kept, or skipped as not smaller.
		expect( file.outcome?.status, file.key ).toMatch( /^(done|skipped)$/ );
		if ( file.outcome.status === 'skipped' ) {
			expect( file.outcome.reason, file.key ).toBe( 'not-smaller' );
		}
		expect( file.onDisk, file.key ).toBe( file.outcome.status === 'done' );
	}
	const copied = list.filter( ( file ) => file.version );
	expect( copied.length ).toBeGreaterThan( 0 );
	for ( const file of copied ) {
		const response = await request.get( `${ file.url }.webp` );
		expect( response.status(), file.key ).toBe( 200 );
		expect( response.headers()[ 'content-type' ] ).toBe( 'image/webp' );
		const body = await response.body();
		expect( body.length ).toBe( file.version.bytes );
		expect( body.length ).toBeLessThan( file.bytes );
	}
} );

test( 'the panel and the log show each version, or why there is none', async ( {
	page,
} ) => {
	const list = versionsOf( id );
	const copied = list.filter( ( file ) => file.version ).length;
	const skipped = list.filter(
		( file ) => file.outcome.status === 'skipped'
	).length;
	const size = /WebP version: [\d.]+ [kM]B \(−\d+%\), lossy, quality \d+/g;

	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	const panel = page.locator( '#open-optimizer .open-optimizer-panel' );
	await panel.getByText( 'Sizes', { exact: true } ).click();
	const sizes = panel.locator( '.open-optimizer-panel__files li' );
	await expect( sizes ).toHaveCount( list.length );
	await expect(
		panel.locator( '.open-optimizer-panel__version' )
	).toHaveCount( copied + skipped );
	const text = ( await sizes.allTextContents() ).join( '\n' );
	expect( text.match( size ) ?? [] ).toHaveLength( copied );
	expect(
		text.match( /No WebP version: not smaller than the file/g ) ?? []
	).toHaveLength( skipped );

	await page.goto(
		`/wp-admin/upload.php?page=open-optimizer-logs&attachment=${ id }`
	);
	const row = page
		.getByRole( 'table', { name: 'Optimization log records' } )
		.locator( 'tbody > tr' )
		.first();
	await expect( row ).toContainText( 'WebP versions' );
	await row.getByRole( 'button', { name: /^Show \d+ files?$/ } ).click();
	const files = page.getByRole( 'table', { name: 'Files' } );
	await expect(
		files.getByRole( 'columnheader', { name: 'WebP version' } )
	).toBeVisible();
	await expect(
		files.getByRole( 'cell', { name: /^[\d.]+ [kM]B \(−\d+%\)/ } )
	).toHaveCount( copied );
	await expect(
		files.getByRole( 'cell', {
			name: /^Skipped: not smaller than the file/,
		} )
	).toHaveCount( skipped );
} );

test( 'the settings turn versions off and delete them', async ( { page } ) => {
	// Deleting reaches every image on the site: stubbed on the dev site,
	// real on a throwaway one.
	const guard = await guardSiteWide( page, '/open-optimizer/v1/versions', {
		deleted: 1,
		failed: 0,
		conflicts: 0,
		failed_ids: [],
		bytes: 0,
		files: 0,
		images: 0,
		pending: 0,
	} );

	// Images the deletion reaches: every one with versions, or the stub's one.
	const images = guard.real
		? wpJson(
				'echo wp_json_encode( OpenOptimizer\\Media\\Versions::usage() );'
			).images
		: 1;
	await recordSpeech( page );
	await page.goto( SETUP );
	const card = page
		.locator( '.components-card' )
		.filter( { hasText: 'Next-gen formats' } );
	const toggle = card.getByRole( 'checkbox', {
		name: 'Also create WebP versions',
	} );
	await expect( toggle ).toBeChecked();

	// Off, and saved.
	await toggle.uncheck();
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

	// Delete on the tools page, with a way back, and focus kept on the card.
	await page.goto( TOOLS );
	const tools = page.locator( '.components-card' ).filter( {
		has: page.getByRole( 'heading', { name: 'WebP versions' } ),
	} );
	const usage = tools.getByText( /^WebP versions currently use / );
	const ask = tools.getByRole( 'button', { name: 'Delete WebP versions…' } );
	await ask.click();
	const keep = tools.getByRole( 'button', { name: 'Keep WebP versions' } );
	await expect( keep ).toBeFocused();
	// The question and the cache warning, for screen readers.
	await expect(
		tools.getByRole( 'group', {
			name: 'Confirm deleting the WebP versions',
		} )
	).toHaveAccessibleDescription(
		/^Delete every WebP version\? .+ If your site uses a page cache or CDN, purge it afterwards\./
	);
	await keep.click();
	await expect( ask ).toBeFocused();
	await ask.click();
	const before = ( await spoken( page ) ).length;
	await tools
		.getByRole( 'button', { name: 'Delete WebP versions', exact: true } )
		.click();
	await expect( usage ).toBeFocused();
	// The start, then the result.
	await expect
		.poll( async () => ( await spoken( page ) ).slice( before ) )
		.toEqual( [
			'Deleting the WebP versions.',
			images === 1
				? 'Deleted the WebP versions of 1 image.'
				: `Deleted the WebP versions of ${ images } images.`,
		] );
	await expect( usage ).toHaveText( /^WebP versions currently use 0/ );
	await expect( ask ).toHaveCount( 0 );
	// Cached pages still name them: what to do stays on screen.
	await expect(
		tools.getByText( /^If your site uses a page cache or CDN, purge it/ )
	).toBeVisible();
	expect( guard.sent ).toEqual( [ 'DELETE' ] );
	// Gone for real, or kept by the stub.
	expect( versionsOf( id ).some( ( file ) => file.onDisk ) ).toBe(
		! guard.real
	);
} );

test( 'a real partial deletion preserves a changed version', async ( {
	page,
} ) => {
	test.skip(
		! disposableSite(),
		'This deletes versions on the disposable site.'
	);
	wp(
		'eval',
		"OpenOptimizer\\Settings\\Settings::update( array( 'automatic' => false ) );"
	);
	const attachment = await uploadClassic( page, 'photo.jpg' );
	const planted = wpJson( `
		$files = array_slice( OpenOptimizer\\Media\\FileSet::for_attachment( ${ attachment }, false ), 0, 2, true );
		$paths = array();
		foreach ( $files as $key => $file ) {
			$path = $file['path'] . '.webp';
			file_put_contents( $path, 'owned version' );
			OpenOptimizer\\Media\\State::record_version( ${ attachment }, $key, 'webp', array( 'bytes' => filesize( $path ), 'sha1' => sha1_file( $path ) ) );
			$paths[] = $path;
		}
		file_put_contents( $paths[0], str_repeat( 'x', 2048 ) );
		echo wp_json_encode( $paths );
	` );
	expect( planted ).toHaveLength( 2 );
	try {
		const guard = await guardSiteWide(
			page,
			'/open-optimizer/v1/versions',
			{}
		);
		expect( guard.real ).toBe( true );
		await recordSpeech( page );
		await page.goto( TOOLS );
		const tools = page.locator( '.components-card' ).filter( {
			has: page.getByRole( 'heading', { name: 'WebP versions' } ),
		} );
		await tools
			.getByRole( 'button', { name: 'Delete WebP versions…' } )
			.click();
		await tools
			.getByRole( 'button', {
				name: 'Delete WebP versions',
				exact: true,
			} )
			.click();
		const message =
			'Deleted the WebP versions of 0 images. WebP versions of 1 image could not all be deleted. Some files differ from the recorded versions. Check them before trying again.';
		await expect(
			tools.getByText( message, { exact: true } )
		).toBeVisible();
		await expect(
			tools.getByText( /^WebP versions currently use 2/ )
		).toBeVisible();
		expect( await spoken( page ) ).toEqual( [
			'Deleting the WebP versions.',
			message,
		] );
		const after = wpJson( `
			$records = OpenOptimizer\\Media\\State::get( ${ attachment } )['versions'];
			echo wp_json_encode( array(
				'changed' => file_get_contents( ${ JSON.stringify( planted[ 0 ] ) } ),
				'other_exists' => file_exists( ${ JSON.stringify( planted[ 1 ] ) } ),
				'records' => $records,
			) );
		` );
		expect( after.changed ).toBe( 'x'.repeat( 2048 ) );
		expect( after.other_exists ).toBe( false );
		expect( Object.values( after.records )[ 0 ].webp.deliverable ).toBe(
			false
		);
	} finally {
		wp( 'eval', `wp_delete_file( ${ JSON.stringify( planted[ 0 ] ) } );` );
	}
} );

test( 'partial deletion reports the remaining usage and conflict once', async ( {
	page,
} ) => {
	await page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes(
				'/open-optimizer/v1/versions'
			),
		( route ) =>
			route.fulfill( {
				json:
					route.request().method() === 'GET'
						? { bytes: 4096, files: 3, images: 3, pending: 0 }
						: {
								deleted: 1,
								failed: 2,
								conflicts: 1,
								failed_ids: [ 2, 3 ],
								bytes: 2048,
								files: 2,
								images: 2,
								pending: 2,
							},
			} )
	);
	await recordSpeech( page );
	await page.goto( TOOLS );
	const tools = page.locator( '.components-card' ).filter( {
		has: page.getByRole( 'heading', { name: 'WebP versions' } ),
	} );
	await tools
		.getByRole( 'button', { name: 'Delete WebP versions…' } )
		.click();
	await tools
		.getByRole( 'button', { name: 'Delete WebP versions', exact: true } )
		.click();
	const message =
		'Deleted the WebP versions of 1 image. WebP versions of 2 images could not all be deleted. Some files differ from the recorded versions. Check them before trying again.';
	await expect( tools.getByText( message, { exact: true } ) ).toBeVisible();
	await expect(
		tools.getByText( /^WebP versions currently use 2/ )
	).toBeVisible();
	await expect(
		tools.getByRole( 'button', { name: 'Delete WebP versions…' } )
	).toBeVisible();
	expect( await spoken( page ) ).toEqual( [
		'Deleting the WebP versions.',
		message,
	] );
} );
