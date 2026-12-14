import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// One mock shared by every fresh import of the module.
const use = vi.hoisted( () => vi.fn() );
vi.mock( '@wordpress/api-fetch', () => ( { default: { use } } ) );

describe( 'protocol header', () => {
	beforeEach( () => {
		vi.stubGlobal( 'window', { openOptimizerProtocol: 3 } );
		vi.resetModules();
		use.mockClear();
	} );
	afterEach( () => {
		vi.unstubAllGlobals();
	} );

	it( 'is added to the plugin’s routes only', async () => {
		const { protocolHeader } =
			await import( '../../src/admin/common/protocol' );
		const next = vi.fn( ( options ) => options );

		expect(
			protocolHeader(
				{ path: '/open-optimizer/v1/queue/claim', headers: { a: 1 } },
				next
			).headers
		).toEqual( { a: 1, 'X-Open-Optimizer-Protocol': '3' } );
		expect(
			protocolHeader( { path: '/wp/v2/media/5' }, next ).headers
		).toBe( undefined );
		expect(
			protocolHeader(
				{
					url: 'https://example.com/?rest_route=/open-optimizer/v1/settings',
				},
				next
			).headers
		).toEqual( { 'X-Open-Optimizer-Protocol': '3' } );
	} );

	it( 'is registered once per page, whichever bundles load', async () => {
		await import( '../../src/admin/common/protocol' );
		vi.resetModules();
		await import( '../../src/admin/common/protocol' );
		expect( use ).toHaveBeenCalledTimes( 1 );
	} );
} );
