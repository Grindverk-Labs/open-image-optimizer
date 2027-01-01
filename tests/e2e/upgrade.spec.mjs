/**
 * Updating from a released zip (notes/upgrades.md). The site is filled by
 * the old release itself: its runner optimizes real uploads in this browser,
 * with originals and WebP versions. Then this checkout takes over, as an
 * update would, and the test checks that the data was carried over, that
 * nothing would be optimized again, that a page left open from before the
 * update no longer works on images, and that every original can still be put
 * back byte for byte. It rebuilds the site before and after, so it can
 * run before or after the other specs.
 *
 * Only on a throwaway compat site, with the zip to start from:
 *   OO_UPGRADE_FROM=dist/open-optimizer-0.9.9.zip bin/compat test <dir> oldest upgrade.spec
 */
import { execFileSync } from 'node:child_process';
import path from 'node:path';

import { expect } from '@playwright/test';

import { test } from './test.mjs';
import {
	WP_PATH,
	adminId,
	authCookies,
	importMedia,
	saveAdminSession,
	wp,
	wpJson,
} from './wp.mjs';

const ZIP = process.env.OO_UPGRADE_FROM;
const SITE = process.env.OO_COMPAT_SITE;
const ROOT = path.resolve( import.meta.dirname, '../..' );

const RUNS = Boolean( ZIP && SITE );

test.skip( ! RUNS, 'Set OO_UPGRADE_FROM and run on a compat site.' );

/**
 * Runs bin/compat on this site.
 *
 * @param {string}    command upgrade, link or reset.
 * @param {...string} args    Its arguments after <dir> <site>.
 */
function compat( command, ...args ) {
	execFileSync(
		path.join( ROOT, 'bin/compat' ),
		[ command, path.dirname( WP_PATH ), SITE, ...args ],
		{ stdio: 'pipe' }
	);
}

// What restoring needs, read straight from the database so it means the
// same under both releases.
const RECORDS = ( ids ) => `
	$out = array();
	foreach ( array( ${ ids.join( ',' ) } ) as $id ) {
		$out[ $id ] = array(
			'state'     => get_post_meta( $id, '_open_optimizer', true ),
			'originals' => get_post_meta( $id, '_open_optimizer_originals', true ),
		);
	}
	echo wp_json_encode( $out );`;

const activeJobs = ( table ) =>
	`global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}${ table } WHERE status IN ( 'held', 'queued', 'running', 'paused' )" );`;

const logRowCount = ( table ) =>
	`global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}${ table }" );`;

const oldTableExists = `global $wpdb; echo $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'oo_jobs' ) ) ) ? 'yes' : 'no';`;

// Read raw: Settings::stored() drops unknown keys on the way.
const HAS_METADATA = `echo array_key_exists( 'metadata', (array) get_option( 'open_optimizer_settings', array() ) ) ? 'yes' : 'no';`;

test.afterAll( () => {
	// Playwright skips this hook along with the test. The check keeps it off
	// every site but a compat one even if that changes.
	if ( ! RUNS ) {
		return;
	}
	// Whatever happened, the other specs get a new site with this checkout.
	compat( 'reset' );
	saveAdminSession();
} );

test( 'an update keeps every image restorable and optimized once', async ( {
	page,
} ) => {
	test.setTimeout( 5 * 60 * 1000 );
	compat( 'upgrade', path.resolve( ROOT, ZIP ) );
	// The site is new: the session from before it is gone.
	await page.context().addCookies( authCookies( adminId() ) );

	// The old release: settings confirmed, WebP versions on.
	wp(
		'eval',
		"OpenOptimizer\\Settings\\Settings::update( array( 'setup_complete' => true, 'automatic' => true, 'keep_originals' => true, 'formats' => array( 'webp' => true ) ) );"
	);
	const ids = importMedia(
		[ 'photo.jpg', 'graphic-alpha.png' ].map( ( name ) =>
			path.join( ROOT, 'tests/fixtures', name )
		),
		{ user: adminId() }
	);
	const beforeJobsTable =
		wp( 'eval', oldTableExists ) === 'yes' ? 'oo_jobs' : 'opimop_jobs';
	const beforeLogTable =
		beforeJobsTable === 'oo_jobs' ? 'oo_log' : 'opimop_log';
	await page.goto( '/wp-admin/' );
	await expect
		.poll( () => Number( wp( 'eval', activeJobs( beforeJobsTable ) ) ), {
			timeout: 180000,
		} )
		.toBe( 0 );

	const before = wpJson( RECORDS( ids ) );
	const logRows = Number( wp( 'eval', logRowCount( beforeLogTable ) ) );
	expect(
		wp( 'eval', HAS_METADATA ),
		'The old release saves metadata settings.'
	).toBe( 'yes' );
	for ( const id of ids ) {
		expect(
			Object.keys( before[ id ].originals ).length,
			'The old release kept originals.'
		).toBeGreaterThan( 0 );
	}

	// The old release's page stays open: it runs the queue, and its worker
	// has loaded the old code.
	const oldPage = page;
	const answers = [];
	oldPage.on( 'response', ( response ) => {
		const url = decodeURIComponent( response.url() );
		if ( url.includes( '/open-optimizer/v1/' ) ) {
			answers.push(
				`${ response.status() } ${ url.split( '/v1' )[ 1 ] }`
			);
		}
	} );
	page = await oldPage.context().newPage();

	// The update: this checkout runs from now on.
	compat( 'link' );
	// Admin pages run the steps; one that finds another request running
	// them goes on without waiting, so the update may finish on a later one.
	const schema = () =>
		wpJson(
			'echo wp_json_encode( array( OpenOptimizer\\Install\\Migrations::stored(), OpenOptimizer\\Install\\Installer::SCHEMA_VERSION, OpenOptimizer\\Install\\Migrations::paused() ) );'
		);
	await expect
		.poll(
			async () => {
				await page.goto( '/wp-admin/upload.php' );
				const [ stored, current ] = schema();
				return stored === current;
			},
			{ timeout: 30000 }
		)
		.toBe( true );
	expect( schema()[ 2 ], 'Not paused.' ).toBe( false );
	expect( wp( 'eval', oldTableExists ), 'Old oo_ tables were renamed.' ).toBe(
		'no'
	);
	expect( Number( wp( 'eval', logRowCount( 'opimop_log' ) ) ) ).toBe(
		logRows
	);

	// Restoring and the originals manifest are unchanged by the update, and
	// the WebP versions' records carry over (named `copies` before schema 11),
	// each with the hash of its settings (schema 12), checked below.
	const after = wpJson( RECORDS( ids ) );
	const versionsOf = ( state ) => state.versions ?? state.copies ?? {};
	const withoutHash = ( versions ) =>
		JSON.parse(
			JSON.stringify( versions, ( key, value ) =>
				'settings_hash' === key ? undefined : value
			)
		);
	expect(
		ids.some(
			( id ) => Object.keys( versionsOf( before[ id ].state ) ).length
		),
		'The old release made WebP versions.'
	).toBe( true );
	for ( const id of ids ) {
		expect( after[ id ].originals ).toEqual( before[ id ].originals );
		expect( Object.keys( after[ id ].state.files ) ).toEqual(
			Object.keys( before[ id ].state.files )
		);
		expect( withoutHash( after[ id ].state.versions ?? {} ) ).toEqual(
			withoutHash( versionsOf( before[ id ].state ) )
		);
		expect( after[ id ].state ).not.toHaveProperty( 'copies' );
	}

	expect(
		wp( 'eval', HAS_METADATA ),
		'Saved settings have no metadata.'
	).toBe( 'no' );

	// Files optimized with the current settings stay as they are, and so do
	// their versions: a bulk run would leave them alone.
	const stale = wpJson( `
		$options = OpenOptimizer\\Queue\\JobService::worker_options();
		$stale   = array();
		foreach ( array( ${ ids.join( ',' ) } ) as $id ) {
			$state = OpenOptimizer\\Media\\State::get( $id );
			foreach ( $state['versions'] as $key => $formats ) {
				$mime = wp_check_filetype( $key )['type'];
				if ( ( $formats['webp']['settings_hash'] ?? '' ) !== OpenOptimizer\\Queue\\JobService::settings_hash( $options, $mime, 'webp' ) ) {
					$stale[] = $key . '.webp';
				}
			}
			foreach ( $state['files'] as $key => $file ) {
				$mime = wp_check_filetype( $key )['type'];
				if ( ( $file['settings_hash'] ?? '' ) !== OpenOptimizer\\Queue\\JobService::settings_hash( $options, $mime ) ) {
					$stale[] = $key;
				}
			}
		}
		echo wp_json_encode( $stale );` );
	expect( stale ).toEqual( [] );

	// A new image, with the old page still open: that page is refused, and
	// the new page optimizes it, WebP versions included.
	const [ added ] = importMedia(
		[ path.join( ROOT, 'tests/fixtures/photo.jpg' ) ],
		{ user: adminId() }
	);
	answers.length = 0;
	await oldPage.evaluate( () => window.wp.heartbeat.connectNow() );
	await expect
		.poll( () => answers.some( ( answer ) => answer.includes( 'claim' ) ), {
			timeout: 30000,
		} )
		.toBe( true );
	expect(
		answers.filter( ( answer ) => ! answer.startsWith( '409 ' ) ),
		'The old page is told to reload.'
	).toEqual( [] );
	// The page that ran the update was built while the plugin was paused,
	// without a runner: the next one has it.
	await page.goto( '/wp-admin/upload.php' );
	await expect
		.poll( () => Number( wp( 'eval', activeJobs( 'opimop_jobs' ) ) ), {
			timeout: 60000,
		} )
		.toBe( 0 );
	const { state: addedState } = wpJson( RECORDS( [ added ] ) )[ added ];
	expect( Object.keys( addedState.files ).length ).toBeGreaterThan( 0 );
	expect( Object.keys( addedState.versions ).sort() ).toEqual(
		Object.keys( addedState.files ).sort()
	);
	expect(
		answers.filter( ( answer ) => ! answer.startsWith( '409 ' ) )
	).toEqual( [] );
	await oldPage.close();

	// Every original goes back, byte for byte.
	const restored = wpJson(
		'echo wp_json_encode( OpenOptimizer\\Originals\\RestoreAll::all() );'
	);
	expect( restored.failed ).toBe( 0 );
	const expected = Object.fromEntries(
		ids.flatMap( ( id ) =>
			Object.entries( before[ id ].originals ).map(
				( [ key, entry ] ) => [ key, entry.sha1 ]
			)
		)
	);
	const sums = wpJson( `
		$base = wp_get_upload_dir()['basedir'];
		$out  = array();
		foreach ( json_decode( '${ JSON.stringify( Object.keys( expected ) ) }', true ) as $key ) {
			$out[ $key ] = sha1_file( "$base/$key" );
		}
		echo wp_json_encode( $out );` );
	expect( sums ).toEqual( expected );
} );
