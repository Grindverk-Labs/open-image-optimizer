/**
 * Compiles codec WebAssembly binaries served from the plugin's build/codecs/
 * directory. Never fetches from any other origin.
 */
const compiled = new Map();

/**
 * Many hosts serve .wasm without the application/wasm MIME type, which
 * compileStreaming() rejects, so fall back to compiling from bytes.
 *
 * @param {string} url Absolute URL of a .wasm file.
 * @return {Promise<WebAssembly.Module>} Compiled module.
 */
async function compile( url ) {
	const response = await fetch( url, { credentials: 'same-origin' } );
	if ( ! response.ok ) {
		throw new Error(
			`Codec download failed (${ response.status }): ${ url }`
		);
	}
	const type = response.headers.get( 'Content-Type' ) || '';
	if ( type.startsWith( 'application/wasm' ) ) {
		return WebAssembly.compileStreaming( response );
	}
	return WebAssembly.compile( await response.arrayBuffer() );
}

/**
 * @param {string} base Codec directory URL, with trailing slash.
 * @param {string} file .wasm file name.
 * @return {Promise<WebAssembly.Module>} Cached compiled module.
 */
export function loadWasm( base, file ) {
	const url = new URL( file, base ).href;
	if ( ! compiled.has( url ) ) {
		const pending = compile( url );
		pending.catch( () => compiled.delete( url ) );
		compiled.set( url, pending );
	}
	return compiled.get( url );
}
