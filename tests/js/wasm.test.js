import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const BASE =
	'https://example.org/wp-content/plugins/open-optimizer/build/codecs/';

function response( type, ok = true ) {
	return {
		ok,
		status: ok ? 200 : 404,
		headers: new Headers( type ? { 'Content-Type': type } : {} ),
		arrayBuffer: async () => new ArrayBuffer( 8 ),
	};
}

describe( 'loadWasm', () => {
	let loadWasm;

	beforeEach( async () => {
		vi.resetModules();
		vi.spyOn( WebAssembly, 'compileStreaming' ).mockResolvedValue(
			'streamed'
		);
		vi.spyOn( WebAssembly, 'compile' ).mockResolvedValue( 'compiled' );
		( { loadWasm } = await import( '../../src/codecs/wasm.js' ) );
	} );

	afterEach( () => vi.restoreAllMocks() );

	it( 'streams when the server sends application/wasm', async () => {
		vi.stubGlobal(
			'fetch',
			vi.fn().mockResolvedValue( response( 'application/wasm' ) )
		);
		await expect( loadWasm( BASE, 'a.wasm' ) ).resolves.toBe( 'streamed' );
	} );

	it( 'falls back to compiling bytes for other MIME types', async () => {
		vi.stubGlobal(
			'fetch',
			vi.fn().mockResolvedValue( response( 'application/octet-stream' ) )
		);
		await expect( loadWasm( BASE, 'a.wasm' ) ).resolves.toBe( 'compiled' );
		expect( WebAssembly.compileStreaming ).not.toHaveBeenCalled();
	} );

	it( 'fetches each binary once and only from the codec directory', async () => {
		const fetch = vi
			.fn()
			.mockResolvedValue( response( 'application/wasm' ) );
		vi.stubGlobal( 'fetch', fetch );
		await Promise.all( [
			loadWasm( BASE, 'a.wasm' ),
			loadWasm( BASE, 'a.wasm' ),
		] );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( `${ BASE }a.wasm` );
	} );

	it( 'retries after a failed download', async () => {
		const fetch = vi
			.fn()
			.mockResolvedValueOnce( response( null, false ) )
			.mockResolvedValueOnce( response( 'application/wasm' ) );
		vi.stubGlobal( 'fetch', fetch );
		await expect( loadWasm( BASE, 'a.wasm' ) ).rejects.toThrow( /404/ );
		await expect( loadWasm( BASE, 'a.wasm' ) ).resolves.toBe( 'streamed' );
	} );
} );
