/**
 * Accessibility across the plugin's screens (stage 7): axe with the WCAG 2.2
 * AA rules, target size (2.5.8), and keyboard focus through the inline
 * confirmations. The other specs scan the states they create (a running
 * bulk run, an expanded log record, the compare modal, the widget panel).
 *
 * Destructive confirmations are answered by stubs: the dev site's data is
 * real. apiFetch sends DELETE as a POST with X-HTTP-Method-Override, so every
 * request but a read is stubbed.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';

import path from 'node:path';

import { guardSiteWide } from './disposable.mjs';
import { cleanUpAfterAll, settingsDuringAll } from './media-helpers.mjs';
import { wp, wpJson } from './wp.mjs';

test.describe.configure( { mode: 'serial' } );

cleanUpAfterAll();
settingsDuringAll( { setup_complete: true } );

// One image, so the Media list has the plugin's column to check.
let imageId;
test.beforeAll( () => {
	imageId = Number(
		wp(
			'media',
			'import',
			path.resolve( import.meta.dirname, '../fixtures/photo.jpg' ),
			'--porcelain'
		)
	);
} );

const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];

const SCREENS = {
	Settings: [
		'/wp-admin/options-general.php?page=open-optimizer-setup',
		'#open-optimizer-setup form',
	],
	Tools: [
		'/wp-admin/tools.php?page=open-optimizer-tools',
		'#open-optimizer-tools .open-optimizer-tools',
	],
	'Optimization Log': [
		'/wp-admin/upload.php?page=open-optimizer-logs',
		'#open-optimizer-logs .open-optimizer-logs',
	],
	'Optimization Queue': [
		'/wp-admin/upload.php?page=open-optimizer-queue',
		'#open-optimizer-queue .open-optimizer-queue',
	],
	'Bulk Optimize': [
		'/wp-admin/upload.php?page=open-optimizer-bulk',
		'#open-optimizer-bulk',
	],
	// The plugin's row; the rest of the screen is WordPress's.
	'Settings › Media': [
		'/wp-admin/options-media.php',
		'tr.open-optimizer-image-sizes',
	],
	// The plugin's column; the rest of the list is WordPress's.
	'Media list': [
		'/wp-admin/upload.php?mode=list',
		'#the-list td.column-open_optimizer',
	],
};

/**
 * Targets smaller than 24 by 24 pixels whose 24-pixel circle overlaps
 * another target, or the circle of another undersized target (WCAG 2.2
 * 2.5.8, with its spacing exception). Links inside text are exempt.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          root Selector of the areas to check.
 * @return {Promise<string[]>} Descriptions of failing targets.
 */
const smallTargets = ( page, root ) =>
	page.evaluate( ( selector ) => {
		const targets = [ ...document.querySelectorAll( selector ) ]
			.flatMap( ( area ) => [
				...area.querySelectorAll(
					'a[href], button, input:not([type="hidden"]), select, textarea, [role="button"]'
				),
			] )
			.filter( ( el ) => {
				const rect = el.getBoundingClientRect();
				return rect.width > 0 && rect.height > 0;
			} );
		const inline = ( el ) =>
			el.tagName === 'A' &&
			window.getComputedStyle( el ).display === 'inline' &&
			el.parentElement.textContent.trim() !== el.textContent.trim();
		const undersized = ( el ) => {
			const r = el.getBoundingClientRect();
			return ( r.width < 24 || r.height < 24 ) && ! inline( el );
		};
		const center = ( r ) => [ r.left + r.width / 2, r.top + r.height / 2 ];
		const failing = [];
		for ( const el of targets ) {
			if ( ! undersized( el ) ) {
				continue;
			}
			const r = el.getBoundingClientRect();
			const [ cx, cy ] = center( r );
			const crowded = targets.some( ( other ) => {
				if (
					other === el ||
					other.contains( el ) ||
					el.contains( other )
				) {
					return false;
				}
				const o = other.getBoundingClientRect();
				const dx = Math.max( o.left - cx, 0, cx - o.right );
				const dy = Math.max( o.top - cy, 0, cy - o.bottom );
				if ( Math.hypot( dx, dy ) < 12 ) {
					return true;
				}
				// Two 24-pixel circles overlap when their centers are closer than 24.
				const [ ox, oy ] = center( o );
				return (
					undersized( other ) && Math.hypot( ox - cx, oy - cy ) < 24
				);
			} );
			if ( crowded ) {
				failing.push(
					`${ el.tagName.toLowerCase() } "${ (
						el.getAttribute( 'aria-label' ) ||
						el.textContent ||
						el.name ||
						''
					).trim() }" ${ Math.round( r.width ) }x${ Math.round(
						r.height
					) }`
				);
			}
		}
		return failing;
	}, root );

for ( const [ name, [ url, root ] ] of Object.entries( SCREENS ) ) {
	test( `${ name }: no WCAG 2.2 AA violations, targets large enough`, async ( {
		page,
	} ) => {
		await page.goto( url );
		await page.locator( root ).first().waitFor();
		const scan = await new AxeBuilder( { page } )
			.include( root )
			.withTags( TAGS )
			.analyze();
		expect( scan.violations ).toEqual( [] );
		expect( await smallTargets( page, root ) ).toEqual( [] );
	} );
}

test( 'each page names the plugin in its heading and tab title', async ( {
	page,
} ) => {
	const headings = {
		Settings: 'Open Image Optimizer Settings',
		'Optimization Log': 'Open Image Optimizer: Log',
		'Optimization Queue': 'Open Image Optimizer: Queue',
		'Bulk Optimize': 'Open Image Optimizer: Bulk Optimize',
	};
	for ( const [ name, heading ] of Object.entries( headings ) ) {
		await page.goto( SCREENS[ name ][ 0 ] );
		await expect(
			page.getByRole( 'heading', { level: 1, name: heading } )
		).toBeVisible();
		await expect( page ).toHaveTitle( new RegExp( `^${ heading } ` ) );
	}
} );

test( 'the widget toggle and panel are large enough', async ( { page } ) => {
	await page.goto( '/wp-admin/index.php' );
	const node = page.locator( '#wp-admin-bar-open-optimizer-queue' );
	// The widget shows only while there is work; force it for the check.
	await node.evaluate( ( el ) => el.classList.remove( 'is-hidden' ) );
	await node.getByRole( 'button' ).click();
	await page.locator( '.open-optimizer-widget__panel' ).waitFor();
	expect(
		await smallTargets( page, '#wp-admin-bar-open-optimizer-queue' )
	).toEqual( [] );
} );

test( 'deleting all log records: focus follows the confirmation', async ( {
	page,
} ) => {
	// Ensure at least one record exists on a fresh site, and delete only
	// this seeded row afterwards so real dev-site records stay intact.
	const seeded = Number(
		wp(
			'eval',
			`global $wpdb;
			$wpdb->insert(
				OpenOptimizer\\Queue\\JobRepository::table( 'oo_log' ),
				array(
					'created_at'    => gmdate( 'Y-m-d H:i:s' ),
					'attachment_id' => ${ imageId },
					'user_id'       => 0,
					'outcome'       => 'skipped',
					'reason'        => 'nothing-to-do',
					'settings'      => '{}',
					'files'         => '[]',
				)
			);
			echo (int) $wpdb->insert_id;`
		)
	);
	expect( seeded ).toBeGreaterThan( 0 );
	try {
		const guard = await guardSiteWide( page, '/open-optimizer/v1/logs', {
			deleted: 0,
		} );
		await page.goto( '/wp-admin/upload.php?page=open-optimizer-logs' );
		await page.locator( '.open-optimizer-logs__total' ).waitFor();
		const ask = page.getByRole( 'button', {
			name: 'Delete all log records…',
		} );
		await expect( ask ).toBeVisible();

		await ask.focus();
		await page.keyboard.press( 'Enter' );
		const keep = page.getByRole( 'button', { name: 'Keep them' } );
		await expect( keep ).toBeFocused();
		await expect(
			page.getByRole( 'group', { name: 'Confirm deleting' } )
		).toHaveAccessibleDescription( /cannot be undone/ );
		await page.keyboard.press( 'Enter' );
		await expect( ask ).toBeFocused();
		expect( guard.sent ).toEqual( [] );
	} finally {
		wp(
			'eval',
			`global $wpdb; $wpdb->delete( OpenOptimizer\\Queue\\JobRepository::table( 'oo_log' ), array( 'id' => ${ seeded } ) );`
		);
	}
} );

test( 'deleting all originals: focus follows the confirmation', async ( {
	page,
} ) => {
	// The test image's originals, so there is something to delete.
	const originals = () =>
		wpJson(
			`echo wp_json_encode( count( OpenOptimizer\\Media\\State::originals( ${ imageId } ) ) );`
		);
	wp(
		'eval',
		`foreach ( OpenOptimizer\\Media\\FileSet::for_attachment( ${ imageId } ) as $f ) { OpenOptimizer\\Originals\\OriginalStore::keep( ${ imageId }, $f ); }`
	);
	expect( originals() ).toBeGreaterThan( 0 );
	// Its automatic upload job would make the server refuse (a job may be
	// reading an original). Only this image's: the dev site's are its owner's.
	wp(
		'eval',
		`$job = OpenOptimizer\\Queue\\JobRepository::active_job_for( ${ imageId } ); if ( $job ) { OpenOptimizer\\Queue\\JobService::cancel( (int) $job['id'] ); }`
	);
	const guard = await guardSiteWide( page, '/open-optimizer/v1/originals', {
		purged: 0,
		bytes: 0,
	} );
	await page.goto( '/wp-admin/tools.php?page=open-optimizer-tools' );
	await expect(
		page.getByText( /^Original images currently use / )
	).toBeVisible();
	const ask = page.getByRole( 'button', {
		name: 'Delete all originals…',
	} );

	await ask.focus();
	await page.keyboard.press( 'Enter' );
	const keep = page.getByRole( 'button', { name: 'Keep originals' } );
	await expect( keep ).toBeFocused();
	await page.keyboard.press( 'Enter' );
	await expect( ask ).toBeFocused();

	// Confirming removes the button: focus goes to the usage line.
	await page.keyboard.press( 'Enter' );
	await page
		.getByRole( 'button', {
			name: 'Delete all originals',
			exact: true,
		} )
		.click();
	await expect(
		page.getByText( /^Original images currently use / )
	).toBeFocused();
	expect( guard.sent ).toEqual( [ 'DELETE' ] );
	// On a throwaway site they are really gone; the dev site keeps them
	// (the test image's go with it after the run).
	expect( originals() === 0 ).toBe( guard.real );
} );
