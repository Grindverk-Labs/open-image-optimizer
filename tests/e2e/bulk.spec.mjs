/**
 * Bulk optimization: the Media list's bulk action, the Bulk page,
 * generating missing sizes, pause and resume, cancel, and a run that
 * carries on after its page is closed.
 *
 * Runs only ever cover images these tests import (scope "selected"), so the
 * dev site's own library is never touched.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';
import path from 'node:path';

import {
	cleanUpAfterAll,
	expectOptimized,
	files,
	settingsDuringAll,
} from './media-helpers.mjs';
import { recordSpeech, runnerIdle, spoken } from './speech.mjs';
import { importMedia, wp, wpJson } from './wp.mjs';

test.describe.configure( { mode: 'serial', timeout: 5 * 60 * 1000 } );

// Never leave a run behind for the next spec.
cleanUpAfterAll( () =>
	wp(
		'eval',
		'$run = OpenOptimizer\\Bulk\\BulkRepository::active_run(); if ( $run ) { OpenOptimizer\\Bulk\\BulkService::cancel( $run["id"] ); }'
	)
);
settingsDuringAll( { automatic: false, setup_complete: true } );

const FIXTURES = path.resolve( import.meta.dirname, '../fixtures' );
const BULK_PAGE = '/wp-admin/upload.php?page=open-optimizer-bulk';

/**
 * Imports fixtures with WP-CLI (no job: automatic optimization is off).
 *
 * @param {...string} names Fixture names.
 * @return {number[]} Attachment IDs.
 */
const importFixtures = ( ...names ) =>
	importMedia( names.map( ( name ) => path.join( FIXTURES, name ) ) );

/** @return {Object|null} The active run's row, or null. */
const activeRun = () =>
	wpJson(
		'echo wp_json_encode( OpenOptimizer\\Bulk\\BulkRepository::active_run() );'
	);

/** @return {Object|null} The last finished run's row, or null. */
const lastRun = () =>
	wpJson(
		'echo wp_json_encode( OpenOptimizer\\Bulk\\BulkRepository::last_finished() );'
	);

/**
 * Starts a run from the Bulk page over images passed as a selection.
 *
 * @param {import('@playwright/test').Page} page
 * @param {number[]}                        ids
 * @param {Object}                          [options]
 * @param {boolean}                         [options.regenerate]
 */
async function startRun( page, ids, { regenerate = false } = {} ) {
	await page.goto( `${ BULK_PAGE }&ids=${ ids.join( ',' ) }` );
	const card = page.getByRole( 'region', {
		name: 'Bulk image operations',
	} );
	await expect( card ).toContainText(
		'Optimize images already in your Media Library.'
	);
	await expect( card ).toContainText( 'so they’re never compressed twice' );
	await expect(
		page.getByLabel( new RegExp( `^The ${ ids.length } images? selected` ) )
	).toBeChecked();
	if ( regenerate ) {
		await page.getByLabel( 'Generate missing image sizes first' ).check();
	}
	await page.getByRole( 'button', { name: 'Start' } ).click();
	// The form and its Start button are gone: focus moves to the run.
	await expect(
		page.getByRole( 'heading', {
			name: /Bulk optimization (in progress|paused)/,
		} )
	).toBeFocused();
}

/**
 * Holds bulk advance requests until released, so a run makes no progress.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<() => Promise<void>>} Releases the hold.
 */
async function holdAdvance( page ) {
	const match = ( url ) =>
		decodeURIComponent( url.toString() ).includes( '/bulk/advance' );
	await page.route( match, ( route ) =>
		route.fulfill( {
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify( { prepared: 0, waiting: 1 } ),
		} )
	);
	return () => page.unroute( match );
}

/**
 * Waits until the active run has finished, and returns its row.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<Object>} The finished run.
 */
async function finished( page ) {
	const id = activeRun().id;
	let run;
	await expect
		.poll(
			() => {
				run = lastRun();
				return run?.id;
			},
			{ timeout: 180000, intervals: [ 500, 1000 ] }
		)
		.toBe( id );
	await expect( page.getByRole( 'button', { name: 'Start' } ) ).toBeVisible( {
		timeout: 10000,
	} );
	return run;
}

test( 'images selected in the Media list are optimized in bulk', async ( {
	page,
	request,
} ) => {
	const ids = importFixtures(
		'photo.jpg',
		'photo.webp',
		'graphic-alpha.png'
	);
	const before = files( ids[ 0 ] );

	await recordSpeech( page );
	await page.goto( '/wp-admin/upload.php?mode=list' );
	for ( const id of ids ) {
		await page.locator( `#cb-select-${ id }` ).check();
	}
	await page
		.locator( '#bulk-action-selector-top' )
		.selectOption( 'open_optimizer_bulk' );
	await page.locator( '#doaction' ).click();
	await expect( page ).toHaveURL( /page=open-optimizer-bulk/ );
	await expect(
		page.getByLabel( 'The 3 images selected in the Media Library' )
	).toBeChecked();

	// The settings the run uses, set on the Settings screen only.
	const uses = page.locator( '.open-optimizer-bulk__settings' );
	await expect( uses ).toHaveText(
		'Uses your settings: JPEG quality 82, WebP quality 80, WebP versions off. Change settings'
	);
	await expect(
		uses.getByRole( 'link', { name: 'Change settings' } )
	).toHaveAttribute( 'href', /page=open-optimizer-setup$/ );

	const form = await new AxeBuilder( { page } )
		.include( '#open-optimizer-bulk' )
		.analyze();
	expect( form.violations ).toEqual( [] );

	await page.getByRole( 'button', { name: 'Start' } ).click();
	await expect(
		page.getByRole( 'heading', { name: 'Bulk optimization in progress' } )
	).toBeVisible();
	const progress = await new AxeBuilder( { page } )
		.include( '#open-optimizer-bulk' )
		.analyze();
	expect( progress.violations ).toEqual( [] );

	const run = await finished( page );
	// Images by the outcome their log records get.
	await expect( page.locator( '#open-optimizer-bulk' ) ).toContainText(
		/3 of 3 \(\d optimized, \d skipped, 0 failed\)/
	);
	expect( run.status ).toBe( 'done' );
	expect( Number( run.files_done ) ).toBeGreaterThan( 0 );
	// What the files saved, against their size before.
	const percent = Math.round(
		( 100 * Number( run.bytes_saved ) ) / Number( run.source_bytes )
	);
	expect( percent ).toBeGreaterThan( 0 );
	await expect(
		page
			.locator( '.open-optimizer-bulk__counts div' )
			.filter( { hasText: 'Saved on the files' } )
	).toHaveText(
		new RegExp(
			`^Saved on the files\\s*[\\d.]+\\s[kM]B \\(−${ percent }%\\)$`
		)
	);
	// The page says the result once; the toolbar widget leaves it to it.
	await runnerIdle( page );
	expect( await spoken( page ) ).toEqual( [
		'Bulk optimization started.',
		expect.stringMatching(
			/^Bulk optimization finished: 3 images, [\d.]+ (kB|MB) saved\.$/
		),
	] );
	await expectOptimized( request, before, files( ids[ 0 ] ) );
	const jobType = wp(
		'eval',
		`echo OpenOptimizer\\Queue\\JobRepository::job( OpenOptimizer\\Media\\State::get( ${ ids[ 0 ] } )['last_job_id'] )['type'];`
	);
	expect( jobType ).toBe( 'bulk' );
} );

test( 'a changed size is named in the log and the run continues with the next image', async ( {
	page,
} ) => {
	const [ changed, other ] = importFixtures( 'photo.jpg', 'photo.jpg' );
	const key = wpJson( `
		$files = OpenOptimizer\\Media\\FileSet::for_attachment( ${ changed } );
		$size = array_values( $files )[1];
		if ( ! OpenOptimizer\\Originals\\OriginalStore::keep( ${ changed }, $size ) ) {
			throw new Exception( 'Could not keep size' );
		}
		file_put_contents( $size['path'], 'edit', FILE_APPEND );
		echo wp_json_encode( $size['key'] );
	` );
	const before = files( changed );
	await startRun( page, [ changed, other ] );
	await finished( page );
	await expect( page.locator( '#open-optimizer-bulk' ) ).toContainText(
		'2 of 2 (1 optimized, 1 skipped, 0 failed)'
	);
	expect( files( changed ) ).toEqual( before );
	await page.goto(
		`/wp-admin/upload.php?page=open-optimizer-logs&attachment=${ changed }`
	);
	await expect(
		page.getByText( /saved original was left untouched/ )
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Show 1 file' } ).click();
	await expect(
		page.getByRole( 'table', { name: 'Files' } ).getByRole( 'rowheader' )
	).toHaveText( key );
} );

test( 'with WebP versions turned on, a run makes the versions optimized images miss', async ( {
	page,
} ) => {
	const [ id ] = importFixtures( 'photo.jpg' );
	await startRun( page, [ id ] );
	await finished( page );
	const optimized = files( id );
	const webp = ( on ) =>
		wp(
			'eval',
			`OpenOptimizer\\Settings\\Settings::update( array( 'formats' => array( 'webp' => ${ on } ) ) );`
		);
	webp( 'true' );
	try {
		await recordSpeech( page );
		await page.goto( `${ BULK_PAGE }&ids=${ id }` );
		await expect(
			page.getByRole( 'region', { name: 'Bulk image operations' } )
		).toContainText(
			'Images left alone still get the WebP versions they are missing, made from their originals when kept.'
		);
		await expect(
			page.locator( '.open-optimizer-bulk__settings' )
		).toContainText( 'WebP versions on.' );
		await page.getByRole( 'button', { name: 'Start' } ).click();
		const run = await finished( page );

		// The files stay as they were; their versions are made.
		expect( files( id ).map( ( f ) => f.sha1 ) ).toEqual(
			optimized.map( ( f ) => f.sha1 )
		);
		const versions = Number( run.versions_made );
		expect( versions ).toBeGreaterThan( 0 );
		expect(
			wpJson(
				`echo wp_json_encode( count( OpenOptimizer\\Media\\State::get( ${ id } )['versions'] ) );`
			)
		).toBe( versions );
		expect( Number( run.files_done ) ).toBe( 0 );
		const counts = page.locator( '.open-optimizer-bulk__counts' );
		// Nothing optimized: the files saved nothing; the versions did.
		await expect(
			counts.locator( 'div', { hasText: 'Saved on the files' } )
		).toHaveText( /^Saved on the files\s*0\skB$/ );
		const saved = Number( run.versions_saved );
		expect( saved ).toBeGreaterThan( 0 );
		await expect(
			counts.locator( 'div', { hasText: 'WebP versions' } )
		).toHaveText(
			versions === 1
				? /^WebP versions\s*1 made, [\d.]+\s[kM]B smaller than the file it stands in for$/
				: new RegExp(
						`^WebP versions\\s*${ versions } made, [\\d.]+\\s[kM]B smaller than the files they stand in for$`
					)
		);
		await runnerIdle( page );
		expect( await spoken( page ) ).toEqual( [
			'Bulk optimization started.',
			versions === 1
				? 'Bulk optimization finished: 1 image, 0 kB saved. 1 WebP version made.'
				: `Bulk optimization finished: 1 image, 0 kB saved. ${ versions } WebP versions made.`,
		] );
	} finally {
		webp( 'false' );
	}
} );

test( 'missing sizes are generated, then optimized', async ( { page } ) => {
	const [ id ] = importFixtures( 'photo.jpg' );
	// Lose the medium size, file and all, as if it were registered later.
	const lost = wp(
		'eval',
		`$meta = wp_get_attachment_metadata( ${ id } );
		$file = dirname( get_attached_file( ${ id } ) ) . '/' . $meta['sizes']['medium']['file'];
		wp_delete_file( $file );
		unset( $meta['sizes']['medium'] );
		wp_update_attachment_metadata( ${ id }, $meta );
		echo OpenOptimizer\\Media\\FileSet::key_for( $file );`
	);

	await startRun( page, [ id ], { regenerate: true } );
	await finished( page );

	const medium = files( id ).find( ( f ) => f.key === lost );
	expect( medium, 'The size was made again' ).toBeTruthy();
	expect( medium.original, 'and optimized' ).toBe( true );
} );

test( 'a run pauses, resumes, and carries on after its page closes', async ( {
	context,
	page,
} ) => {
	const ids = importFixtures( 'photo.jpg', 'photo.webp' );
	const release = await holdAdvance( page );
	await startRun( page, ids );

	const runId = activeRun().id;
	await page.getByRole( 'button', { name: 'Pause' } ).click();
	await expect(
		page.getByRole( 'heading', { name: 'Bulk optimization paused' } )
	).toBeVisible();
	expect( activeRun().status ).toBe( 'paused' );
	await page.getByRole( 'button', { name: 'Resume' } ).click();
	await expect(
		page.getByRole( 'heading', { name: 'Bulk optimization in progress' } )
	).toBeVisible();
	// The run's counts, then only how this browser is doing: no second
	// Files and Saved counting other work.
	const panel = page.getByRole( 'region', {
		name: 'Bulk optimization in progress',
	} );
	await expect( panel.locator( 'dt', { hasText: 'Workers' } ) ).toBeVisible();
	await expect( panel.locator( 'dt' ) ).toHaveText( [
		'Images',
		'Files',
		'Saved on the files',
		'Workers',
		'Speed',
		'Average time per file',
	] );
	await release();

	// Close the page; any other admin page picks the run up.
	await page.close();
	const next = await context.newPage();
	await next.goto( '/wp-admin/index.php' );
	let finishedRun;
	await expect
		.poll(
			() => {
				finishedRun = lastRun();
				return finishedRun?.id;
			},
			{ timeout: 180000, intervals: [ 500, 1000 ] }
		)
		.toBe( runId );
	expect( finishedRun.status ).toBe( 'done' );
	expect( activeRun() ).toBeNull();
} );

test( 'the Queue page shows a run as one row, and the widget pauses it', async ( {
	page,
} ) => {
	const ids = importFixtures( 'photo.jpg', 'photo.webp' );
	await holdAdvance( page );
	await startRun( page, ids );

	// The Media Library shows the run's progress.
	await page.goto( '/wp-admin/upload.php' );
	const strip = page.getByRole( 'region', {
		name: 'Image optimization progress',
	} );
	await expect( strip ).toContainText( 'Bulk optimization' );
	await expect( strip ).toContainText( '0 of 2 images' );
	await expect(
		strip.getByRole( 'progressbar', {
			name: 'Images of the bulk run optimized',
		} )
	).toBeVisible();

	await page.goto( '/wp-admin/upload.php?page=open-optimizer-queue' );
	const runs = page.getByRole( 'table', {
		name: 'Active bulk optimization',
	} );
	await expect( runs.locator( 'tbody tr' ) ).toHaveCount( 1 );
	await expect( runs ).toContainText( '0 of 2' );
	await runs.getByRole( 'button', { name: 'Pause' } ).click();
	await expect( runs ).toContainText( 'Paused' );
	await runs.getByRole( 'button', { name: 'Resume' } ).click();
	await expect( runs ).toContainText( 'Running' );
	const queue = await new AxeBuilder( { page } )
		.include( '#open-optimizer-queue' )
		.analyze();
	expect( queue.violations ).toEqual( [] );

	// The widget's Pause covers the run too.
	await page
		.locator( '#wp-admin-bar-open-optimizer-queue' )
		.getByRole( 'button' )
		.click();
	await page
		.locator( '.open-optimizer-widget__panel' )
		.getByRole( 'button', { name: 'Pause my optimizations' } )
		.click();
	await expect
		.poll( () => activeRun().status, { intervals: [ 500, 1000 ] } )
		.toBe( 'paused' );
	await expect(
		page
			.locator( '.open-optimizer-widget__panel' )
			.getByRole( 'button', { name: 'Resume' } )
	).toBeVisible();
	wp(
		'eval',
		`OpenOptimizer\\Bulk\\BulkService::cancel( ${ activeRun().id } );`
	);
} );

test( 'cancelling a run keeps finished files and stops the rest', async ( {
	page,
} ) => {
	const ids = importFixtures( 'photo.jpg', 'photo.webp' );
	await holdAdvance( page );
	await recordSpeech( page );
	await startRun( page, ids );

	await page.getByRole( 'button', { name: 'Cancel…' } ).click();
	await page
		.getByRole( 'group', { name: 'Confirm cancelling' } )
		.getByRole( 'button', { name: 'Cancel optimization' } )
		.click();
	await expect( page.locator( '#open-optimizer-bulk' ) ).toContainText(
		'Cancelled'
	);
	// The run panel and its buttons are gone: focus moves to the last run.
	await expect(
		page.getByRole( 'heading', { name: 'Last bulk optimization' } )
	).toBeFocused();
	const run = lastRun();
	expect( run.status ).toBe( 'cancelled' );
	expect( activeRun() ).toBeNull();
	// Once, with its result.
	await expect
		.poll( () => spoken( page ) )
		.toEqual( [
			'Bulk optimization started.',
			'Bulk optimization cancelled after 0 images, 0 kB saved.',
		] );
	await expect( page.getByRole( 'button', { name: 'Start' } ) ).toBeVisible();
} );

test( 'a run waits for the settings to be confirmed', async ( { page } ) => {
	const confirm = ( on ) =>
		wp(
			'eval',
			`$s = get_option( 'open_optimizer_settings' ); $s['setup_complete'] = ${
				on ? 'true' : 'false'
			}; update_option( 'open_optimizer_settings', $s );`
		);
	confirm( false );
	try {
		await page.goto( BULK_PAGE );
		const card = page.getByRole( 'region', {
			name: 'Bulk image operations',
		} );
		await expect( card ).toContainText(
			'Confirm the plugin’s settings before a bulk run, so your images are optimized the way you want.'
		);
		await expect(
			card.getByRole( 'link', { name: 'Review settings' } )
		).toHaveAttribute(
			'href',
			/options-general\.php\?page=open-optimizer-setup$/
		);
		await expect(
			page.getByRole( 'button', { name: 'Start' } )
		).toHaveCount( 0 );
		await expect( page.getByRole( 'radio' ) ).toHaveCount( 0 );
		// The reminder at the top says the same.
		await expect(
			page.getByText(
				'will not optimize new uploads or start a bulk optimization until its settings are confirmed'
			)
		).toBeVisible();
	} finally {
		confirm( true );
	}
	await page.reload();
	await expect( page.getByRole( 'button', { name: 'Start' } ) ).toBeVisible();
} );

test( 'without a selection, the page says the whole library is optimized', async ( {
	page,
} ) => {
	const supported = Number(
		wp(
			'eval',
			'echo OpenOptimizer\\Bulk\\BulkRepository::supported_count();'
		)
	);
	await page.goto( BULK_PAGE );
	// Nothing to choose: a sentence, not a lone radio.
	await expect( page.getByRole( 'radio' ) ).toHaveCount( 0 );
	await expect(
		page.getByText(
			supported === 1
				? 'The 1 supported image in the Media Library will be optimized.'
				: `All ${ supported } supported images in the Media Library will be optimized.`
		)
	).toBeVisible();

	// With a selection, both choices.
	const [ id ] = importFixtures( 'photo.jpg' );
	await page.goto( `${ BULK_PAGE }&ids=${ id }` );
	await expect( page.getByRole( 'radio' ) ).toHaveCount( 2 );
	await expect(
		page.getByLabel( 'The 1 image selected in the Media Library' )
	).toBeChecked();
	await expect(
		page.getByLabel( `All supported images (${ supported + 1 })` )
	).not.toBeChecked();
} );

test( 'without originals, the page says what a run can’t do', async ( {
	page,
} ) => {
	const notice = page.getByText( /^“Keep originals” is off/ );
	const keep = ( on ) =>
		wp(
			'eval',
			`$s = get_option( 'open_optimizer_settings' ); $s['keep_originals'] = ${
				on ? 'true' : 'false'
			}; update_option( 'open_optimizer_settings', $s );`
		);
	await page.goto( BULK_PAGE );
	await expect( page.getByRole( 'button', { name: 'Start' } ) ).toBeVisible();
	await expect( notice ).toHaveCount( 0 );

	keep( false );
	try {
		await page.reload();
		await expect( notice ).toContainText(
			'Images it optimizes for the first time can’t be restored'
		);
	} finally {
		keep( true );
	}
} );

test( 'without lossy PNG, the page counts the files that get bigger', async ( {
	page,
} ) => {
	const help = page.getByText( /^PNG files already optimized with lossy/ );
	const lossy = page.getByRole( 'checkbox', {
		name: 'Use lossy PNG compression',
	} );
	const [ png, photo ] = importFixtures( 'graphic-alpha.png', 'photo.jpg' );
	const pngFiles = Number(
		wp(
			'eval',
			`$files = OpenOptimizer\\Media\\FileSet::for_attachment( ${ png } );
			foreach ( $files as $key => $file ) {
				OpenOptimizer\\Originals\\OriginalStore::keep( ${ png }, $file );
				OpenOptimizer\\Media\\State::record_file( ${ png }, $key, array(
					'source_bytes'    => $file['bytes'],
					'optimized_bytes' => $file['bytes'],
					'optimized_sha1'  => $file['fingerprint'],
					'settings_hash'   => 'h',
					'encoding'        => array( 'mime' => 'image/png', 'lossy' => true, 'quality' => 80 ),
				) );
			}
			echo count( $files );`
		)
	);

	await page.goto( `${ BULK_PAGE }&ids=${ png },${ photo }` );
	await expect( help ).toContainText( `Files: ${ pngFiles }, in images: 1.` );
	await expect( lossy ).toHaveAccessibleDescription( /makes them bigger/ );
	await lossy.check();
	await expect( help ).toHaveCount( 0 );

	// Nothing to say about a selection without such files.
	const loaded = page.waitForResponse( ( response ) =>
		decodeURIComponent( response.url() ).includes( '/bulk/lossy-png' )
	);
	await page.goto( `${ BULK_PAGE }&ids=${ photo }` );
	await loaded;
	await expect( lossy ).not.toBeChecked();
	await expect( help ).toHaveCount( 0 );
} );

test( 'in Safari’s engine, the page suggests another browser for bulk runs', async ( {
	page,
	browser,
	browserName,
	baseURL,
} ) => {
	const notice = ( p ) =>
		p.getByText( /^This browser optimizes images much more slowly/ );
	await page.goto( BULK_PAGE );
	await expect( page.getByRole( 'button', { name: 'Start' } ) ).toBeVisible();
	await expect( notice( page ) ).toHaveCount(
		browserName === 'webkit' ? 1 : 0
	);

	// Any browser presenting Safari's user agent gets it.
	const safari = await browser.newContext( {
		baseURL,
		storageState: 'tests/e2e/.auth/admin.json',
		userAgent:
			'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/27.2 Safari/605.1.15',
	} );
	try {
		const other = await safari.newPage();
		await other.goto( BULK_PAGE );
		await expect( notice( other ) ).toBeVisible();
		await expect( notice( other ) ).toContainText(
			'You can start it from one of those browsers instead.'
		);
	} finally {
		await safari.close();
	}
} );

test( 'Settings › Media explains new image sizes and links to Bulk Optimize', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/options-media.php' );
	const row = page.locator( 'tr.open-optimizer-image-sizes' );
	await expect( row.locator( 'th' ) ).toHaveText( 'Image optimization' );
	await expect( row ).toContainText(
		'Changing the dimensions of a size above applies only to new uploads.'
	);
	await expect(
		row.getByRole( 'link', { name: 'Settings › Image Optimizer' } )
	).toHaveAttribute( 'href', /page=open-optimizer-setup$/ );
	await row.getByRole( 'link', { name: 'Bulk Optimize' } ).click();
	await expect(
		page.getByRole( 'heading', {
			level: 1,
			name: 'Open Image Optimizer: Bulk Optimize',
		} )
	).toBeVisible();
} );

test( 'Media Library grid Bulk select sends chosen images to Bulk Optimize', async ( {
	page,
} ) => {
	const ids = importFixtures( 'photo.jpg', 'photo.webp' );
	await page.goto( '/wp-admin/upload.php?mode=grid' );
	await expect(
		page.locator( `.attachment[data-id="${ ids[ 0 ] }"]` )
	).toBeVisible();

	const optimize = page.locator( 'button.open-optimizer-grid-bulk' );
	await expect( optimize ).toBeHidden();

	await page.getByRole( 'button', { name: 'Bulk select' } ).click();
	await expect( optimize ).toBeVisible();
	await expect( optimize ).toHaveText( 'Optimize' );
	await expect( optimize ).toBeDisabled();

	await page.locator( `.attachment[data-id="${ ids[ 0 ] }"]` ).click();
	await page.locator( `.attachment[data-id="${ ids[ 1 ] }"]` ).click();
	await expect( optimize ).toBeEnabled();

	// Cancelling hides the button again and clears the selection.
	await page.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( optimize ).toBeHidden();

	// Re-entering Bulk select starts disabled, then navigates with selected IDs.
	await page.getByRole( 'button', { name: 'Bulk select' } ).click();
	await expect( optimize ).toBeVisible();
	await expect( optimize ).toBeDisabled();
	await page.locator( `.attachment[data-id="${ ids[ 0 ] }"]` ).click();
	await page.locator( `.attachment[data-id="${ ids[ 1 ] }"]` ).click();
	await expect( optimize ).toBeEnabled();
	await optimize.click();

	await expect( page ).toHaveURL( /page=open-optimizer-bulk/ );
	await expect(
		page.getByLabel( 'The 2 images selected in the Media Library' )
	).toBeChecked();
} );
