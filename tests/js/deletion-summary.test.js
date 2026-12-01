import { describe, expect, it } from 'vitest';

import { presetOf, presets } from '../../src/admin/setup/deletion-presets';
import deletionSummary from '../../src/admin/setup/deletion-summary';
import resultText from '../../src/admin/setup/restore-result';

/**
 * Deletion choices.
 *
 * @param {string[]} removed Data removed.
 * @param {string}   images  keep, delete or restore.
 * @return {Object} Choices.
 */
const choices = ( removed = [], images = 'keep' ) => ( {
	images,
	...Object.fromEntries(
		[ 'settings', 'logs', 'queue', 'records' ].map( ( name ) => [
			name,
			removed.includes( name ),
		] )
	),
} );

const data = [ 'settings', 'logs', 'queue', 'records' ];

describe( 'presetOf', () => {
	it( 'names the preset the choices match, or custom', () => {
		expect( presetOf( choices() ) ).toBe( 'keep' );
		expect( presetOf( choices( data, 'restore' ) ) ).toBe( 'noTrace' );
		expect( presetOf( choices( data, 'delete' ) ) ).toBe( 'custom' );
		expect( presetOf( choices( [ 'logs' ] ) ) ).toBe( 'custom' );
		expect( presets().noTrace ).toEqual( choices( data, 'restore' ) );
	} );
} );

describe( 'deletionSummary', () => {
	it( 'says everything is kept, and the space the originals keep using', () => {
		expect( deletionSummary( choices(), 12 * 1024 * 1024 ) ).toBe(
			'Deleting the plugin keeps all its data. Reinstalling carries on where it left off, but the originals keep using 12 MB on the server.'
		);
	} );

	it( 'leaves the space out without originals or before it is known', () => {
		const text =
			'Deleting the plugin keeps all its data, and reinstalling carries on where it left off.';
		expect( deletionSummary( choices(), 0 ) ).toBe( text );
		expect( deletionSummary( choices(), null ) ).toBe( text );
	} );

	it( 'lists what is removed and what is kept', () => {
		expect( deletionSummary( choices( [ 'logs' ], 'delete' ), 2048 ) ).toBe(
			'Deleting the plugin removes the log and the originals, and keeps the settings, the queue history, and the per-image records.'
		);
		expect( deletionSummary( choices( [ 'settings' ] ), null ) ).toBe(
			'Deleting the plugin removes the settings, and keeps the log, the queue history, the per-image records, and the originals.'
		);
	} );

	it( 'adds the space when some data is removed but the originals stay', () => {
		expect( deletionSummary( choices( [ 'queue' ] ), 5 * 1024 ) ).toBe(
			'Deleting the plugin removes the queue history, and keeps the settings, the log, the per-image records, and the originals. The originals keep using 5 kB on the server.'
		);
	} );

	it( 'warns that originals kept without their records cannot be put back', () => {
		expect( deletionSummary( choices( [ 'records' ] ), null ) ).toBe(
			"Deleting the plugin removes the per-image records, and keeps the settings, the log, the queue history, and the originals. Without the records, a reinstalled plugin can't put the originals back."
		);
	} );

	it( 'says everything is removed but the optimized images', () => {
		expect( deletionSummary( choices( data, 'delete' ), 1024 ) ).toBe(
			'Deleting the plugin removes all its data. Optimized images stay in the Media Library.'
		);
	} );

	it( 'puts the originals back first, then deletes them', () => {
		expect( deletionSummary( choices( data, 'restore' ), 1024 ) ).toBe(
			'Deleting the plugin puts the original images back, then removes all its data.'
		);
		expect( deletionSummary( choices( [], 'restore' ), 3 * 1024 ) ).toBe(
			'Deleting the plugin puts the original images back, removes the originals, and keeps the settings, the log, the queue history, and the per-image records.'
		);
	} );

	it( 'names the WebP versions when there are some: they go with the originals or the records', () => {
		const mb = 1024 * 1024;
		expect( deletionSummary( choices(), null, 0 ) ).toBe(
			deletionSummary( choices(), null )
		);
		expect( deletionSummary( choices( [ 'logs' ] ), null, mb ) ).toBe(
			'Deleting the plugin removes the log, and keeps the settings, the queue history, the per-image records, the originals, and the WebP versions.'
		);
		expect( deletionSummary( choices( [ 'records' ] ), null, mb ) ).toBe(
			"Deleting the plugin removes the per-image records and the WebP versions, and keeps the settings, the log, the queue history, and the originals. Without the records, a reinstalled plugin can't put the originals back."
		);
		expect( deletionSummary( choices( [], 'delete' ), null, mb ) ).toBe(
			'Deleting the plugin removes the originals and the WebP versions, and keeps the settings, the log, the queue history, and the per-image records.'
		);
	} );
} );

describe( 'resultText', () => {
	it( 'counts images put back, with plural forms', () => {
		expect(
			resultText( { restored: 1, partly: 0, unchanged: 0, failed: 0 } )
		).toBe( 'Original images put back: 1 image.' );
		expect(
			resultText( { restored: 12, partly: 0, unchanged: 0, failed: 0 } )
		).toBe( 'Original images put back: 12 images.' );
	} );

	it( 'says which images were left and which failed', () => {
		expect(
			resultText( { restored: 3, partly: 0, unchanged: 1, failed: 2 } )
		).toBe(
			"Original images put back: 3 images. 1 image was changed since it was optimized and was left as it is. 2 images couldn't be put back. Try again."
		);
		expect(
			resultText( { restored: 1, partly: 2, unchanged: 0, failed: 0 } )
		).toBe(
			'Original images put back: 1 image. 2 images were put back in part: files changed since they were optimized were left as they are.'
		);
	} );
} );
