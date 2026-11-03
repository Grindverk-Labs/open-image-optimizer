/**
 * Checks that this browser can run the codec worker. Uses only Baseline
 * Widely Available APIs; WASM SIMD is optional (WebP has a fallback).
 */

/** Smallest valid WebAssembly module: magic + version. */
const EMPTY_MODULE = new Uint8Array( [
	0x00, 0x61, 0x73, 0x6d, 0x01, 0x00, 0x00, 0x00,
] );

/**
 * @param {Object} [scope] Global object to check (defaults to globalThis).
 * @return {{ supported: boolean, missing: string[] }} Result; `missing` names absent features.
 */
export function browserSupport( scope = globalThis ) {
	const missing = [];
	if ( typeof scope.Worker !== 'function' ) {
		missing.push( 'Web Workers' );
	}
	let wasm = false;
	try {
		wasm =
			typeof scope.WebAssembly === 'object' &&
			scope.WebAssembly.validate( EMPTY_MODULE );
	} catch {
		wasm = false;
	}
	if ( ! wasm ) {
		missing.push( 'WebAssembly' );
	}
	if ( typeof scope.fetch !== 'function' ) {
		missing.push( 'fetch' );
	}
	return { supported: missing.length === 0, missing };
}
