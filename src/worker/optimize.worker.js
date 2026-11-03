/* global self */
/**
 * Codec worker.
 *
 * Request:  { type: 'optimize', id, source: ArrayBuffer, codecBase, options }
 * Response: { type: 'result', id, ...OptimizeResult } with `output` as a
 *           transferred ArrayBuffer when the outcome is 'optimized'.
 */
import { createCodecs } from '../codecs';
import { loadWasm } from '../codecs/wasm';
import { optimize } from './pipeline';

const codecsByBase = new Map();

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
		if ( result.output ) {
			// Send exactly the output bytes, transferring its buffer.
			const out = result.output;
			result.output =
				out.byteOffset === 0 && out.byteLength === out.buffer.byteLength
					? out.buffer
					: out.slice().buffer;
			transfer.push( result.output );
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
