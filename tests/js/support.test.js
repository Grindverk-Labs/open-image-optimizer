import { describe, expect, it } from 'vitest';

import { browserSupport } from '../../src/runner/support';

describe( 'browserSupport', () => {
	it( 'passes with Worker, WebAssembly and fetch', () => {
		const scope = {
			Worker: function Worker() {},
			WebAssembly,
			fetch: () => {},
		};
		expect( browserSupport( scope ) ).toEqual( {
			supported: true,
			missing: [],
		} );
	} );

	it( 'names what is missing', () => {
		expect( browserSupport( { fetch: () => {} } ) ).toEqual( {
			supported: false,
			missing: [ 'Web Workers', 'WebAssembly' ],
		} );
	} );

	it( 'treats a throwing WebAssembly as missing', () => {
		const scope = {
			Worker: function Worker() {},
			fetch: () => {},
			WebAssembly: {
				validate() {
					throw new Error( 'disabled' );
				},
			},
		};
		expect( browserSupport( scope ).missing ).toEqual( [ 'WebAssembly' ] );
	} );
} );
