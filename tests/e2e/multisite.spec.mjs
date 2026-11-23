/**
 * Multisite (stage 7): each site has its own settings, queue, log and
 * copies, and the network admin has no runner. Runs only against a network,
 * such as the bin/compat multisite with its site at /second/.
 */
import { expect, test } from './test.mjs';
import path from 'node:path';

import { wp } from './wp.mjs';

const multisite = ( () => {
	try {
		return wp( 'eval', 'echo is_multisite() ? 1 : 0;' ) === '1';
	} catch {
		return false;
	}
} )();

test.skip( ! multisite, 'Needs a multisite network.' );
test.describe.configure( { mode: 'serial', timeout: 5 * 60 * 1000 } );

const FIXTURES = path.resolve( import.meta.dirname, '../fixtures' );
const SECOND_PATH = '/second/';
const SETUP = 'wp-admin/options-general.php?page=open-optimizer-setup';

/** @return {string} The second site's URL. */
const secondUrl = () =>
	wp( 'site', 'list', '--field=url' )
		.split( '\n' )
		.find( ( url ) => url.endsWith( SECOND_PATH ) );

/**
 * Runs a wp-cli command on the second site.
 *
 * @param {...string} args wp-cli arguments.
 * @return {string} Trimmed stdout.
 */
const onSecond = ( ...args ) => wp( `--url=${ secondUrl() }`, ...args );

/**
 * Reads a site's stored settings.
 *
 * @param {(...args: string[]) => string} run wp-cli runner for the site.
 * @return {Object|null} Settings, or null when none are stored.
 */
const settingsOf = ( run ) =>
	JSON.parse(
		run(
			'eval',
			"echo wp_json_encode( get_option( 'open_optimizer_settings', null ) );"
		)
	);

/**
 * Number of log records on a site.
 *
 * @param {(...args: string[]) => string} run wp-cli runner for the site.
 * @return {number} Records.
 */
const logCount = ( run ) =>
	Number(
		run(
			'eval',
			'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}oo_log" );'
		)
	);

let saved = {};
const created = [];

test.beforeAll( () => {
	if ( ! multisite ) {
		return;
	}
	saved = { main: settingsOf( wp ), second: settingsOf( onSecond ) };
	onSecond(
		'option',
		'update',
		'open_optimizer_settings',
		JSON.stringify( { automatic: true, setup_complete: true } ),
		'--format=json'
	);
} );

test.afterAll( () => {
	if ( ! multisite ) {
		return;
	}
	if ( created.length ) {
		onSecond( 'post', 'delete', ...created.map( String ), '--force' );
	}
	for ( const [ site, run ] of [
		[ 'main', wp ],
		[ 'second', onSecond ],
	] ) {
		if ( saved[ site ] ) {
			run(
				'option',
				'update',
				'open_optimizer_settings',
				JSON.stringify( saved[ site ] ),
				'--format=json'
			);
		} else {
			run( 'option', 'delete', 'open_optimizer_settings' );
		}
	}
} );

test( 'each site keeps its own settings', async ( { page } ) => {
	const mainJpeg = settingsOf( wp )?.quality?.jpeg ?? 82;
	await page.goto( `${ SECOND_PATH }${ SETUP }` );
	const jpeg = page.getByRole( 'spinbutton', { name: 'JPEG quality' } );
	await jpeg.fill( mainJpeg === 70 ? '71' : '70' );
	await page.getByRole( 'button', { name: 'Save settings' } ).click();
	await expect(
		page
			.locator( '.notice-success' )
			.filter( { hasText: 'Settings saved.' } )
	).toBeVisible();

	expect( settingsOf( onSecond ).quality.jpeg ).toBe(
		mainJpeg === 70 ? 71 : 70
	);
	expect( settingsOf( wp )?.quality?.jpeg ?? 82 ).toBe( mainJpeg );
} );

test( "a site's upload is optimized and logged on that site only", async ( {
	page,
} ) => {
	const mainRecords = logCount( wp );
	const admin = onSecond(
		'eval',
		"echo get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;"
	);
	const id = Number(
		onSecond(
			'media',
			'import',
			path.join( FIXTURES, 'photo.jpg' ),
			`--user=${ admin }`,
			'--porcelain'
		)
	);
	created.push( id );

	await page.goto( `${ SECOND_PATH }wp-admin/index.php` );
	await expect
		.poll(
			() =>
				onSecond(
					'eval',
					`$log = OpenOptimizer\\Log\\Logger::for_attachment( ${ id } ); echo $log ? $log[0]['outcome'] : '';`
				),
			{ timeout: 180000 }
		)
		.toBe( 'optimized' );

	expect( logCount( wp ), 'Nothing is logged on the main site.' ).toBe(
		mainRecords
	);
	// The site's own copies, in its own uploads.
	expect(
		onSecond(
			'eval',
			'echo OpenOptimizer\\Originals\\OriginalStore::dir();'
		)
	).toContain( '/uploads/sites/' );
} );

test( 'the network admin has no runner', async ( { page } ) => {
	await page.goto( '/wp-admin/network/' );
	await expect( page.locator( '#wpadminbar' ) ).toBeVisible();
	await expect(
		page.locator( '#wp-admin-bar-open-optimizer-queue' )
	).toHaveCount( 0 );
} );

test( 'the network Plugins screen has no Settings link', async ( { page } ) => {
	// There is no network settings page; each site has its own.
	await page.goto( '/wp-admin/network/plugins.php' );
	const row = page.locator(
		'tr[data-plugin="open-optimizer/open-optimizer.php"]'
	);
	await expect( row.locator( '.row-actions > span' ).first() ).toBeVisible();
	await expect( row.locator( '.row-actions .settings' ) ).toHaveCount( 0 );
	await expect( row.getByRole( 'link', { name: 'Settings' } ) ).toHaveCount(
		0
	);
} );
