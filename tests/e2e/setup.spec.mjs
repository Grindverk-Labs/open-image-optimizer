import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';

import path from 'node:path';

import { disposableSite } from './disposable.mjs';
import { recordSpeech, spoken } from './speech.mjs';
import { wp, wpJson } from './wp.mjs';

const SETUP = '/wp-admin/options-general.php?page=open-optimizer-setup';
const INTRO = /^Images are optimized in your browser/;

/**
 * A success notice above the settings, printed by WordPress after the reload.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          text Start of its text.
 * @return {import('@playwright/test').Locator} Notice.
 */
const notice = ( page, text ) =>
	page.locator( '.notice-success' ).filter( { hasText: text } );

/**
 * Answers the Originals card's usage request (a whole stub: a request passed
 * through can be cut off by the reload after saving).
 *
 * @param {import('@playwright/test').Page} page       Page.
 * @param {number}                          bytes      Space the originals use.
 * @param {number}                          restorable Images still optimized with originals.
 */
const stubUsage = ( page, bytes, restorable ) =>
	page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes( '/originals/usage' ),
		( route ) =>
			route.fulfill( {
				json: {
					bytes,
					restorable,
					location: 'default',
					folder: 'wp-content/uploads/open-optimizer-originals-test',
					subfolder: '',
					leftover: null,
					exposure: 'protected',
					nginxRule: '',
				},
			} )
	);

/**
 * The Confirm settings buttons: before the first confirmation, one in the
 * intro at the top and one at the bottom.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} Both buttons.
 */
const confirmButtons = ( page ) =>
	page.getByRole( 'button', { name: 'Confirm settings' } );

/**
 * The Confirm settings button at the bottom of the page.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} Button.
 */
const confirmAtBottom = ( page ) => confirmButtons( page ).last();

/**
 * The Media item of the admin menu, a link away from the page.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} Link.
 */
const mediaMenu = ( page ) => page.locator( '#menu-media > a' );

/**
 * The "When the plugin is deleted" card.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} Card.
 */
const deletionCard = ( page ) =>
	page
		.locator( '.components-card' )
		.filter( { hasText: 'When the plugin is deleted' } );

test.describe( 'setup screen', () => {
	// Restore the site's real settings after the run.
	let saved;
	const read = () =>
		JSON.parse(
			wp(
				'eval',
				"echo wp_json_encode( get_option( 'open_optimizer_settings', null ) );"
			)
		);

	test.beforeAll( () => {
		saved = read();
	} );
	test.beforeEach( async ( { page } ) => {
		wp( 'eval', "delete_option( 'open_optimizer_settings' );" );
		// No WebP copies, whatever the site has: the deletion summary names them.
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					'/open-optimizer/v1/copies'
				),
			( route ) =>
				route.fulfill( { json: { bytes: 0, files: 0, images: 0 } } )
		);
	} );
	test.afterAll( () => {
		if ( saved ) {
			wp(
				'option',
				'update',
				'open_optimizer_settings',
				JSON.stringify( saved ),
				'--format=json'
			);
		} else {
			wp( 'eval', "delete_option( 'open_optimizer_settings' );" );
		}
	} );

	test( 'reminds admins until settings are confirmed', async ( { page } ) => {
		await page.goto( '/wp-admin/' );
		await expect(
			page.getByText(
				'will not optimize new uploads or start a bulk optimization until its settings are confirmed'
			)
		).toBeVisible();
	} );

	test( 'the Plugins screen links to the settings', async ( { page } ) => {
		await page.goto( '/wp-admin/plugins.php' );
		const actions = page.locator(
			'tr[data-plugin="open-optimizer/open-optimizer.php"] .row-actions > span'
		);
		await expect( actions.first() ).toHaveClass( /\bsettings\b/ );
		await actions.first().getByRole( 'link', { name: 'Settings' } ).click();
		await expect( page ).toHaveURL( /page=open-optimizer-setup$/ );
	} );

	test( 'shows defaults and confirms setup', async ( { page } ) => {
		await page.goto( SETUP );

		await expect(
			page.getByRole( 'checkbox', {
				name: 'Optimize new uploads automatically',
			} )
		).toBeChecked();
		await expect(
			page.getByRole( 'checkbox', {
				name: 'Keep originals',
			} )
		).toBeChecked();
		await expect(
			page.getByRole( 'spinbutton', { name: 'JPEG quality' } )
		).toHaveValue( '82' );
		await expect(
			page.getByRole( 'spinbutton', { name: 'WebP quality' } )
		).toHaveValue( '80' );
		await expect(
			page.getByRole( 'radio', {
				name: /Keep rights, layout, and color/,
			} )
		).toBeChecked();

		await expect( page.getByText( INTRO ) ).toBeVisible();

		await page
			.getByRole( 'spinbutton', { name: 'JPEG quality' } )
			.fill( '75' );
		await confirmAtBottom( page ).click();

		// The page reloads with WordPress's notice; the arg leaves the address.
		await expect( notice( page, 'Settings confirmed.' ) ).toBeVisible();
		await expect(
			notice( page, 'Settings confirmed.' ).getByRole( 'link', {
				name: 'Go to the Media Library',
			} )
		).toHaveAttribute( 'href', /\/wp-admin\/upload\.php$/ );
		await expect( page ).toHaveURL( /page=open-optimizer-setup$/ );
		await expect( page.getByText( INTRO ) ).toHaveCount( 0 );
		await expect(
			page.getByRole( 'button', { name: 'Save settings' } )
		).toBeVisible();
		const stored = read();
		expect( stored.setup_complete ).toBe( true );
		expect( stored.quality.jpeg ).toBe( 75 );

		await page.reload();
		await expect(
			page.getByRole( 'button', { name: 'Save settings' } )
		).toBeVisible();
		await expect( page.locator( '.notice-success' ) ).toHaveCount( 0 );
	} );

	test( 'confirms from the top of the page without scrolling', async ( {
		page,
	} ) => {
		await page.goto( SETUP );
		const top = confirmButtons( page ).first();
		await expect( confirmButtons( page ) ).toHaveCount( 2 );
		await expect( top ).toBeInViewport();
		await expect( confirmAtBottom( page ) ).not.toBeInViewport();
		// The button follows the intro.
		const intro = page.getByText( INTRO );
		expect( ( await intro.boundingBox() ).y ).toBeLessThan(
			( await top.boundingBox() ).y
		);

		expect( await page.evaluate( () => window.scrollY ) ).toBe( 0 );
		await top.click();
		await expect( notice( page, 'Settings confirmed.' ) ).toBeVisible();
		expect( read().setup_complete ).toBe( true );
		expect( read().quality.jpeg ).toBe( 82 );

		// Confirmed: one Save settings button, at the bottom.
		await expect( confirmButtons( page ) ).toHaveCount( 0 );
		await expect(
			page.getByRole( 'button', { name: 'Save settings' } )
		).toHaveCount( 1 );
	} );

	test( 'asks before leaving with unsaved edits', async ( { page } ) => {
		await page.goto( SETUP );
		const jpeg = page.getByRole( 'spinbutton', { name: 'JPEG quality' } );
		await jpeg.fill( '70' );

		// Stay: the page and the edit are still there.
		const dialogs = [];
		page.once( 'dialog', ( dialog ) => {
			dialogs.push( dialog.type() );
			dialog.dismiss();
		} );
		await mediaMenu( page ).click();
		await expect.poll( () => dialogs ).toEqual( [ 'beforeunload' ] );
		await expect( page ).toHaveURL( /page=open-optimizer-setup$/ );
		await expect( jpeg ).toHaveValue( '70' );

		// Leave: the edit is dropped.
		page.once( 'dialog', ( dialog ) => {
			dialogs.push( dialog.type() );
			dialog.accept();
		} );
		await mediaMenu( page ).click();
		await expect( page ).toHaveURL( /\/wp-admin\/upload\.php$/ );
		expect( dialogs ).toEqual( [ 'beforeunload', 'beforeunload' ] );
		expect( read() ).toBeNull();
	} );

	test( 'leaves without asking when nothing is unsaved', async ( {
		page,
	} ) => {
		const dialogs = [];
		page.on( 'dialog', ( dialog ) => {
			dialogs.push( dialog.type() );
			dialog.accept();
		} );

		// Looked at, not confirmed.
		await page.goto( SETUP );
		await page
			.getByRole( 'button', { name: 'Confirm settings' } )
			.first()
			.focus();
		await mediaMenu( page ).click();
		await expect( page ).toHaveURL( /\/wp-admin\/upload\.php$/ );

		// An edit undone.
		await page.goto( SETUP );
		const jpeg = page.getByRole( 'spinbutton', { name: 'JPEG quality' } );
		await jpeg.fill( '70' );
		await jpeg.fill( '82' );
		await mediaMenu( page ).click();
		await expect( page ).toHaveURL( /\/wp-admin\/upload\.php$/ );

		// Saved: the page reloads on its own.
		await page.goto( SETUP );
		await jpeg.fill( '70' );
		await confirmAtBottom( page ).click();
		await expect( notice( page, 'Settings confirmed.' ) ).toBeVisible();
		expect( read().quality.jpeg ).toBe( 70 );

		expect( dialogs ).toEqual( [] );
	} );

	test( 'a failed save still asks before leaving', async ( { page } ) => {
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					'/open-optimizer/v1/setup'
				),
			( route ) =>
				route.fulfill( {
					status: 500,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'test_failure',
						message: 'The test refused this save.',
					} ),
				} )
		);
		await page.goto( SETUP );
		await page
			.getByRole( 'spinbutton', { name: 'JPEG quality' } )
			.fill( '66' );
		await confirmAtBottom( page ).click();
		await expect(
			page
				.locator( '#open-optimizer-setup' )
				.getByText( 'The test refused this save.' )
		).toBeVisible();

		const dialogs = [];
		page.once( 'dialog', ( dialog ) => {
			dialogs.push( dialog.type() );
			dialog.dismiss();
		} );
		await mediaMenu( page ).click();
		await expect.poll( () => dialogs ).toEqual( [ 'beforeunload' ] );
		await expect( page ).toHaveURL( /page=open-optimizer-setup$/ );
	} );

	test( 'a later save goes back to the top and says so', async ( {
		page,
	} ) => {
		wp(
			'eval',
			"OpenOptimizer\\Settings\\Settings::update( array( 'setup_complete' => true ) );"
		);
		await page.goto( SETUP );
		await expect( page.getByText( INTRO ) ).toHaveCount( 0 );

		const save = page.getByRole( 'button', { name: 'Save settings' } );
		await page
			.getByRole( 'spinbutton', { name: 'WebP quality' } )
			.fill( '70' );
		await save.scrollIntoViewIfNeeded();
		expect( await page.evaluate( () => window.scrollY ) ).toBeGreaterThan(
			0
		);
		await save.click();

		await expect( notice( page, 'Settings saved.' ) ).toBeVisible();
		await expect( notice( page, 'Settings saved.' ) ).toBeInViewport();
		expect( await page.evaluate( () => window.scrollY ) ).toBe( 0 );
		await expect( page ).toHaveURL( /page=open-optimizer-setup$/ );
		expect( read().quality.webp ).toBe( 70 );

		await page.reload();
		await expect( save ).toBeVisible();
		await expect( page.locator( '.notice-success' ) ).toHaveCount( 0 );
	} );

	test( 'a failed save keeps the edits and shows the error', async ( {
		page,
	} ) => {
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					'/open-optimizer/v1/setup'
				),
			( route ) =>
				route.fulfill( {
					status: 500,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'test_failure',
						message: 'The test refused this save.',
					} ),
				} )
		);
		await page.goto( SETUP );
		const jpeg = page.getByRole( 'spinbutton', { name: 'JPEG quality' } );
		await jpeg.fill( '66' );
		await confirmAtBottom( page ).click();

		const error = page
			.locator( '#open-optimizer-setup .components-notice.is-error' )
			.filter( { hasText: 'The test refused this save.' } );
		await expect( error ).toBeInViewport();
		// Focus is on the notice's wrapper.
		await expect( error.locator( '..' ) ).toBeFocused();
		await expect( jpeg ).toHaveValue( '66' );
		await expect( confirmButtons( page ) ).toHaveCount( 2 );
		for ( const button of await confirmButtons( page ).all() ) {
			await expect( button ).toBeEnabled();
		}
		expect( page.url() ).toMatch( /page=open-optimizer-setup$/ );
		expect( read() ).toBeNull();
	} );

	test( 'saves the log retention limits', async ( { page } ) => {
		await page.goto( SETUP );
		const records = page.getByRole( 'spinbutton', {
			name: 'Keep at most this many log records',
		} );
		const days = page.getByRole( 'spinbutton', {
			name: 'Delete log records older than (days, 0 for no limit)',
		} );
		await expect( records ).toHaveValue( '10000' );
		await expect( days ).toHaveValue( '90' );

		// Below the minimum: the browser refuses to submit.
		await days.fill( '-1' );
		expect( await days.evaluate( ( input ) => input.validity.valid ) ).toBe(
			false
		);

		// 0 days: no age limit, only the count limit.
		await records.fill( '500' );
		await days.fill( '0' );
		await confirmAtBottom( page ).click();
		await expect( notice( page, 'Settings confirmed.' ) ).toBeVisible();
		expect( read().log_retention ).toEqual( {
			max_records: 500,
			max_days: 0,
		} );
	} );

	test( 'Restore defaults says so and keeps focus', async ( { page } ) => {
		await recordSpeech( page );
		await page.goto( SETUP );
		const embedded = page.getByRole( 'textbox', {
			name: 'Embedded metadata to keep',
		} );
		const defaults = await embedded.inputValue();
		await embedded.fill( 'xmp:custom:Key' );
		const restore = page.getByRole( 'button', {
			name: 'Restore defaults: Embedded metadata to keep',
		} );
		await restore.focus();
		await restore.press( 'Enter' );
		await expect( embedded ).toHaveValue( defaults );
		await expect( restore ).toBeDisabled();
		await expect( restore ).toBeFocused();
		await expect
			.poll( () => spoken( page ) )
			.toEqual( [ 'Defaults restored.' ] );
	} );

	test( 'edits the keep-lists and who can do what', async ( { page } ) => {
		await page.goto( SETUP );
		const embedded = page.getByRole( 'textbox', {
			name: 'Embedded metadata to keep',
		} );
		await expect( embedded ).toHaveValue( /^exif:Copyright\n/ );
		const restore = page.getByRole( 'button', {
			name: 'Restore defaults: Embedded metadata to keep',
		} );
		await expect( restore ).toBeDisabled();

		await embedded.fill( 'exif:Copyright\n\nxmp:custom:Key' );
		await expect( restore ).toBeEnabled();
		await page
			.getByRole( 'textbox', { name: 'Attachment metadata to keep' } )
			.fill( 'image_meta\nfocal_point' );

		// Only listed in the whitelist mode.
		await page.getByRole( 'radio', { name: 'Keep all metadata' } ).check();
		await expect( embedded ).toHaveCount( 0 );
		await page
			.getByRole( 'radio', { name: /Keep rights, layout, and color/ } )
			.check();
		await expect( embedded ).toHaveValue(
			'exif:Copyright\n\nxmp:custom:Key'
		);

		await page
			.getByRole( 'combobox', { name: 'Optimize images' } )
			.selectOption( 'edit_others_posts' );
		await confirmAtBottom( page ).click();
		await expect( notice( page, 'Settings confirmed.' ) ).toBeVisible();
		await expect( embedded ).toHaveValue(
			'exif:Copyright\nxmp:custom:Key'
		);
		const stored = read();
		expect( stored.metadata.embedded ).toEqual( [
			'exif:Copyright',
			'xmp:custom:Key',
		] );
		expect( stored.metadata.attachment_meta ).toEqual( [
			'image_meta',
			'focal_point',
		] );
		expect( stored.capabilities.optimize ).toBe( 'edit_others_posts' );

		await restore.click();
		await expect( embedded ).toHaveValue(
			/^exif:Copyright\nexif:Artist\n/
		);
		await expect( restore ).toBeDisabled();
	} );

	test( 'saves custom deletion choices', async ( { page } ) => {
		await stubUsage( page, 12 * 1024 * 1024, 0 );
		await recordSpeech( page );
		await page.goto( SETUP );
		const card = deletionCard( page );
		await expect(
			card.getByRole( 'radio', { name: 'Keep everything' } )
		).toBeChecked();
		await expect( card.getByRole( 'checkbox' ) ).toHaveCount( 0 );
		await expect(
			card.getByText(
				'Deleting the plugin keeps all its data. Reinstalling carries on where it left off, but the originals keep using 12 MB on the server.',
				{ exact: true }
			)
		).toBeVisible();

		// Custom shows the choices as they are, and changes nothing.
		await card.getByRole( 'radio', { name: 'Custom' } ).check();
		const boxes = card.getByRole( 'checkbox' );
		await expect( boxes ).toHaveCount( 4 );
		for ( const box of await boxes.all() ) {
			await expect( box ).not.toBeChecked();
		}
		await expect(
			card.getByRole( 'radio', {
				name: 'Leave them optimized and keep the originals',
			} )
		).toBeChecked();
		await expect(
			card.getByRole( 'radio', {
				name: 'Leave them optimized and delete the originals',
			} )
		).toHaveAccessibleDescription(
			"Original images can't be put back afterwards."
		);

		await card
			.getByRole( 'checkbox', { name: 'The optimization log' } )
			.check();
		await card
			.getByRole( 'radio', {
				name: 'Leave them optimized and delete the originals',
			} )
			.check();
		const removed =
			'Deleting the plugin removes the log and the originals, and keeps the settings, the queue history, and the per-image records.';
		const summary = card.getByText( removed, { exact: true } );
		await expect( summary ).toBeVisible();
		expect( await spoken( page ) ).toEqual( [
			'Deleting the plugin removes the log, and keeps the settings, the queue history, the per-image records, and the originals. The originals keep using 12 MB on the server.',
			removed,
		] );
		await confirmAtBottom( page ).click();
		await expect( notice( page, 'Settings confirmed.' ) ).toBeVisible();
		await expect( summary ).toBeVisible();
		await expect(
			deletionCard( page ).getByRole( 'radio', { name: 'Custom' } )
		).toBeChecked();
		expect( read().uninstall ).toEqual( {
			images: 'delete',
			settings: false,
			logs: true,
			queue: false,
			records: false,
		} );
	} );

	test( 'Leave no trace sets every choice', async ( { page } ) => {
		await stubUsage( page, 0, 0 );
		await recordSpeech( page );
		await page.goto( SETUP );
		const card = deletionCard( page );
		const noTrace = card.getByRole( 'radio', { name: 'Leave no trace' } );
		await expect( noTrace ).toHaveAccessibleDescription(
			/^Puts the original images back, then removes everything the plugin added\. Files changed by another tool since/
		);

		await noTrace.check();
		const everything =
			'Deleting the plugin puts the original images back, then removes all its data.';
		await expect(
			card.getByText( everything, { exact: true } )
		).toBeVisible();
		expect( await spoken( page ) ).toEqual( [ everything ] );

		await confirmAtBottom( page ).click();
		await expect( notice( page, 'Settings confirmed.' ) ).toBeVisible();
		const after = deletionCard( page );
		await expect(
			after.getByRole( 'radio', { name: 'Leave no trace' } )
		).toBeChecked();
		expect( read().uninstall ).toEqual( {
			images: 'restore',
			settings: true,
			logs: true,
			queue: true,
			records: true,
		} );

		// Custom shows what the preset chose; Keep everything clears it.
		await after.getByRole( 'radio', { name: 'Custom' } ).check();
		for ( const box of await after.getByRole( 'checkbox' ).all() ) {
			await expect( box ).toBeChecked();
		}
		await expect(
			after.getByRole( 'radio', {
				name: 'Put the original images back, then delete the originals',
			} )
		).toBeChecked();
		await after.getByRole( 'radio', { name: 'Keep everything' } ).check();
		await expect( after.getByRole( 'checkbox' ) ).toHaveCount( 0 );
		await expect(
			after.getByText(
				'Deleting the plugin keeps all its data, and reinstalling carries on where it left off.',
				{ exact: true }
			)
		).toBeVisible();
	} );

	test( 'puts the original images back now, with progress', async ( {
		page,
	} ) => {
		await stubUsage( page, 5 * 1024 * 1024, 3 );
		// Site-wide and destructive: never let it reach the server.
		let release;
		const held = new Promise( ( resolve ) => ( release = resolve ) );
		const asked = [];
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					'/originals/restore'
				),
			async ( route ) => {
				const after = route.request().postDataJSON()?.after;
				asked.push( after );
				if ( after === 0 ) {
					return route.fulfill( {
						json: {
							after: 5,
							done: false,
							restored: 2,
							partly: 0,
							unchanged: 0,
							failed: 0,
						},
					} );
				}
				await held;
				return route.fulfill( {
					json: {
						after: 9,
						done: true,
						restored: 1,
						partly: 0,
						unchanged: 0,
						failed: 0,
					},
				} );
			}
		);
		await recordSpeech( page );
		await page.goto( SETUP );
		const card = deletionCard( page );
		await expect(
			card.getByRole( 'button', {
				name: 'Put the original images back now',
			} )
		).toHaveCount( 0 );
		await card.getByRole( 'radio', { name: 'Leave no trace' } ).check();
		await expect( card ).toContainText(
			'3 images are optimized and have their originals.'
		);

		const button = card.getByRole( 'button', {
			name: 'Put the original images back now',
		} );
		await button.focus();
		await page.keyboard.press( 'Enter' );
		await expect( card.getByText( '2 of 3 images' ) ).toBeVisible();
		await expect(
			card.getByRole( 'progressbar', {
				name: 'Putting the original images back',
			} )
		).toHaveAttribute( 'value', '2' );
		release();

		const result = card.getByText( 'Original images put back: 3 images.', {
			exact: true,
		} );
		await expect( result ).toBeVisible();
		await expect( button ).toHaveCount( 0 );
		expect( asked ).toEqual( [ 0, 5 ] );
		// The button is gone: focus goes to the result.
		await expect( result.locator( '..' ) ).toBeFocused();
		expect( await spoken( page ) ).toEqual( [
			'Deleting the plugin puts the original images back, then removes all its data.',
			'Putting the original images back.',
			'Original images put back: 3 images.',
		] );
	} );

	test( 'an image put back in part is still to do', async ( { page } ) => {
		await stubUsage( page, 1024, 1 );
		// Site-wide and destructive: never let it reach the server.
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					'/originals/restore'
				),
			( route ) =>
				route.fulfill( {
					json: {
						after: 7,
						done: true,
						restored: 0,
						partly: 1,
						unchanged: 0,
						failed: 0,
						failed_ids: [],
					},
				} )
		);
		await recordSpeech( page );
		await page.goto( SETUP );
		const card = deletionCard( page );
		await card.getByRole( 'radio', { name: 'Leave no trace' } ).check();
		const button = card.getByRole( 'button', {
			name: 'Put the original images back now',
		} );
		await button.focus();
		await page.keyboard.press( 'Enter' );

		const result =
			'Original images put back: 0 images. 1 image was put back in part: files changed since it was optimized were left as they are.';
		await expect( card.getByText( result, { exact: true } ) ).toBeVisible();
		// Its changed file is still optimized: the button stays, with focus.
		await expect( button ).toBeEnabled();
		await expect( button ).toBeFocused();
		expect( await spoken( page ) ).toEqual( [
			'Deleting the plugin puts the original images back, then removes all its data.',
			'Putting the original images back.',
			result,
		] );
	} );

	test( 'says why the originals could not be put back', async ( {
		page,
	} ) => {
		await stubUsage( page, 1024, 1 );
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					'/originals/restore'
				),
			( route ) =>
				route.fulfill( {
					status: 409,
					json: {
						code: 'open_optimizer_busy',
						message:
							'Wait for running optimizations to finish or cancel them first.',
					},
				} )
		);
		await recordSpeech( page );
		await page.goto( SETUP );
		// Also under the images choice in Custom.
		await deletionCard( page )
			.getByRole( 'radio', { name: 'Custom' } )
			.check();
		await deletionCard( page )
			.getByRole( 'radio', {
				name: 'Put the original images back, then delete the originals',
			} )
			.check();
		const button = deletionCard( page ).getByRole( 'button', {
			name: 'Put the original images back now',
		} );
		await button.focus();
		await page.keyboard.press( 'Enter' );
		await expect(
			deletionCard( page ).getByText(
				'Wait for running optimizations to finish or cancel them first.'
			)
		).toBeVisible();
		await expect( button ).toBeFocused();
		await expect
			.poll( () => spoken( page ) )
			.toEqual( [
				'Deleting the plugin puts the original images back, removes the originals, and keeps the settings, the log, the queue history, and the per-image records.',
				'Putting the original images back.',
				'Wait for running optimizations to finish or cancel them first.',
			] );
	} );

	test( 'puts every image back for real on a throwaway site', async ( {
		page,
	} ) => {
		test.skip(
			! disposableSite(),
			'Site-wide: only on a throwaway site (bin/compat test).'
		);
		const id = Number(
			wp(
				'media',
				'import',
				path.resolve( import.meta.dirname, '../fixtures/photo.jpg' ),
				'--porcelain'
			)
		);
		// Cleaned up from here on, whatever fails.
		try {
			const sha1s = () =>
				wpJson(
					`echo wp_json_encode( array_map( fn( $f ) => sha1_file( $f['path'] ), OpenOptimizer\\Media\\FileSet::for_attachment( ${ id }, false ) ) );`
				);
			const before = sha1s();
			// Optimized as far as Restore can tell: originals kept, files
			// rewritten, and a record of what was written.
			wp(
				'eval',
				`foreach ( OpenOptimizer\\Media\\FileSet::for_attachment( ${ id } ) as $key => $f ) {
					OpenOptimizer\\Originals\\OriginalStore::keep( ${ id }, $f );
					file_put_contents( $f['path'], 'optimized ' . $key );
					OpenOptimizer\\Media\\State::record_file( ${ id }, $key, array( 'optimized_sha1' => sha1_file( $f['path'] ) ) );
				}`
			);
			expect( sha1s() ).not.toEqual( before );

			await page.goto( SETUP );
			const card = deletionCard( page );
			await card.getByRole( 'radio', { name: 'Leave no trace' } ).check();
			await card
				.getByRole( 'button', {
					name: 'Put the original images back now',
				} )
				.click();
			await expect(
				card.getByText( /^Original images put back: \d+ images?\.$/ )
			).toBeVisible();
			expect( sha1s() ).toEqual( before );
		} finally {
			wp( 'post', 'delete', String( id ), '--force' );
		}
	} );

	test( 'has no detectable WCAG 2.2 AA violations', async ( { page } ) => {
		await page.goto( SETUP );
		// Before confirmation: both Confirm buttons.
		await expect( confirmButtons( page ) ).toHaveCount( 2 );
		// With every deletion choice shown.
		await deletionCard( page )
			.getByRole( 'radio', { name: 'Custom' } )
			.check();
		const results = await new AxeBuilder( { page } )
			.include( '#open-optimizer-setup' )
			.withTags( [
				'wcag2a',
				'wcag2aa',
				'wcag21a',
				'wcag21aa',
				'wcag22aa',
			] )
			.analyze();
		expect( results.violations ).toEqual( [] );
	} );
} );
