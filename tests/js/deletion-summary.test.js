import { describe, expect, it } from 'vitest';

import deletionSummary from '../../src/admin/setup/deletion-summary';

const choices = ( checked = [] ) =>
	Object.fromEntries(
		[ 'settings', 'logs', 'queue', 'originals' ].map( ( name ) => [
			name,
			checked.includes( name ),
		] )
	);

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
			'Deleting the plugin removes the log and the originals, and keeps the settings and the queue history.'
		);
		expect( deletionSummary( choices( [ 'settings' ] ), null ) ).toBe(
			'Deleting the plugin removes the settings, and keeps the log, the queue history, and the originals.'
		);
	} );

	it( 'adds the space when some data is removed but the originals stay', () => {
		expect( deletionSummary( choices( [ 'queue' ] ), 5 * 1024 ) ).toBe(
			'Deleting the plugin removes the queue history, and keeps the settings, the log, and the originals. The originals keep using 5 kB on the server.'
		);
	} );

	it( 'says everything is removed but the optimized images', () => {
		expect(
			deletionSummary(
				choices( [ 'settings', 'logs', 'queue', 'originals' ] ),
				1024
			)
		).toBe(
			'Deleting the plugin removes all its data. Optimized images stay in the Media Library.'
		);
	} );
} );
