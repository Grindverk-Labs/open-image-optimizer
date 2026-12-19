/**
 * WebP versions: with the setting on, an upload gets a WebP version beside each
 * file whose version is smaller; the settings turn them off and delete them.
 */
import { expect, test } from './test.mjs';

import { guardSiteWide } from './disposable.mjs';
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

test( 'a failed WebP deletion reports the leftover path instead of success', async ( {
	page,
} ) => {
	const path = '/open-optimizer/v1/versions';
	const answer = {
		deleted: 0,
		problems: { '2026/12/photo.jpg.webp': 'delete-failed' },
		bytes: 0,
		files: 0,
		images: 0,
	};
	await guardSiteWide( page, path, answer );
	// Stub even on disposable sites: a real deletion would affect the next test.
	await page.route(
		( url ) => decodeURIComponent( url.toString() ).includes( path ),
		( route ) =>
			route.request().method() === 'GET'
				? route.continue()
				: route.fulfill( { json: answer } )
	);
	await recordSpeech( page );
	await page.goto( TOOLS );
	await page.getByRole( 'button', { name: 'Delete WebP versions…' } ).click();
	const before = ( await spoken( page ) ).length;
	await page
		.getByRole( 'button', { name: 'Delete WebP versions', exact: true } )
		.click();
	const message =
		'2026/12/photo.jpg.webp: the WebP file could not be deleted. Remove it manually from uploads';
	await expect(
		page.locator( '#open-optimizer-tools' ).getByText( message )
	).toBeVisible();
	await expect
		.poll( async () => ( await spoken( page ) ).slice( before ) )
		.toEqual( [ 'Deleting the WebP versions.', message ] );
} );

test( 'the settings turn versions off and delete them', async ( { page } ) => {
	// Deleting reaches every image on the site: stubbed on the dev site,
	// real on a throwaway one.
	const guard = await guardSiteWide( page, '/open-optimizer/v1/versions', {
		deleted: 1,
		problems: {},
		bytes: 0,
		files: 0,
		images: 0,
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
