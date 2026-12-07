import { describe, expect, it } from 'vitest';

import {
	bulkSelectionUrl,
	selectedSupportedIds,
} from '../../src/admin/media/grid-bulk';

const model = ( attrs ) => ( {
	get: ( key ) => attrs[ key ],
} );

describe( 'selectedSupportedIds', () => {
	const mimes = [ 'image/jpeg', 'image/png', 'image/webp' ];

	it( 'returns empty for null or empty selection', () => {
		expect( selectedSupportedIds( null, mimes ) ).toEqual( [] );
		expect( selectedSupportedIds( [], mimes ) ).toEqual( [] );
	} );

	it( 'keeps only supported, non-trashed unique attachment IDs', () => {
		const selection = [
			model( { id: 12, mime: 'image/jpeg', status: 'inherit' } ),
			model( { id: 15, mime: 'application/pdf', status: 'inherit' } ),
			model( { id: 18, mime: 'image/png', status: 'trash' } ),
			model( { id: 21, mime: 'image/webp', status: 'inherit' } ),
			model( { id: 12, mime: 'image/jpeg', status: 'inherit' } ),
			model( { id: 0, mime: 'image/jpeg', status: 'inherit' } ),
		];
		expect( selectedSupportedIds( selection, mimes ) ).toEqual( [
			12, 21,
		] );
	} );

	it( 'allows no items when supportedMimes is empty', () => {
		const selection = [
			model( { id: 5, mime: 'image/jpeg', status: 'inherit' } ),
			model( { id: 6, mime: 'image/gif', status: 'inherit' } ),
			model( { id: 7, mime: 'image/jpeg', status: 'trash' } ),
		];
		expect( selectedSupportedIds( selection, [] ) ).toEqual( [] );
	} );

	it( 'prefers the server openOptimizerSupported flag when present', () => {
		const selection = [
			model( {
				id: 10,
				mime: 'image/jpeg',
				status: 'inherit',
				openOptimizerSupported: false,
			} ),
			model( {
				id: 11,
				mime: 'image/jpeg',
				status: 'inherit',
				openOptimizerSupported: true,
			} ),
			model( {
				id: 12,
				mime: 'image/jpeg',
				status: 'trash',
				openOptimizerSupported: true,
			} ),
		];
		expect( selectedSupportedIds( selection, mimes ) ).toEqual( [ 11 ] );
	} );
} );

describe( 'bulkSelectionUrl', () => {
	it( 'appends the ids query parameter without clobbering existing params', () => {
		expect(
			bulkSelectionUrl(
				'https://example.test/wp-admin/upload.php?page=open-optimizer-bulk',
				[ 12, 34, 56 ]
			)
		).toBe(
			'https://example.test/wp-admin/upload.php?page=open-optimizer-bulk&ids=12%2C34%2C56'
		);
	} );
} );
