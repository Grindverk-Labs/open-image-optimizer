/**
 * The site-wide queue: automatic upload processing on both
 * pipelines, the runner on every admin page, one runner per browser,
 * resuming after navigation, and the admin bar widget.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';
import path from 'node:path';

import {
	cleanUpAfterAll,
	settingsDuringAll,
	sourceDownloads,
	uploadBlockEditor,
	uploadClassic,
} from './media-helpers.mjs';
import { adminId, authCookies, importMedia, wp, wpJson } from './wp.mjs';

test.describe.configure( { mode: 'serial', timeout: 5 * 60 * 1000 } );

cleanUpAfterAll();
settingsDuringAll( { automatic: true, setup_complete: true } );

const FIXTURES = path.resolve( import.meta.dirname, '../fixtures' );

/**
 * Imports a fixture with WP-CLI as the signed-in administrator (server
 * pipeline, so an upload job is queued for that user).
 *
 * @param {string} name Fixture name.
 * @return {number} Attachment ID.
 */
const importAsAdmin = ( name ) => importAs( adminId(), name );

/**
 * Imports a fixture with WP-CLI as a user.
 *
 * @param {number|string} user User ID; 0 for none (an unowned job).
 * @param {string}        name Fixture name.
 * @return {number} Attachment ID.
 */
const importAs = ( user, name ) =>
	importMedia( [ path.join( FIXTURES, name ) ], { user } )[ 0 ];

/**
 * Imports several fixtures in one WP-CLI call as a user.
 *
 * @param {number|string} user  User ID; 0 for none.
 * @param {string[]}      names Fixture names.
 * @return {number[]} Attachment IDs.
 */
const importManyAs = ( user, names ) =>
	importMedia(
		names.map( ( name ) => path.join( FIXTURES, name ) ),
		{ user }
	);

/**
 * The attachment's latest job and log outcome, and its files with versions.
 *
 * @param {number} id Attachment ID.
 * @return {Object} { job, outcome, files: [{ key, bytes, originalBytes }] }.
 */
const queueState = ( id ) =>
	wpJson( `
		global $wpdb;
		$job  = $wpdb->get_row( $wpdb->prepare( "SELECT j.* FROM {$wpdb->prefix}opimop_jobs j JOIN {$wpdb->prefix}opimop_job_items i ON i.job_id = j.id WHERE i.attachment_id = %d ORDER BY j.id DESC LIMIT 1", ${ id } ), ARRAY_A );
		$log  = OpenOptimizer\\Log\\Logger::for_attachment( ${ id } );
		echo wp_json_encode( array(
			'job'     => $job,
			'items'   => $job ? array_column( OpenOptimizer\\Queue\\JobRepository::items( (int) $job['id'] ), 'status' ) : array(),
			'outcome' => $log ? $log[0]['outcome'] : null,
			'files'   => array_values( array_map(
				fn( $f ) => array( 'key' => $f['key'], 'bytes' => $f['bytes'], 'originalBytes' => $f['original'] ? $f['original']['bytes'] : null ),
				OpenOptimizer\\Media\\FileSet::for_attachment( ${ id }, false )
			) ),
		) );
	` );

/**
 * Waits until the attachment's upload job is done and checks the files.
 *
 * @param {number} id Attachment ID.
 * @return {Object} Final queue state.
 */
async function expectAutoOptimized( id ) {
	let state;
	await expect
		.poll(
			() => {
				state = queueState( id );
				return state.outcome;
			},
			{ timeout: 180000, intervals: [ 500, 1000 ] }
		)
		.toBe( 'optimized' );
	expect( state.job.type ).toBe( 'upload' );
	expect( state.job.status ).toBe( 'done' );
	const main = state.files[ 0 ];
	expect( main.originalBytes ).not.toBeNull();
	expect( main.bytes ).toBeLessThan( main.originalBytes );
	return state;
}

const widget = ( page ) => page.locator( '#wp-admin-bar-open-optimizer-queue' );

test( 'classic upload is optimized without visiting the Media screen', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	await expectAutoOptimized( id );

	await expect( widget( page ) ).toBeVisible();
	const toggle = widget( page ).getByRole( 'button' );
	await expect( toggle ).toContainText( 'Optimizer: Idle' );
	await toggle.click();
	await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
	const panel = page.locator( '.open-optimizer-widget__panel' );
	await expect( panel ).toContainText( 'optimized, 0 skipped, 0 failed' );
	await expect( panel ).toContainText( 'megapixels per second' );
	// Idle queue: no Pause/Resume button or queue link in the panel.
	await expect( panel.getByRole( 'button' ) ).toHaveCount( 0 );
	await expect( panel.getByRole( 'link' ) ).toHaveCount( 0 );

	const axe = await new AxeBuilder( { page } )
		.include( '.open-optimizer-widget__panel' )
		.include( '.open-optimizer-widget__toggle' )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	await page.keyboard.press( 'Escape' );
	await expect( panel ).toHaveCount( 0 );
	await expect( toggle ).toBeFocused();
} );

test.describe( 'block editor pipeline (https)', () => {
	// The compatibility sites (bin/compat) are served over http only.
	test.skip( !! process.env.OO_COMPAT_SITE, 'Needs the https dev site.' );
	test.use( { baseURL: 'https://oio.local', ignoreHTTPSErrors: true } );

	test( 'an editor upload is queued at finalize and optimized', async ( {
		page,
	} ) => {
		const id = await uploadBlockEditor( page, 'photo.png', 'image/png' );
		const state = await expectAutoOptimized( id );
		expect( state.items.length ).toBeGreaterThan( 1 ); // Sizes included.
	} );

	test( 'a REST image edit wakes the runner and leaves the source attachment intact', async ( {
		page,
	} ) => {
		const sourceId = importAsAdmin( 'photo.jpg' );
		await page.goto( '/wp-admin/post-new.php' );
		const sourceBefore = await expectAutoOptimized( sourceId );
		await expect( widget( page ).getByRole( 'button' ) ).toContainText(
			'Optimizer: Idle'
		);

		const sourceUrl = wp(
			'eval',
			`echo wp_get_attachment_url( ${ sourceId } );`
		);
		const editedId = await page.evaluate(
			async ( { id, src } ) => {
				const res = await window.wp.apiFetch( {
					path: `/wp/v2/media/${ id }/edit`,
					method: 'POST',
					data: { src, rotation: 90 },
				} );
				return res.id;
			},
			{ id: sourceId, src: sourceUrl }
		);
		expect( editedId ).toBeGreaterThan( 0 );
		expect( editedId ).not.toBe( sourceId );

		// Wakes via apiFetch middleware without waiting for Heartbeat.
		const editedState = await expectAutoOptimized( editedId );
		expect( editedState.items.length ).toBeGreaterThan( 1 );
		// Source attachment's files and originals stay intact.
		expect( queueState( sourceId ).files ).toEqual( sourceBefore.files );
	} );
} );

test( 'work resumes on the next admin page', async ( { page } ) => {
	const ids = importManyAs( adminId(), [
		'photo.jpg',
		'graphic-alpha.png',
		'photo.jpg',
	] );
	const claims = [];
	page.on( 'request', ( r ) => {
		// Also ?rest_route=%2F... on sites without pretty permalinks.
		if ( decodeURIComponent( r.url() ).includes( 'queue/claim' ) ) {
			claims.push( r.url() );
		}
	} );
	await page.goto( '/wp-admin/index.php' );
	await expect( widget( page ) ).toBeVisible();
	// Counted in images, with a ring for the files.
	await expect( widget( page ) ).toContainText(
		/Optimizing: \d+ of \d+ images/
	);
	await expect(
		widget( page ).locator( '.open-optimizer-widget__ring' )
	).toBeVisible();
	// Leave once something is done but the queue isn't empty.
	const idList = ids.join( ',' );
	await expect
		.poll(
			() =>
				Number(
					wp(
						'eval',
						`global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}opimop_job_items WHERE attachment_id IN (${ idList }) AND status = 'done'" );`
					)
				),
			{ timeout: 120000, intervals: [ 500, 1000 ] }
		)
		.toBeGreaterThan( 0 );
	await page.goto( '/wp-admin/plugins.php' );
	for ( const id of ids ) {
		await expectAutoOptimized( id );
	}
	expect( claims.length ).toBeGreaterThan( 1 );
} );

test( 'only one tab runs the queue', async ( { context } ) => {
	const first = await context.newPage();
	const second = await context.newPage();
	const claimsBy = new Map( [
		[ first, 0 ],
		[ second, 0 ],
	] );
	for ( const p of [ first, second ] ) {
		p.on( 'request', ( r ) => {
			// Also ?rest_route=%2F... on sites without pretty permalinks.
			if ( decodeURIComponent( r.url() ).includes( 'queue/claim' ) ) {
				claimsBy.set( p, claimsBy.get( p ) + 1 );
			}
		} );
	}
	await first.goto( '/wp-admin/index.php' );
	await expect
		.poll( () => claimsBy.get( first ), { timeout: 20000 } )
		.toBeGreaterThan( 0 ); // The first tab leads (and found nothing).
	await second.goto( '/wp-admin/index.php' );
	await second.waitForFunction( () => window.openOptimizerRunner?.wake );
	const before = claimsBy.get( first );

	const id = importAsAdmin( 'photo.jpg' );
	// A wake-up in the second tab is passed to the leader.
	await second.evaluate( () => window.openOptimizerRunner.wake() );
	await expectAutoOptimized( id );
	expect( claimsBy.get( first ) ).toBeGreaterThan( before );
	expect( claimsBy.get( second ) ).toBe( 0 );
	// The other tab mirrors the leader's widget.
	await expect( widget( second ).getByRole( 'button' ) ).toContainText(
		'Optimizer: Idle'
	);
	await first.close();
	await second.close();
} );

test( 'opening another admin tab wakes an idle leader and keeps queued status visible', async ( {
	context,
} ) => {
	const first = await context.newPage();
	const second = await context.newPage();
	let secondClaims = 0;
	second.on( 'request', ( r ) => {
		if ( decodeURIComponent( r.url() ).includes( 'queue/claim' ) ) {
			secondClaims++;
		}
	} );
	let releaseClaim = () => {};
	try {
		// Tab 1 leads and finishes one image so its widget says "Optimizer: Idle".
		const id1 = importAsAdmin( 'photo.jpg' );
		await first.goto( '/wp-admin/index.php' );
		await expectAutoOptimized( id1 );
		await expect( widget( first ).getByRole( 'button' ) ).toContainText(
			'Optimizer: Idle'
		);

		// Hold Tab 1's next claim so we can verify Tab 2 wakes it automatically
		// and does not overwrite its fresh server count with Tab 1's stale idle snapshot.
		let markClaimed;
		const claimArrived = new Promise( ( resolve ) => {
			markClaimed = resolve;
		} );
		let holding = true;
		const held = new Promise( ( resolve ) => {
			releaseClaim = resolve;
		} );
		await first.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes( '/queue/claim' ),
			async ( route ) => {
				if ( holding ) {
					holding = false;
					markClaimed();
					await held;
				}
				await route.continue();
			}
		);

		// A new upload arrives outside core's browser uploaders (e.g. another plugin / WP-CLI).
		const id2 = importAsAdmin( 'photo.jpg' );

		// Opening Media Library in Tab 2 wakes Tab 1 without any manual wake() call.
		await second.goto( '/wp-admin/upload.php' );
		await claimArrived;
		await expect( widget( second ).getByRole( 'button' ) ).toContainText(
			'Optimizing'
		);

		releaseClaim();
		await expectAutoOptimized( id2 );
		expect( secondClaims ).toBe( 0 );
		await expect( widget( second ).getByRole( 'button' ) ).toContainText(
			'Optimizer: Idle'
		);
	} finally {
		releaseClaim();
		await first.close();
		await second.close();
	}
} );

test( 'paused work waits until it is resumed from the widget', async ( {
	page,
} ) => {
	const id = importAsAdmin( 'photo.jpg' );
	const job = queueState( id ).job.id;
	wp( 'eval', `OpenOptimizer\\Queue\\JobService::pause( ${ job } );` );

	await page.goto( '/wp-admin/index.php' );
	const toggle = widget( page ).getByRole( 'button' );
	await expect( toggle ).toContainText( 'Optimization paused' );
	await page.waitForTimeout( 3000 );
	expect( queueState( id ).items ).not.toContain( 'done' );

	await toggle.click();
	const panel = page.locator( '.open-optimizer-widget__panel' );
	// Only Resume shows while paused (no Pause button alongside it).
	await expect( panel.getByRole( 'button' ) ).toHaveCount( 1 );
	await panel.getByRole( 'button', { name: 'Resume' } ).click();
	await expectAutoOptimized( id );
} );

test( 'pausing from the widget also pauses unowned jobs for an administrator', async ( {
	page,
} ) => {
	// Hold claims, so the runner can't finish the job before the click.
	await page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes( '/queue/claim' ),
		() => {}
	);
	const id = importAs( 0, 'photo.jpg' );
	const job = queueState( id ).job;
	expect( Number( job.owner_id ) ).toBe( 0 );

	// The runner has started and is waiting on its first claim: the widget
	// still shows the queued work.
	const claimed = page.waitForRequest( ( r ) =>
		decodeURIComponent( r.url() ).includes( '/queue/claim' )
	);
	await page.goto( '/wp-admin/index.php' );
	await claimed;
	await expect( widget( page ) ).toContainText(
		/Optimizing: \d+ of \d+ images?/
	);
	await widget( page ).getByRole( 'button' ).click();
	await page
		.locator( '.open-optimizer-widget__panel' )
		.getByRole( 'button', { name: 'Pause my optimizations' } )
		.click();
	await expect
		.poll( () => queueState( id ).job.status, {
			timeout: 10000,
			intervals: [ 500, 1000 ],
		} )
		.toBe( 'paused' );
	wp( 'eval', `OpenOptimizer\\Queue\\JobService::cancel( ${ job.id } );` );
} );

const QUEUE_PAGE = '/wp-admin/upload.php?page=open-optimizer-queue';

/**
 * The Queue page row of an attachment's job.
 *
 * @param {import('@playwright/test').Locator} table
 * @param {number}                             id    Attachment ID.
 * @return {import('@playwright/test').Locator} Row.
 */
const rowFor = ( table, id ) =>
	table.locator( 'tr', {
		has: table.page().locator( `a[href*="post=${ id }&"]` ),
	} );

test( 'pause, resume and cancel from the Queue page', async ( { page } ) => {
	const [ resumed, cancelled ] = importManyAs( adminId(), [
		'photo.jpg',
		'graphic-alpha.png',
	] );
	wp(
		'eval',
		`foreach ( array( ${ resumed }, ${ cancelled } ) as $id ) {
			$job = OpenOptimizer\\Queue\\JobRepository::active_job_for( $id );
			if ( $job ) { OpenOptimizer\\Queue\\JobService::pause( $job['id'] ); }
		}`
	);

	await page.goto( QUEUE_PAGE );
	// How the browser runs the queue comes first, before this browser's card.
	await expect(
		page.locator( '.open-optimizer-queue > :first-child' )
	).toContainText( 'not by the server' );
	await expect(
		page.getByRole( 'region', { name: 'Optimizing in this browser' } )
	).toContainText( 'One admin tab in this browser does the work' );
	const active = page.getByRole( 'table', {
		name: 'Active optimization jobs',
	} );
	await expect( rowFor( active, resumed ) ).toContainText( 'Paused' );
	await expect( rowFor( active, cancelled ) ).toContainText( 'Paused' );

	const axe = await new AxeBuilder( { page } )
		.include( '.open-optimizer-queue' )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	await rowFor( active, resumed )
		.getByRole( 'button', { name: /^Resume:/ } )
		.click();
	await expectAutoOptimized( resumed );
	expect( queueState( cancelled ).job.status ).toBe( 'paused' );
	// This tab's counts, without a "session" to define.
	await expect(
		page
			.getByRole( 'region', { name: 'Optimizing in this browser' } )
			.locator( 'dt', { hasText: /^Files$/ } )
	).toBeVisible();

	await rowFor( active, cancelled )
		.getByRole( 'button', { name: /^Cancel:/ } )
		.click();
	const finished = page.getByRole( 'table', {
		name: 'Optimization jobs finished in the last 24 hours',
	} );
	await expect( rowFor( finished, cancelled ) ).toContainText( 'Cancelled' );
	await expect( rowFor( finished, resumed ) ).toContainText( 'Done' );
	expect( queueState( cancelled ).outcome ).toBe( 'cancelled' );
} );

test( 'cancel all my jobs asks first, naming how many', async ( { page } ) => {
	// Cancelling reaches every job of the dev site's administrator, so the
	// request is answered by a stub; the server side is in PHPUnit.
	let sent = 0;
	await page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes(
				'/open-optimizer/v1/queue/cancel'
			),
		( route ) => {
			sent++;
			// The first answer: some jobs were busy.
			if ( sent === 1 ) {
				return route.fulfill( {
					status: 503,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'open_optimizer_cancel_incomplete',
						message:
							'Some of your jobs were busy and were not cancelled. Try again.',
						data: { status: 503 },
					} ),
				} );
			}
			return route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( {
					changed: 0,
					claimable: 0,
					active: 0,
					paused: 0,
					bulkWaiting: 0,
					mine: { jobs: 0, run: false },
				} ),
			} );
		}
	);
	const id = importAsAdmin( 'photo.jpg' );
	const job = queueState( id ).job.id;
	wp( 'eval', `OpenOptimizer\\Queue\\JobService::pause( ${ job } );` );
	try {
		await page.goto( QUEUE_PAGE );
		const ask = page.getByRole( 'button', {
			name: 'Cancel all my jobs…',
		} );
		await ask.click();
		await expect(
			page.getByRole( 'group', { name: 'Confirm cancelling' } )
		).toHaveAccessibleDescription(
			/^Cancel your \d+ unfinished jobs?\? Files already optimized stay optimized\.$/
		);
		const keep = page.getByRole( 'button', { name: 'Keep them' } );
		await expect( keep ).toBeFocused();
		await keep.click();
		await expect( ask ).toBeFocused();
		expect( sent ).toBe( 0 );

		const confirm = page.getByRole( 'button', {
			name: 'Cancel all my jobs',
			exact: true,
		} );
		await ask.click();
		await confirm.click();
		await expect( page.locator( '.open-optimizer-queue' ) ).toContainText(
			'Some of your jobs were busy and were not cancelled.'
		);
		await expect( ask ).toBeVisible();
		expect( sent ).toBe( 1 );

		await ask.click();
		await confirm.click();
		await expect( page.locator( '#a11y-speak-polite' ) ).toContainText(
			'Your jobs were cancelled.'
		);
		expect( sent ).toBe( 2 );
	} finally {
		wp( 'eval', `OpenOptimizer\\Queue\\JobService::cancel( ${ job } );` );
	}
} );

test( 'moving the takeover confirmation to another row moves focus with it', async ( {
	page,
} ) => {
	const login = `ooauthor${ Date.now() }`; // Multisite allows a-z and 0-9 only.
	const author = Number(
		wp(
			'user',
			'create',
			login,
			`${ login }@example.com`,
			'--role=author',
			'--porcelain'
		)
	);
	try {
		// Two queued jobs nobody runs: the author's browser never opens.
		const ids = importManyAs( author, [
			'photo.jpg',
			'graphic-alpha.png',
		] );
		await page.goto( QUEUE_PAGE );
		const table = page.getByRole( 'table', {
			name: 'Active optimization jobs',
		} );
		const rows = ids.map( ( id ) => rowFor( table, id ) );
		await expect( rows[ 1 ] ).toBeVisible();
		const order = await Promise.all(
			rows.map( ( row ) => row.evaluate( ( el ) => el.rowIndex ) )
		);
		const [ upper, lower ] =
			order[ 0 ] < order[ 1 ] ? rows : [ rows[ 1 ], rows[ 0 ] ];
		const ask = ( row ) =>
			row.getByRole( 'button', { name: /^Take over…/ } );
		const keep = ( row ) => row.getByRole( 'button', { name: 'Keep it' } );

		// Both directions: the closing row comes after, then before, the opening one.
		await ask( upper ).click();
		await expect( keep( upper ) ).toBeFocused();
		await ask( lower ).click();
		await expect( keep( lower ) ).toBeFocused();
		await expect( keep( upper ) ).toHaveCount( 0 );
		await ask( upper ).click();
		await expect( keep( upper ) ).toBeFocused();

		await page.keyboard.press( 'Enter' );
		await expect( ask( upper ) ).toBeFocused();
	} finally {
		wp( 'user', 'delete', String( author ), '--yes' );
	}
} );

test( 'an administrator takes over an author’s running job', async ( {
	page,
	browser,
} ) => {
	const login = `ooauthor${ Date.now() }`; // Multisite allows a-z and 0-9 only.
	const author = Number(
		wp(
			'user',
			'create',
			login,
			`${ login }@example.com`,
			'--role=author',
			'--porcelain'
		)
	);
	const context = await browser.newContext( {
		storageState: { cookies: authCookies( author ), origins: [] },
	} );
	let resume;
	const taken = new Promise( ( resolve ) => {
		resume = resolve;
	} );
	try {
		const id = importAs( author, 'photo.jpg' );
		const authorJob = queueState( id ).job;
		expect( Number( authorJob.owner_id ) ).toBe( author );

		// The author's browser starts the job, then stalls until it is taken over.
		const authorPage = await context.newPage();
		await authorPage.route( sourceDownloads, async ( route ) => {
			await taken;
			await route.continue().catch( () => {} );
		} );
		await authorPage.goto( '/wp-admin/index.php' );
		const leased = () =>
			Number(
				wp(
					'eval',
					`global $wpdb; echo (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}opimop_job_items WHERE job_id = %d AND lease_token <> '' AND lease_expires >= %s", ${ authorJob.id }, gmdate( 'Y-m-d H:i:s' ) ) );`
				)
			);
		await expect
			.poll( leased, { timeout: 30000, intervals: [ 500, 1000 ] } )
			.toBeGreaterThan( 0 );

		await page.goto( QUEUE_PAGE );
		const row = rowFor(
			page.getByRole( 'table', { name: 'Active optimization jobs' } ),
			id
		);
		await expect( row ).toContainText( 'being optimized now' );
		await row.getByRole( 'button', { name: /^Take over…/ } ).click();
		await expect( row ).toContainText( 'browser is working on this job' );
		await row.getByRole( 'button', { name: /^Take over:/ } ).click();
		await expect
			.poll( () => Number( queueState( id ).job.owner_id ) )
			.toBe( Number( adminId() ) );
		resume();

		const state = await expectAutoOptimized( id );
		expect( Number( state.job.owner_id ) ).toBe( Number( adminId() ) );
		expect( Number( state.job.taken_over_from ) ).toBe( author );
		const log = wpJson(
			`echo wp_json_encode( OpenOptimizer\\Log\\Logger::for_attachment( ${ id } )[0] );`
		);
		expect( Number( log.taken_over_from ) ).toBe( author );
	} finally {
		resume();
		await context.close();
		wp( 'user', 'delete', String( author ), '--yes' );
	}
} );

test( 'narrow screens show the admin bar widget as a 46x46 icon button and repeat status in the panel', async ( {
	browser,
	baseURL,
} ) => {
	const id = importAsAdmin( 'photo.jpg' );
	const job = queueState( id ).job.id;
	wp( 'eval', `OpenOptimizer\\Queue\\JobService::pause( ${ job } );` );
	const mobile = await browser.newContext( {
		baseURL,
		storageState: 'tests/e2e/.auth/admin.json',
		viewport: { width: 390, height: 844 },
	} );
	try {
		const page = await mobile.newPage();
		await page.goto( '/wp-admin/index.php' );

		const toggle = widget( page ).getByRole( 'button', {
			name: 'Optimization paused',
		} );
		await expect( toggle ).toBeVisible();
		await expect(
			toggle.locator( '.open-optimizer-widget__icon' )
		).toBeVisible();
		// Guard against #wpadminbar * { width: auto; height: auto } collapsing SVG shapes.
		const pathBoxes = await toggle
			.locator( '.open-optimizer-widget__icon path' )
			.evaluateAll( ( els ) =>
				els.map( ( el ) => {
					const r = el.getBoundingClientRect();
					return { w: r.width, h: r.height };
				} )
			);
		expect( pathBoxes ).toHaveLength( 5 );
		for ( const shape of pathBoxes ) {
			expect( shape.w ).toBeGreaterThan( 1 );
			expect( shape.h ).toBeGreaterThan( 1 );
		}

		const box = await toggle.boundingBox();
		expect( box.width ).toBeGreaterThanOrEqual( 44 );
		expect( box.height ).toBeGreaterThanOrEqual( 44 );

		// Core hides .ab-label visually below 782px while keeping the accessible name.
		const labelBox = await toggle.locator( '.ab-label' ).boundingBox();
		expect( labelBox.width ).toBeLessThanOrEqual( 2 );

		await toggle.click();
		const panel = page.locator( '.open-optimizer-widget__panel' );
		await expect(
			panel.locator( '.open-optimizer-widget__status' )
		).toBeVisible();
		await expect(
			panel.locator( '.open-optimizer-widget__status' )
		).toHaveText( 'Optimization paused' );

		const axe = await new AxeBuilder( { page } )
			.include( '.open-optimizer-widget__toggle' )
			.include( '.open-optimizer-widget__panel' )
			.analyze();
		expect( axe.violations ).toEqual( [] );
	} finally {
		await mobile.close();
		wp( 'eval', `OpenOptimizer\\Queue\\JobService::cancel( ${ job } );` );
	}
} );
