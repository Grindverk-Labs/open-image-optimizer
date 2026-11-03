/* global self */
/**
 * Codec worker. Messages:
 * - { type: 'optimize', id, mime, source: ArrayBuffer, options, codecBase }
 *   → { type: 'result', id, output: ArrayBuffer, elapsedMs }
 *   → { type: 'error', id, message }
 */
import { optimizers } from '../codecs';

self.addEventListener( 'message', async ( { data } ) => {
	if ( data?.type !== 'optimize' ) {
		return;
	}
	const { id, mime, source, options, codecBase } = data;
	const started = performance.now();
	try {
		const optimize = optimizers[ mime ];
		if ( ! optimize ) {
			throw new Error( `Unsupported type: ${ mime }` );
		}
		const output = await optimize( source, options || {}, codecBase );
		self.postMessage(
			{
				type: 'result',
				id,
				output,
				elapsedMs: performance.now() - started,
			},
			[ output ]
		);
	} catch ( error ) {
		self.postMessage( {
			type: 'error',
			id,
			message: String( error?.message || error ),
		} );
	}
} );
