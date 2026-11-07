import { describe, expect, it, vi } from 'vitest';

import { reportBrowser } from '../../src/runner/report';

const memory = () => {
	const data = new Map();
	return {
		getItem: ( k ) => data.get( k ) ?? null,
		setItem: ( k, v ) => data.set( k, v ),
	};
};

const scope = {
	Worker: function Worker() {},
	WebAssembly,
	fetch: () => {},
	navigator: { hardwareConcurrency: 8 },
};

describe( 'reportBrowser', () => {
	it( 'sends the capability check once per session', async () => {
		const fetch = vi.fn( () => Promise.resolve( {} ) );
		const storage = memory();
		expect( await reportBrowser( 'k', { scope, storage, fetch } ) ).toBe(
			true
		);
		expect( await reportBrowser( 'k', { scope, storage, fetch } ) ).toBe(
			false
		);
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toMatchObject( {
			path: '/open-optimizer/v1/diagnostics/browser',
			method: 'POST',
			data: { supported: true, missing: [], cores: 8 },
		} );
	} );

	it( 'reports a browser that lacks what the runner needs', async () => {
		const fetch = vi.fn( () => Promise.resolve( {} ) );
		await reportBrowser( 'k', {
			scope: { fetch: () => {} },
			storage: memory(),
			fetch,
		} );
		expect( fetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			supported: false,
			missing: [ 'Web Workers', 'WebAssembly' ],
			cores: 0,
		} );
	} );

	it( 'tries again after a failed request', async () => {
		const storage = memory();
		const failing = vi.fn( () => Promise.reject( new Error( 'offline' ) ) );
		expect(
			await reportBrowser( 'k', { scope, storage, fetch: failing } )
		).toBe( false );
		const fetch = vi.fn( () => Promise.resolve( {} ) );
		expect( await reportBrowser( 'k', { scope, storage, fetch } ) ).toBe(
			true
		);
	} );

	it( 'still reports when storage throws', async () => {
		const storage = {
			getItem() {
				throw new Error( 'blocked' );
			},
			setItem() {
				throw new Error( 'blocked' );
			},
		};
		const fetch = vi.fn( () => Promise.resolve( {} ) );
		expect( await reportBrowser( 'k', { scope, storage, fetch } ) ).toBe(
			true
		);
	} );
} );
