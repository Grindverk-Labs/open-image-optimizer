/**
 * Loads the SSIMULACRA2 WebAssembly (see metric/) and wraps it for RGBA pixels.
 *
 * @param {WebAssembly.Module} module
 * @return {Promise<Object>} `prepare( pixels, alpha )` and `memory()`.
 */
export async function createMetric( module ) {
	const { exports: wasm } = await WebAssembly.instantiate( module, {} );
	const put = ( { data } ) => {
		const ptr = wasm.alloc( data.length );
		new Uint8Array( wasm.memory.buffer, ptr, data.length ).set( data );
		return ptr;
	};
	return {
		memory: () => wasm.memory.buffer.byteLength,
		prepare( pixels, alpha = false ) {
			const size = pixels.data.length;
			const source = put( pixels );
			const ref = wasm.reference(
				source,
				pixels.width,
				pixels.height,
				alpha
			);
			wasm.dealloc( source, size );
			if ( ! ref ) {
				throw new Error( 'The metric could not read the original' );
			}
			return {
				score( other, strip = 0 ) {
					const ptr = put( other );
					const score = wasm.compare( ref, ptr, alpha, strip );
					wasm.dealloc( ptr, size );
					return score;
				},
				free: () => wasm.reference_free( ref ),
			};
		},
	};
}
