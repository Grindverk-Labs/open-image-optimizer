import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';

import { recordSpeech, spoken } from './speech.mjs';
import { wp } from './wp.mjs';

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
	test.beforeEach( () => {
		wp( 'eval', "delete_option( 'open_optimizer_settings' );" );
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
				'will not optimize anything until its settings are confirmed'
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
		await page.getByRole( 'button', { name: 'Confirm settings' } ).click();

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
		await page.getByRole( 'button', { name: 'Confirm settings' } ).click();

		const error = page
			.locator( '#open-optimizer-setup .components-notice.is-error' )
			.filter( { hasText: 'The test refused this save.' } );
		await expect( error ).toBeInViewport();
		// Focus is on the notice's wrapper.
		await expect( error.locator( '..' ) ).toBeFocused();
		await expect( jpeg ).toHaveValue( '66' );
		await expect(
			page.getByRole( 'button', { name: 'Confirm settings' } )
		).toBeEnabled();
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
		await page.getByRole( 'button', { name: 'Confirm settings' } ).click();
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
		await page.getByRole( 'button', { name: 'Confirm settings' } ).click();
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

	test( 'saves what deleting the plugin removes', async ( { page } ) => {
		// The originals' size, as the Originals card loads it. A whole stub:
		// a request passed through can be cut off by the reload after saving.
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					'/originals/usage'
				),
			( route ) =>
				route.fulfill( {
					json: {
						bytes: 12 * 1024 * 1024,
						location: 'default',
						folder: 'wp-content/uploads/open-optimizer-originals-test',
						subfolder: '',
						leftover: null,
						exposure: 'protected',
						nginxRule: '',
					},
				} )
		);
		await page.goto( SETUP );
		const card = page
			.locator( '.components-card' )
			.filter( { hasText: 'When the plugin is deleted' } );
		const boxes = card.getByRole( 'checkbox' );
		await expect( boxes ).toHaveCount( 4 );
		for ( const box of await boxes.all() ) {
			await expect( box ).not.toBeChecked();
		}
		await expect( card ).toContainText(
			"Original images can't be restored afterwards."
		);
		await expect(
			card.getByText(
				'Nothing is checked, so deleting the plugin keeps all its data. Reinstalling carries on where it left off, but the originals keep using 12 MB on the server.',
				{ exact: true }
			)
		).toBeVisible();

		await card
			.getByRole( 'checkbox', { name: 'Remove the optimization log' } )
			.check();
		await card
			.getByRole( 'checkbox', {
				name: 'Delete the originals',
			} )
			.check();
		const summary = card.getByText(
			'Deleting the plugin removes the log and the originals, and keeps the settings and the queue history.',
			{ exact: true }
		);
		await expect( summary ).toBeVisible();
		// Screen readers hear it after each toggle.
		await expect( page.locator( '#a11y-speak-polite' ) ).toContainText(
			'Deleting the plugin removes the log and the originals, and keeps the settings and the queue history.'
		);
		await page.getByRole( 'button', { name: 'Confirm settings' } ).click();
		await expect( notice( page, 'Settings confirmed.' ) ).toBeVisible();
		await expect( summary ).toBeVisible();
		expect( read().uninstall ).toEqual( {
			settings: false,
			logs: true,
			queue: false,
			originals: true,
		} );
	} );

	test( 'has no detectable WCAG 2.2 AA violations', async ( { page } ) => {
		await page.goto( SETUP );
		await page
			.getByRole( 'button', { name: 'Confirm settings' } )
			.waitFor();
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
