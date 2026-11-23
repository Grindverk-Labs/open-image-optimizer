import { describe, expect, it } from 'vitest';

import deletionSummary, {
	choiceNames,
} from '../../src/admin/setup/deletion-summary';
import resultText from '../../src/admin/setup/restore-result';

const choices = ( checked = [] ) =>
	Object.fromEntries(
		choiceNames().map( ( name ) => [ name, checked.includes( name ) ] )
	);

const data = [ 'settings', 'logs', 'queue', 'records', 'originals' ];

describe( 'deletionSummary', () => {
	it( 'says nothing is removed, and the space the originals keep using', () => {
		expect( deletionSummary( choices(), 12 * 1024 * 1024 ) ).toBe(
			'Nothing is checked, so deleting the plugin keeps all its data. Reinstalling carries on where it left off, but the originals keep using 12 MB on the server.'
		);
	} );

	it( 'leaves the space out without originals or before it is known', () => {
		const text =
			'Nothing is checked, so deleting the plugin keeps all its data, and reinstalling carries on where it left off.';
		expect( deletionSummary( choices(), 0 ) ).toBe( text );
		expect( deletionSummary( choices(), null ) ).toBe( text );
	} );

	it( 'lists what is removed and what is kept', () => {
		expect(
			deletionSummary( choices( [ 'logs', 'originals' ] ), 2048 )
		).toBe(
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
		// Put back first, nothing is left to restore.
		expect(
			deletionSummary( choices( [ 'records', 'restore' ] ), null )
		).toBe(
			'Deleting the plugin puts the original images back, removes the per-image records, and keeps the settings, the log, the queue history, and the originals.'
		);
	} );

	it( 'says everything is removed but the optimized images', () => {
		expect( deletionSummary( choices( data ), 1024 ) ).toBe(
			'Deleting the plugin removes all its data. Optimized images stay in the Media Library.'
		);
	} );

	it( 'puts the originals back first when asked', () => {
		expect( deletionSummary( choices( choiceNames() ), 1024 ) ).toBe(
			'Deleting the plugin puts the original images back, then removes all its data.'
		);
		expect( deletionSummary( choices( [ 'restore' ] ), 3 * 1024 ) ).toBe(
			'Deleting the plugin puts the original images back and keeps all its data. The originals keep using 3 kB on the server.'
		);
	} );
} );

describe( 'resultText', () => {
	it( 'counts images put back, with plural forms', () => {
		expect( resultText( { restored: 1, unchanged: 0, failed: 0 } ) ).toBe(
			'Original images put back: 1 image.'
		);
		expect( resultText( { restored: 12, unchanged: 0, failed: 0 } ) ).toBe(
			'Original images put back: 12 images.'
		);
	} );

	it( 'says which images were left and which failed', () => {
		expect( resultText( { restored: 3, unchanged: 1, failed: 2 } ) ).toBe(
			"Original images put back: 3 images. 1 image was changed since it was optimized and was left as it is. 2 images couldn't be put back. Try again."
		);
	} );
} );
