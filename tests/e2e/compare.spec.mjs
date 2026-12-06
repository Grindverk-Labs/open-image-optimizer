/**
 * Before/after preview (S2, S3): the compare modal's keyboard behavior,
 * focus handling and accessibility, cancel without changes, and replace.
 *
 * With OO_SAMPLE_IMAGES set, also runs Pixel Ultra HDR photos through both
 * upload pipelines and checks the gain maps survive on disk.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';
import fs from 'node:fs';
import path from 'node:path';

import {
	cleanUpAfterAll,
	settingsDuringAll,
	expectOptimized,
	files,
	optimize,
	uploadBlockEditor,
	uploadClassic,
} from './media-helpers.mjs';
import { recordSpeech, spoken } from './speech.mjs';
import { adminId, wp, wpJson } from './wp.mjs';

const SAMPLES = process.env.OO_SAMPLE_IMAGES;
const ADMIN = adminId;

test.describe.configure( { mode: 'serial', timeout: 4 * 60 * 1000 } );

cleanUpAfterAll();
settingsDuringAll( { automatic: false } );

/**
 * Opens the preview for an attachment in the list view.
 *
 * @param {import('@playwright/test').Page}                              page
 * @param {number}                                                       id
 * @param {(panel: import('@playwright/test').Locator) => Promise<void>} [whileLoading] Runs with the panel after the click.
 * @return {Promise<Object>} { panel, dialog, previewButton }.
 */
async function openPreview( page, id, whileLoading ) {
	await page.goto( '/wp-admin/upload.php?mode=list' );
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	const previewButton = panel.getByRole( 'button', { name: 'Preview…' } );
	await previewButton.click();
	await whileLoading?.( panel );
	const dialog = page.getByRole( 'dialog', {
		name: 'Compare before and after',
	} );
	await expect( dialog ).toBeVisible( { timeout: 60000 } );
	// Let the modal finish opening: its animation scales what is measured.
	// Settled, as a cancelled animation rejects.
	await dialog.evaluate( ( el ) =>
		Promise.allSettled(
			el
				.closest( '.components-modal__screen-overlay' )
				.getAnimations( { subtree: true } )
				.map( ( animation ) => animation.finished )
		)
	);
	return { panel, dialog, previewButton };
}

test( 'preview is keyboard operable and cancels without changes', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	const before = files( id );
	// Hold the source download, so the status line can be seen.
	let release;
	const held = new Promise( ( resolve ) => ( release = resolve ) );
	await page.route( '**/items/*/source*', async ( route ) => {
		await held;
		await route.continue();
	} );
	const { panel, dialog, previewButton } = await openPreview(
		page,
		id,
		async ( panelLocator ) => {
			await expect( panelLocator.getByRole( 'status' ) ).toHaveText(
				'Optimizing the main image to compare it with the original…'
			);
			release();
		}
	);
	await page.unroute( '**/items/*/source*' );

	// Opens in slider mode: both images, split in the middle.
	const slider = dialog.getByRole( 'region', {
		name: 'Original and Optimized JPEG',
	} );
	await expect( slider ).toBeVisible();
	// No line of sizes: the pane is described by its labels (their sizes,
	// saving and encoding), then the help (the wheel and the trackpad zoom).
	await expect(
		dialog.locator( '.open-optimizer-compare__missing' )
	).toHaveCount( 0 );
	await expect( slider ).toHaveAccessibleDescription(
		/^Original [\d.]+\s[kM]B Optimized JPEG [\d.]+\s[kM]B, −\d+%, lossy, quality 82 Scroll or pinch to zoom, drag to move\. /
	);
	await expect(
		dialog.getByRole( 'slider', { name: 'Split position' } )
	).toHaveAttribute( 'aria-valuenow', '50' );
	await expect(
		dialog.getByRole( 'button', { name: 'Slider' } )
	).toHaveAttribute( 'aria-pressed', 'true' );

	let axe = await new AxeBuilder( { page } )
		.include( '.open-optimizer-compare' )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	// Focus is inside the dialog; the modes and the switch work from the
	// keyboard.
	expect(
		await dialog.evaluate( ( el ) =>
			el.contains( el.ownerDocument.activeElement )
		)
	).toBe( true );
	await dialog.getByRole( 'button', { name: 'Toggle' } ).focus();
	await page.keyboard.press( 'Enter' );
	const shown = dialog.locator( '.open-optimizer-compare__image' );
	await expect( shown ).toHaveAttribute( 'alt', 'Optimized JPEG' );
	await expect( shown ).toHaveJSProperty( 'complete', true );
	const original = dialog.getByRole( 'button', { name: 'Original' } );
	await original.focus();
	await page.keyboard.press( 'Space' );
	await expect( original ).toHaveAttribute( 'aria-pressed', 'true' );
	await expect( shown ).toHaveAttribute( 'alt', 'Original' );
	await expect(
		dialog.getByRole( 'region', { name: 'Original' } )
	).toHaveAttribute( 'tabindex', '0' );

	axe = await new AxeBuilder( { page } )
		.include( '.open-optimizer-compare' )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	// Escape cancels: focus returns, nothing changes, the job is closed.
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toHaveCount( 0 );
	await expect( previewButton ).toBeFocused();
	await expect( panel ).toContainText( 'Not optimized.' );
	await expect( panel ).not.toContainText( 'interrupted' );
	expect( files( id ).map( ( f ) => f.sha1 ) ).toEqual(
		before.map( ( f ) => f.sha1 )
	);
	const log = wpJson(
		`echo wp_json_encode( OpenOptimizer\\Log\\Logger::for_attachment( ${ id } )[0] );`
	);
	expect( log.outcome ).toBe( 'cancelled' );
} );

/**
 * Where the pane draws its image: the top-left corner in the pane and the
 * scale (1 is 100%).
 *
 * @param {import('@playwright/test').Locator} pane
 * @return {Promise<Object>} { x, y, scale, width, height } (pane size).
 */
const drawn = ( pane ) =>
	pane.evaluate( ( el ) => {
		const img = el.querySelector( 'img' );
		const box = el.getBoundingClientRect();
		const rect = img.getBoundingClientRect();
		// The modal's opening animation scales everything for a moment.
		const k = box.width / el.offsetWidth;
		return {
			x: ( rect.left - box.left ) / k - el.clientLeft,
			y: ( rect.top - box.top ) / k - el.clientTop,
			scale: rect.width / k / img.naturalWidth,
			width: el.clientWidth,
			height: el.clientHeight,
		};
	} );

/**
 * Two views are the same, within layout rounding (WebKit lays out in 1/64 px).
 *
 * @param {Object} actual
 * @param {Object} expected
 */
function expectSameView( actual, expected ) {
	for ( const key of [ 'x', 'y', 'width', 'height' ] ) {
		expect( actual[ key ] ).toBeCloseTo( expected[ key ], 1 );
	}
	expect( actual.scale ).toBeCloseTo( expected.scale, 4 );
}

test( 'the view zooms and pans with the mouse and the keyboard', async ( {
	page,
} ) => {
	await recordSpeech( page );
	const id = await uploadClassic( page, 'photo.jpg' );
	const { dialog } = await openPreview( page, id );
	const pane = dialog.getByRole( 'region', {
		name: 'Original and Optimized JPEG',
	} );
	const level = dialog.locator( '.open-optimizer-compare__level' );
	const button = ( name ) =>
		dialog.getByRole( 'button', { name, exact: true } );
	await expect( pane ).toBeVisible();
	const said = ( await spoken( page ) ).length;

	// Opens at Fit: the whole 1600 by 900 image, centered.
	let view = await drawn( pane );
	const fit = Math.min( view.width / 1600, view.height / 900, 1 );
	await expect( level ).toHaveText( `${ Math.round( fit * 100 ) }%` );
	expect( view.scale ).toBeCloseTo( fit, 3 );
	expect( view.x ).toBeCloseTo( ( view.width - 1600 * fit ) / 2, 0 );
	expect( view.y ).toBeCloseTo( ( view.height - 900 * fit ) / 2, 0 );
	await expect( button( 'Zoom out' ) ).toHaveAttribute(
		'aria-disabled',
		'true'
	);

	// From Fit, the wheel zooms at the cursor too, while the image is still
	// narrower or shorter than the pane: a quarter of the way into it.
	{
		const box = await pane.boundingBox();
		const at = {
			x: box.x + 1 + view.x + 1600 * fit * 0.25,
			y: box.y + 1 + view.y + 900 * fit * 0.25,
		};
		const pixel = ( v ) => [
			( at.x - box.x - 1 - v.x ) / v.scale,
			( at.y - box.y - 1 - v.y ) / v.scale,
		];
		const before = pixel( await drawn( pane ) );
		await page.mouse.move( at.x, at.y );
		await page.mouse.wheel( 0, -60 );
		await expect
			.poll( async () => ( await drawn( pane ) ).scale )
			.toBeGreaterThan( fit * 1.1 );
		const zoomed = await drawn( pane );
		// Still smaller than the pane one way, yet the pixel stays.
		expect(
			1600 * zoomed.scale < zoomed.width ||
				900 * zoomed.scale < zoomed.height
		).toBe( true );
		const after = pixel( zoomed );
		expect( after[ 0 ] ).toBeCloseTo( before[ 0 ], 0 );
		expect( after[ 1 ] ).toBeCloseTo( before[ 1 ], 0 );

		// Fit centers the whole image again.
		await button( 'Fit' ).click();
		await expect( level ).toHaveText( `${ Math.round( fit * 100 ) }%` );
		expectSameView( await drawn( pane ), view );
	}

	// 100% around the center, then a step each way.
	await button( '100%' ).click();
	await expect( level ).toHaveText( '100%' );
	view = await drawn( pane );
	expect( view.scale ).toBeCloseTo( 1, 3 );
	expect( view.width / 2 - view.x ).toBeCloseTo( 800, 0 );
	await expect( pane.locator( 'img' ).last() ).toHaveCSS(
		'image-rendering',
		'auto'
	);
	await button( 'Zoom in' ).click();
	await expect( level ).toHaveText( '200%' );
	// Above 100%, pixels are drawn as they are.
	await expect( pane.locator( 'img' ).last() ).toHaveCSS(
		'image-rendering',
		'pixelated'
	);
	await button( 'Zoom out' ).click();
	await expect( level ).toHaveText( '100%' );

	// The wheel zooms at the cursor: the pixel under it stays.
	const box = await pane.boundingBox();
	const at = { x: box.x + 120, y: box.y + 90 };
	view = await drawn( pane );
	const under = ( v ) => [
		( at.x - box.x - 1 - v.x ) / v.scale,
		( at.y - box.y - 1 - v.y ) / v.scale,
	];
	const before = under( view );
	await page.mouse.move( at.x, at.y );
	await page.mouse.wheel( 0, -200 );
	await expect
		.poll( async () => ( await drawn( pane ) ).scale )
		.toBeGreaterThan( 1.5 );
	const after = under( await drawn( pane ) );
	expect( after[ 0 ] ).toBeCloseTo( before[ 0 ], 0 );
	expect( after[ 1 ] ).toBeCloseTo( before[ 1 ], 0 );

	// Dragging moves the image with the pointer.
	view = await drawn( pane );
	// Away from the divider in the middle.
	const start = { x: box.x + box.width / 4, y: box.y + box.height / 2 };
	await page.mouse.move( start.x, start.y );
	await page.mouse.down();
	await page.mouse.move( start.x - 60, start.y - 40, { steps: 4 } );
	await page.mouse.up();
	const dragged = await drawn( pane );
	expect( dragged.x ).toBeCloseTo( view.x - 60, 0 );
	expect( dragged.y ).toBeCloseTo( view.y - 40, 0 );

	// Keys, with the image focused.
	await pane.focus();
	await page.keyboard.press( 'ArrowRight' );
	expect( ( await drawn( pane ) ).x ).toBeCloseTo(
		dragged.x - dragged.width / 10,
		0
	);
	await page.keyboard.press( '0' );
	await expect( level ).toHaveText( `${ Math.round( fit * 100 ) }%` );
	await page.keyboard.press( '1' );
	await expect( level ).toHaveText( '100%' );
	await page.keyboard.press( '+' );
	await expect( level ).toHaveText( '200%' );
	await page.keyboard.press( '-' );
	await expect( level ).toHaveText( '100%' );

	// Zoom and pan stay visible; nothing is spoken.
	expect( ( await spoken( page ) ).slice( said ) ).toEqual( [] );
} );

test( 'the slider moves with the pointer and the keys, apart from the image', async ( {
	page,
} ) => {
	await recordSpeech( page );
	const id = await uploadClassic( page, 'photo.jpg' );
	const { dialog } = await openPreview( page, id );
	const pane = dialog.getByRole( 'region', {
		name: 'Original and Optimized JPEG',
	} );
	const slider = dialog.getByRole( 'slider', { name: 'Split position' } );
	await expect( slider ).toHaveAttribute( 'aria-valuenow', '50' );
	await expect( slider ).toHaveAttribute( 'aria-valuetext', '50%' );
	const said = ( await spoken( page ) ).length;
	await dialog.getByRole( 'button', { name: '100%' } ).click();
	const view = await drawn( pane );

	// Where the divider is drawn, as a share of the pane.
	const at = () =>
		pane.evaluate( ( el ) => {
			const box = el.getBoundingClientRect();
			const handle = el
				.querySelector( '[role="slider"]' )
				.getBoundingClientRect();
			return Math.round(
				( ( handle.left + handle.width / 2 - box.left ) / box.width ) *
					100
			);
		} );

	// Keys move the divider, not the image.
	await slider.focus();
	await page.keyboard.press( 'ArrowRight' );
	await expect( slider ).toHaveAttribute( 'aria-valuenow', '51' );
	await page.keyboard.press( 'PageUp' );
	await expect( slider ).toHaveAttribute( 'aria-valuenow', '61' );
	await page.keyboard.press( 'ArrowLeft' );
	await expect( slider ).toHaveAttribute( 'aria-valuenow', '60' );
	expect( await at() ).toBeGreaterThanOrEqual( 59 );
	expect( await at() ).toBeLessThanOrEqual( 61 );
	await page.keyboard.press( 'Home' );
	await expect( slider ).toHaveAttribute( 'aria-valuenow', '0' );
	await page.keyboard.press( 'End' );
	await expect( slider ).toHaveAttribute( 'aria-valuenow', '100' );
	expectSameView( await drawn( pane ), view );

	// The image's zoom keys work with the image focused, not on the divider.
	for ( const key of [ '+', '=', '-', '0', '1' ] ) {
		await page.keyboard.press( key );
	}
	await expect( slider ).toBeFocused();
	await expect( slider ).toHaveAttribute( 'aria-valuenow', '100' );
	await expect(
		dialog.locator( '.open-optimizer-compare__level' )
	).toHaveText( '100%' );
	expectSameView( await drawn( pane ), view );

	// Each image is clipped to its side.
	await page.keyboard.press( 'Home' );
	await page.keyboard.press( 'PageUp' );
	await page.keyboard.press( 'PageUp' );
	await page.keyboard.press( 'PageUp' );
	expect(
		await pane.evaluate( ( el ) =>
			[ ...el.querySelectorAll( '.open-optimizer-compare__layer' ) ].map(
				( layer ) => window.getComputedStyle( layer ).clipPath
			)
		)
	).toEqual( [ 'inset(0px 70% 0px 0px)', 'inset(0px 0px 0px 30%)' ] );

	// Dragging the divider moves it, not the image.
	const box = await pane.boundingBox();
	const handle = await slider.boundingBox();
	await page.mouse.move(
		handle.x + handle.width / 2,
		handle.y + handle.height / 2
	);
	await page.mouse.down();
	await page.mouse.move( box.x + box.width * 0.75, box.y + box.height / 2, {
		steps: 4,
	} );
	await page.mouse.up();
	const moved = Number( await slider.getAttribute( 'aria-valuenow' ) );
	expect( moved ).toBeGreaterThanOrEqual( 74 );
	expect( moved ).toBeLessThanOrEqual( 76 );
	expectSameView( await drawn( pane ), view );

	expect( ( await spoken( page ) ).slice( said ) ).toEqual( [] );
} );

test( 'side by side, both panes move and zoom together', async ( { page } ) => {
	await recordSpeech( page );
	const id = await uploadClassic( page, 'photo.jpg' );
	const { dialog, previewButton } = await openPreview( page, id );
	await dialog.getByRole( 'button', { name: 'Side by side' } ).click();
	const left = dialog.getByRole( 'region', { name: 'Original' } );
	const right = dialog.getByRole( 'region', { name: 'Optimized JPEG' } );
	await expect( left ).toBeVisible();
	await expect( right ).toBeVisible();
	const said = ( await spoken( page ) ).length;

	// Opens at Fit in each pane, the same in both.
	const fitted = await drawn( left );
	expect( fitted.width ).toBeCloseTo( ( await drawn( right ) ).width, 0 );
	expect( fitted.scale ).toBeCloseTo(
		Math.min( fitted.width / 1600, fitted.height / 900, 1 ),
		3
	);
	expectSameView( await drawn( right ), fitted );

	const axe = await new AxeBuilder( { page } )
		.include( '.open-optimizer-compare' )
		.analyze();
	expect( axe.violations ).toEqual( [] );

	// The wheel over one pane zooms both.
	const box = await right.boundingBox();
	await page.mouse.move( box.x + box.width / 3, box.y + box.height / 3 );
	await page.mouse.wheel( 0, -400 );
	await expect
		.poll( async () => ( await drawn( left ) ).scale )
		.toBeGreaterThan( fitted.scale * 2 );
	expectSameView( await drawn( right ), await drawn( left ) );

	// Dragging one pane moves both.
	const zoomed = await drawn( left );
	await page.mouse.move( box.x + box.width / 2, box.y + box.height / 2 );
	await page.mouse.down();
	await page.mouse.move(
		box.x + box.width / 2 + 50,
		box.y + box.height / 2 + 30,
		{ steps: 4 }
	);
	await page.mouse.up();
	const moved = await drawn( left );
	expect( moved ).not.toEqual( zoomed );
	expectSameView( await drawn( right ), moved );

	// Keys on either pane move both.
	await left.focus();
	await page.keyboard.press( 'ArrowDown' );
	const keyed = await drawn( right );
	expect( keyed ).not.toEqual( moved );
	expectSameView( await drawn( left ), keyed );

	// Back to the slider: the view keeps its zoom.
	await dialog.getByRole( 'button', { name: 'Slider' } ).click();
	const slider = dialog.getByRole( 'region', {
		name: 'Original and Optimized JPEG',
	} );
	await expect( slider ).toBeVisible();
	expect( ( await drawn( slider ) ).scale ).toBeCloseTo( keyed.scale, 3 );

	expect( ( await spoken( page ) ).slice( said ) ).toEqual( [] );

	// Closing returns focus, as before.
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toHaveCount( 0 );
	await expect( previewButton ).toBeFocused();
} );

test( 'leaving the page during a preview cancels its held job', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	await openPreview( page, id );
	const job = () =>
		wpJson(
			`echo wp_json_encode( OpenOptimizer\\Queue\\JobRepository::job( OpenOptimizer\\Queue\\JobRepository::active_job_for( ${ id } )['id'] ?? 0 ) );`
		);
	expect( job()?.status ).toBe( 'held' );

	page.on( 'dialog', ( dialog ) => dialog.accept() );
	await page.goto( '/wp-admin/' );
	await expect
		.poll( () => job(), { timeout: 10000, intervals: [ 500, 1000 ] } )
		.toBeNull();
	const last = wpJson(
		`echo wp_json_encode( OpenOptimizer\\Queue\\JobRepository::job( OpenOptimizer\\Media\\State::get( ${ id } )['last_job_id'] )['status'] ?? null );`
	);
	expect( last ).toBe( 'cancelled' );
} );

test( 'a preview left behind can be continued from the panel', async ( {
	page,
	request,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	const before = files( id );
	// A held job whose preview tab went away: its lease lapsed.
	wp(
		'eval',
		`$job = OpenOptimizer\\Queue\\JobService::start( ${ id }, get_current_user_id(), false, 'manual', 'held' );
		$item = OpenOptimizer\\Queue\\JobRepository::items( $job['id'] )[0];
		OpenOptimizer\\Queue\\JobService::claim_item( $item );
		OpenOptimizer\\Queue\\JobRepository::update_item( $item['id'], array( 'lease_expires' => OpenOptimizer\\Queue\\JobRepository::now( -1 ) ) );`,
		`--user=${ ADMIN() }`
	);

	await page.goto( '/wp-admin/upload.php?mode=list' );
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	await expect( panel ).toContainText( 'A preview was left' );
	await panel.getByRole( 'button', { name: 'Continue optimizing' } ).click();
	await expect(
		panel.locator( '.open-optimizer-panel__summary' )
	).toContainText( 'Optimized:', { timeout: 180000 } );
	await expectOptimized( request, before, files( id ) );
} );

test( 'the modal shows why files of the last job were not replaced', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	// The last job skipped every file.
	wp(
		'eval',
		`$job = OpenOptimizer\\Queue\\JobService::start( ${ id }, get_current_user_id() );
		foreach ( OpenOptimizer\\Queue\\JobRepository::items( $job['id'] ) as $item ) {
			OpenOptimizer\\Queue\\JobService::claim_item( $item );
			OpenOptimizer\\Queue\\JobService::record( (array) OpenOptimizer\\Queue\\JobRepository::item( $item['id'] ), array( 'outcome' => 'skipped', 'reason' => 'upload-too-large' ), null );
		}`,
		`--user=${ ADMIN() }`
	);

	await page.goto( '/wp-admin/upload.php?mode=grid' );
	await page.locator( `.attachment[data-id="${ id }"]` ).click();
	const panel = page.locator( '.media-modal .open-optimizer-panel' );
	await panel.getByText( 'Sizes', { exact: true } ).click();
	await expect( panel ).toContainText(
		'Not replaced: the optimized file is larger than this server accepts',
		{ timeout: 30000 }
	);
} );

test( 'the preview opens above the Attachment details modal', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	await page.goto( '/wp-admin/upload.php?mode=grid' );
	await page.locator( `.attachment[data-id="${ id }"]` ).click();
	const panel = page.locator( '.media-modal .open-optimizer-panel' );
	await expect(
		panel.getByRole( 'button', { name: 'Preview…' } )
	).toBeVisible( { timeout: 30000 } );
	// The field's row clips what overflows it: the buttons and their focus
	// rings (2px, 2px out) stay inside it.
	const room = await panel.evaluate( ( el ) => {
		const row = el.closest( 'tr' ).getBoundingClientRect();
		return [ ...el.querySelectorAll( 'button' ) ].map( ( button ) => {
			const box = button.getBoundingClientRect();
			return Math.min( box.left - row.left, row.right - box.right );
		} );
	} );
	expect( room.length ).toBeGreaterThan( 1 );
	for ( const space of room ) {
		expect( space ).toBeGreaterThanOrEqual( 4 );
	}
	await panel.getByRole( 'button', { name: 'Preview…' } ).click();
	const dialog = page.getByRole( 'dialog', {
		name: 'Compare before and after',
	} );
	await expect( dialog ).toBeVisible( { timeout: 60000 } );
	// The media modal stacks above ordinary modals; the compare modal must
	// be on top, so its center receives the pointer.
	expect(
		await dialog.evaluate( ( el ) => {
			const box = el.getBoundingClientRect();
			return el.contains(
				el.ownerDocument.elementFromPoint(
					box.x + box.width / 2,
					box.y + box.height / 2
				)
			);
		} )
	).toBe( true );
	await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( dialog ).toHaveCount( 0 );
	await expect( panel ).toContainText( 'Not optimized.' );

	// Escape closes only the compare modal.
	await panel.getByRole( 'button', { name: 'Preview…' } ).click();
	await expect( dialog ).toBeVisible( { timeout: 60000 } );
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toHaveCount( 0 );
	await expect( page.locator( '.media-modal' ) ).toBeVisible();
	await expect( panel ).toContainText( 'Not optimized.' );
} );

test( 'replace from the preview reuses the previewed file', async ( {
	page,
	request,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	const before = files( id );
	const { panel, dialog } = await openPreview( page, id );

	const previewed = await dialog
		.getByRole( 'img', { name: 'Optimized JPEG' } )
		.evaluate( async ( img ) =>
			Array.from(
				new Uint8Array( await ( await fetch( img.src ) ).arrayBuffer() )
			)
		);
	await dialog.getByRole( 'button', { name: 'Optimize this image' } ).click();
	await expect( dialog ).toHaveCount( 0 );
	await expect(
		panel.locator( '.open-optimizer-panel__summary' )
	).toBeFocused();
	await expect(
		panel.locator( '.open-optimizer-panel__summary' )
	).toContainText( 'Optimized:', { timeout: 180000 } );

	const after = files( id );
	await expectOptimized( request, before, after );
	expect( after[ 0 ].bytes ).toBe( previewed.length );

	// Optimized now: comparing shows the files as they are, with no job.
	const compare = panel.getByRole( 'button', {
		name: 'Compare with original…',
	} );
	await compare.click();
	await expect( dialog ).toBeVisible();
	await expect(
		dialog.locator( '.open-optimizer-compare__label' ).last()
	).toHaveText( /^Optimized JPEG [\d.]+\s[kM]B, −\d+%, lossy, quality 82$/ );
	await dialog.getByRole( 'button', { name: 'Toggle' } ).click();
	const shown = {};
	for ( const name of [ 'Original', 'Optimized JPEG' ] ) {
		await dialog.getByRole( 'button', { name, exact: true } ).click();
		shown[ name ] = await dialog
			.getByRole( 'img', { name } )
			.evaluate(
				async ( img ) =>
					( await ( await fetch( img.src ) ).arrayBuffer() )
						.byteLength
			);
	}
	expect( shown ).toEqual( {
		Original: before[ 0 ].bytes,
		'Optimized JPEG': after[ 0 ].bytes,
	} );
	// At the file's own quality; nothing to optimize with until another.
	await expect(
		dialog.getByRole( 'spinbutton', { name: 'JPEG quality' } )
	).toHaveValue( '82' );
	await expect(
		dialog.getByRole( 'button', { name: 'Optimize this image' } )
	).toHaveCount( 0 );
	// Only the header's Close: no row of buttons below the view.
	await expect(
		dialog.locator( '.open-optimizer-compare__actions' )
	).toHaveCount( 0 );
	await dialog.getByRole( 'button', { name: 'Close' } ).click();
	await expect( dialog ).toHaveCount( 0 );
	await expect( compare ).toBeFocused();
	expect(
		wpJson(
			`echo wp_json_encode( OpenOptimizer\\Queue\\JobRepository::active_job_for( ${ id } ) );`
		)
	).toBeNull();
} );

test( 'an optimized image is optimized again from its originals at another quality', async ( {
	page,
} ) => {
	const id = await uploadClassic( page, 'photo.jpg' );
	const before = files( id );
	await page.goto( '/wp-admin/upload.php?mode=list' );
	const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
	await optimize( panel );
	const optimized = files( id );
	const compare = panel.getByRole( 'button', {
		name: 'Compare with original…',
	} );
	const dialog = page.getByRole( 'dialog', {
		name: 'Compare before and after',
	} );
	const quality = dialog.getByRole( 'spinbutton', { name: 'JPEG quality' } );
	const label = dialog.locator( '.open-optimizer-compare__label' ).last();
	const optimizeButton = dialog.getByRole( 'button', {
		name: 'Optimize this image',
	} );
	const activeJob = () =>
		wpJson(
			`echo wp_json_encode( OpenOptimizer\\Queue\\JobRepository::active_job_for( ${ id } ) );`
		);

	// Comparing holds no job; another quality holds one, encoded from the
	// original. Closing cancels it and changes nothing.
	await compare.click();
	await expect( quality ).toHaveValue( '82' );
	expect( activeJob() ).toBeNull();
	await quality.fill( '60' );
	await expect( label ).toHaveText( /quality 60$/, { timeout: 60000 } );
	await expect( optimizeButton ).toBeEnabled();
	expect( activeJob() ).toMatchObject( { type: 'manual' } );
	await dialog.getByRole( 'button', { name: 'Close', exact: true } ).click();
	await expect( dialog ).toHaveCount( 0 );
	await expect.poll( activeJob, { intervals: [ 500, 1000 ] } ).toBeNull();
	expect( files( id ).map( ( f ) => f.sha1 ) ).toEqual(
		optimized.map( ( f ) => f.sha1 )
	);

	// Again, then Optimize this image. The file on disk can be shown again
	// from the results, but not optimized with.
	await compare.click();
	await quality.fill( '60' );
	await expect( label ).toHaveText( /quality 60$/, { timeout: 60000 } );
	const results = dialog.getByRole( 'combobox', { name: 'Results so far' } );
	await results.selectOption( { index: 0 } );
	await expect( label ).toHaveText( /quality 82$/ );
	await expect( optimizeButton ).toHaveAttribute( 'aria-disabled', 'true' );
	await results.selectOption( { index: 1 } );
	await expect( label ).toHaveText( /quality 60$/ );
	await optimizeButton.click();
	await expect( dialog ).toHaveCount( 0 );
	await expect
		.poll( activeJob, { timeout: 180000, intervals: [ 500, 1000 ] } )
		.toBeNull();

	// Every size at 60, each made from its original (the size before is the
	// upload's, not the file optimized at 82), and smaller than at 82.
	const state = wpJson(
		`echo wp_json_encode( OpenOptimizer\\Media\\State::get( ${ id } ) );`
	);
	const records = before.map( ( f ) => state.files[ f.key ] );
	expect( records.map( ( r ) => r.encoding.quality ) ).toEqual(
		before.map( () => 60 )
	);
	expect( records.map( ( r ) => r.source_bytes ) ).toEqual(
		before.map( ( f ) => f.bytes )
	);
	const after = files( id );
	after.forEach( ( f, n ) =>
		expect( f.bytes, f.key ).toBeLessThan( optimized[ n ].bytes )
	);
} );

test.describe( 'Ultra HDR samples keep their gain maps', () => {
	test.skip( ! SAMPLES, 'Set OO_SAMPLE_IMAGES to run the sample photos.' );

	const pixel = () =>
		SAMPLES
			? fs
					.readdirSync( SAMPLES )
					.filter( ( f ) => /^PXL_.*\.jpe?g$/i.test( f ) )
					.slice( 0, 2 )
					.map( ( f ) => path.join( SAMPLES, f ) )
			: [];

	/**
	 * Which files of an attachment carry an Ultra HDR gain map: an MPF
	 * segment and a second image after the primary.
	 *
	 * @param {number} id
	 * @return {Object} File key → boolean.
	 */
	const gainMaps = ( id ) =>
		wpJson( `
			$out = array();
			foreach ( OpenOptimizer\\Media\\FileSet::for_attachment( ${ id }, false ) as $key => $f ) {
				$bytes        = file_get_contents( $f['path'] );
				$out[ $key ] = false !== strpos( $bytes, "MPF\\0" ) && substr_count( $bytes, "\\xFF\\xD8\\xFF" ) > 1;
			}
			echo wp_json_encode( $out );
		` );

	/**
	 * @param {import('@playwright/test').Page} page
	 * @param {number}                          id
	 */
	const check = async ( page, id ) => {
		const before = gainMaps( id );
		expect( Object.values( before ) ).toContain( true );
		await page.goto( '/wp-admin/upload.php?mode=list' );
		const panel = page.locator( `#post-${ id } .open-optimizer-panel` );
		await expect( panel ).toBeVisible();
		await optimize( panel );
		const after = gainMaps( id );
		for ( const [ key, had ] of Object.entries( before ) ) {
			if ( had ) {
				expect( after[ key ], key ).toBe( true );
			}
		}
	};

	test( 'classic uploader', async ( { page } ) => {
		for ( const file of pixel() ) {
			await check( page, await uploadClassic( page, file ) );
		}
	} );

	test.describe( 'block editor (https)', () => {
		test.use( { baseURL: 'https://oio.local', ignoreHTTPSErrors: true } );

		test( 'client-side sizes', async ( { page } ) => {
			for ( const file of pixel() ) {
				await check(
					page,
					await uploadBlockEditor( page, file, 'image/jpeg' )
				);
			}
		} );
	} );
} );
