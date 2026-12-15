/* global self */
/**
 * Codec worker.
 *
 * Request:  { type: 'optimize', id, source: ArrayBuffer, codecBase, options }
 * Response: { type: 'result', id, ...OptimizeResult } with `output` as a
 *           transferred ArrayBuffer when the outcome is 'optimized', and
 *           each version's `output` the same way.
 */
import { createCodecs } from '../codecs';
import { loadWasm } from '../codecs/wasm';
import { optimize } from './pipeline';

const codecsByBase = new Map();

/**
 * @param {Uint8Array} out Output bytes.
 * @return {ArrayBuffer} Exactly those bytes, in a buffer that can be transferred.
 */
const exactBuffer = ( out ) =>
	out.byteOffset === 0 && out.byteLength === out.buffer.byteLength
		? out.buffer
		: out.slice().buffer;

const codecsFor = ( base ) => {
	if ( ! codecsByBase.has( base ) ) {
		codecsByBase.set(
			base,
			createCodecs( ( file ) => loadWasm( base, file ) )
		);
	}
	return codecsByBase.get( base );
};

self.addEventListener( 'message', async ( { data } ) => {
	if ( data?.type !== 'optimize' ) {
		return;
	}
	const { id, source, options, codecBase } = data;
	try {
		const result = await optimize(
			new Uint8Array( source ),
			options,
			codecsFor( codecBase )
		);
		const transfer = [];
		for ( const holder of [
			result,
			...Object.values( result.versions || {} ),
		] ) {
			if ( holder.output ) {
				holder.output = exactBuffer( holder.output );
				transfer.push( holder.output );
			}
		}
		self.postMessage( { type: 'result', id, ...result }, transfer );
	} catch ( error ) {
		self.postMessage( {
			type: 'result',
			id,
			outcome: 'failed',
			reason: 'worker-error',
			detail: String( error?.message || error ),
		} );
	}
} );
