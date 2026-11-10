import AxeBuilder from '@axe-core/playwright';
import { expect, test } from './test.mjs';

import { wp } from './wp.mjs';

const SETUP = '/wp-admin/options-general.php?page=open-optimizer-setup';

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

	test( 'shows defaults and confirms setup', async ( { page } ) => {
		await page.goto( SETUP );

		await expect(
			page.getByRole( 'checkbox', {
				name: 'Optimize new uploads automatically',
			} )
		).toBeChecked();
		await expect(
			page.getByRole( 'checkbox', {
				name: 'Keep a copy of each original file',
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

		await page
			.getByRole( 'spinbutton', { name: 'JPEG quality' } )
			.fill( '75' );
		await page.getByRole( 'button', { name: 'Confirm settings' } ).click();

		await expect(
			page
				.locator( '#open-optimizer-setup' )
				.getByText( 'Settings confirmed.' )
		).toBeVisible();
		const stored = read();
		expect( stored.setup_complete ).toBe( true );
		expect( stored.quality.jpeg ).toBe( 75 );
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
		await expect(
			page
				.locator( '#open-optimizer-setup' )
				.getByText( 'Settings confirmed.' )
		).toBeVisible();
		expect( read().log_retention ).toEqual( {
			max_records: 500,
			max_days: 0,
		} );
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
		await expect(
			page
				.locator( '#open-optimizer-setup' )
				.getByText( 'Settings confirmed.' )
		).toBeVisible();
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

		await card
			.getByRole( 'checkbox', { name: 'Remove the optimization log' } )
			.check();
		await card
			.getByRole( 'checkbox', {
				name: 'Delete the original copies',
			} )
			.check();
		await page.getByRole( 'button', { name: 'Confirm settings' } ).click();
		await expect(
			page
				.locator( '#open-optimizer-setup' )
				.getByText( 'Settings confirmed.' )
		).toBeVisible();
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
