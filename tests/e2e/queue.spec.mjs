/**
 * The site-wide queue (stage 4): automatic upload processing on both
 * pipelines, the runner on every admin page, one runner per browser,
 * resuming after navigation, and the admin bar widget.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import path from 'node:path';

import {
	cleanUpAfterAll,
	settingsDuringAll,
	uploadBlockEditor,
	uploadClassic,
} from './media-helpers.mjs';
import { wp, wpJson } from './wp.mjs';

test.describe.configure( { mode: 'serial', timeout: 5 * 60 * 1000 } );

cleanUpAfterAll();
settingsDuringAll( { automatic: true, setup_complete: true } );

const FIXTURES = path.resolve( import.meta.dirname, '../fixtures' );
const ADMIN = () =>
	wp(
		'eval',
		"echo get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;"
	);

/**
 * Imports a fixture with WP-CLI as the signed-in administrator (server
 * pipeline, so an upload job is queued for that user).
 *
 * @param {string} name Fixture name.
 * @return {number} Attachment ID.
 */
const importAsAdmin = ( name ) =>
	Number(
		wp(
			'media',
			'import',
			path.join( FIXTURES, name ),
			`--user=${ ADMIN() }`,
			'--porcelain'
		)
	);

/**
 * The attachment's latest job and log outcome, and its files with backups.
 *
 * @param {number} id Attachment ID.
 * @return {Object} { job, outcome, files: [{ key, bytes, backupBytes }] }.
 */
const queueState = ( id ) =>
	wpJson( `
		global $wpdb;
		$job  = $wpdb->get_row( $wpdb->prepare( "SELECT j.* FROM {$wpdb->prefix}oo_jobs j JOIN {$wpdb->prefix}oo_job_items i ON i.job_id = j.id WHERE i.attachment_id = %d ORDER BY j.id DESC LIMIT 1", ${ id } ), ARRAY_A );
		$log  = OpenOptimizer\\Log\\Logger::for_attachment( ${ id } );
		echo wp_json_encode( array(
			'job'     => $job,
			'items'   => $job ? array_column( OpenOptimizer\\Queue\\JobRepository::items( (int) $job['id'] ), 'status' ) : array(),
			'outcome' => $log ? $log[0]['outcome'] : null,
			'files'   => array_values( array_map(
				fn( $f ) => array( 'key' => $f['key'], 'bytes' => $f['bytes'], 'backupBytes' => $f['backup'] ? $f['backup']['bytes'] : null ),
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
	await expect
		.poll( () => queueState( id ).outcome, { timeout: 180000 } )
		.toBe( 'optimized' );
	const state = queueState( id );
	expect( state.job.type ).toBe( 'upload' );
	expect( state.job.status ).toBe( 'done' );
	const main = state.files[ 0 ];
	expect( main.backupBytes ).not.toBeNull();
	expect( main.bytes ).toBeLessThan( main.backupBytes );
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
	await expect( toggle ).toContainText( 'Optimization done' );
	await toggle.click();
	await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
	const panel = page.locator( '.open-optimizer-widget__panel' );
	await expect( panel ).toContainText( 'optimized, 0 skipped, 0 failed' );
	await expect( panel ).toContainText( 'megapixels per second' );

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
	test.use( { baseURL: 'https://oio.local', ignoreHTTPSErrors: true } );

	test( 'an editor upload is queued at finalize and optimized', async ( {
		page,
	} ) => {
		const id = await uploadBlockEditor( page, 'photo.png', 'image/png' );
		const state = await expectAutoOptimized( id );
		expect( state.items.length ).toBeGreaterThan( 1 ); // Sizes included.
	} );
} );

test( 'work resumes on the next admin page', async ( { page } ) => {
	const ids = [ 'photo.jpg', 'photo.png', 'photo.jpg' ].map( importAsAdmin );
	const claims = [];
	page.on( 'request', ( r ) => {
		if ( r.url().includes( 'queue/claim' ) ) {
			claims.push( r.url() );
		}
	} );
	await page.goto( '/wp-admin/index.php' );
	await expect( widget( page ) ).toBeVisible();
	// Leave once something is done but the queue isn't empty.
	await expect
		.poll(
			() =>
				ids
					.map( queueState )
					.flatMap( ( s ) => s.items )
					.filter( ( s ) => s === 'done' ).length,
			{ timeout: 120000, intervals: [ 250 ] }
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
			if ( r.url().includes( 'queue/claim' ) ) {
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
		'Optimization done'
	);
	await first.close();
	await second.close();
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
	await page
		.locator( '.open-optimizer-widget__panel' )
		.getByRole( 'button', { name: 'Resume' } )
		.click();
	await expectAutoOptimized( id );
} );
