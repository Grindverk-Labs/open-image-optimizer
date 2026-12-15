import { describe, expect, it } from 'vitest';

import { lossyPngText } from '../../src/admin/bulk/lossy-png';

describe( 'lossyPngText', () => {
	const files = { 7: 3, 9: 2, 12: 1 };

	it( 'counts the files and images of the whole library', () => {
		expect( lossyPngText( files, null ) ).toContain(
			'Files: 6, in images: 3.'
		);
	} );

	it( 'counts only the selected images', () => {
		expect( lossyPngText( files, [ 9, 40 ] ) ).toContain(
			'Files: 2, in images: 1.'
		);
		expect( lossyPngText( files, [ 40 ] ) ).toBeUndefined();
	} );

	it( 'says nothing when there are none, and no count when it isn’t known', () => {
		expect( lossyPngText( {}, null ) ).toBeUndefined();
		expect( lossyPngText( null, null ) ).toMatch( /makes them bigger\.$/ );
	} );
} );
