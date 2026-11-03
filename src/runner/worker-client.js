/**
 * Promise wrapper around the codec worker (stage 2 contract v1).
 */

/**
 * @param {Object}        config
 * @param {string}        config.workerUrl URL of build/optimize-worker.js.
 * @param {string}        config.codecBase URL of build/codecs/.
 * @param {typeof Worker} [config.Worker]  Worker constructor (tests).
 * @return {{ optimize: (source: ArrayBuffer, options: Object) => Promise<Object>, terminate: () => void }} Client.
 */
export function createWorkerClient( {
	workerUrl,
	codecBase,
	Worker = globalThis.Worker,
} ) {
	let worker = null;
	let nextId = 0;
	const pending = new Map();

	const failAll = ( error ) => {
		for ( const { reject } of pending.values() ) {
			reject( error );
		}
		pending.clear();
	};

	const start = () => {
		worker = new Worker( workerUrl );
		worker.addEventListener( 'message', ( { data } ) => {
			const entry = pending.get( data?.id );
			if ( entry ) {
				pending.delete( data.id );
				entry.resolve( data );
			}
		} );
		worker.addEventListener( 'error', ( event ) => {
			// A crashed worker (e.g. out of memory) is replaced on next use.
			failAll( new Error( event.message || 'Worker error' ) );
			worker.terminate();
			worker = null;
		} );
	};

	return {
		/**
		 * @param {ArrayBuffer} source  Image bytes (transferred).
		 * @param {Object}      options Worker options.
		 * @return {Promise<Object>} Worker result; `output` is an ArrayBuffer.
		 */
		optimize( source, options ) {
			if ( ! worker ) {
				start();
			}
			const id = ++nextId;
			return new Promise( ( resolve, reject ) => {
				pending.set( id, { resolve, reject } );
				worker.postMessage(
					{ type: 'optimize', id, source, codecBase, options },
					[ source ]
				);
			} );
		},
		terminate() {
			worker?.terminate();
			worker = null;
			failAll( new Error( 'Worker terminated' ) );
		},
	};
}
