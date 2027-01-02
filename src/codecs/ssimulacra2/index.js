/**
 * SSIMULACRA2: how much a copy looks like its original, by a model of human
 * vision. 100 is identical, 90 can't be told apart, 70 is a small visible
 * loss. build.sh makes the WebAssembly from the Rust library fast-ssim2.
 *
 * Memory is about 107 MB per megapixel and is never given back, so make a
 * new one for each image and let it go afterwards.
 *
 * @param {WebAssembly.Module} module
 * @param {ImageData}          original
 * @param {boolean}            [alpha]  Whether transparency counts.
 * @return {Promise<(copy: ImageData) => number>} Scores a copy of the same size.
 */
export async function createScorer( module, original, alpha = false ) {
	const { exports: wasm } = await WebAssembly.instantiate( module, {} );
	const { data, width, height } = original;
	const put = ( bytes ) => {
		const ptr = wasm.alloc( bytes.length );
		new Uint8Array( wasm.memory.buffer, ptr, bytes.length ).set( bytes );
		return ptr;
	};
	const source = put( data );
	const reference = wasm.reference( source, width, height, alpha );
	wasm.dealloc( source, data.length );
	if ( ! reference ) {
		throw new Error( `No score possible at ${ width }×${ height }` );
	}
	return ( copy ) => {
		if ( copy.width !== width || copy.height !== height ) {
			throw new Error( 'The copy has another size than the original' );
		}
		const ptr = put( copy.data );
		const score = wasm.compare( reference, ptr, alpha, 0 );
		wasm.dealloc( ptr, data.length );
		if ( Number.isNaN( score ) ) {
			throw new Error( 'The copy could not be scored' );
		}
		return score;
	};
}
