/* global Worker, createImageBitmap */
/* eslint-disable no-console */
/**
 * TEMPORARY: exercises every codec in the worker from wp-admin.
 * Remove before merging feat/scaffold.
 */
const { workerUrl, codecBase, fixtures } = window.openOptimizerWorker;
const root = document.getElementById( 'open-optimizer-spike' );

root.innerHTML = `
	<p><label><input type="file" id="oo-files" multiple accept="image/jpeg,image/png,image/webp"> Choose JPEG, PNG, or WebP files</label></p>
	<p><label><input type="checkbox" id="oo-lossy"> Lossy PNG</label>
	<button type="button" class="button" id="oo-fixtures">Run fixtures</button></p>
	<table class="widefat striped"><thead><tr>
		<th>File</th><th>Type</th><th>Before</th><th>After</th><th>Saved</th><th>Dimensions</th><th>ms</th><th>Status</th>
	</tr></thead><tbody id="oo-results"></tbody></table>`;

const worker = new Worker( workerUrl );
const pending = new Map();
worker.addEventListener( 'message', ( { data } ) => {
	pending.get( data.id )?.( data );
	pending.delete( data.id );
} );
worker.addEventListener( 'error', ( e ) => console.error( 'worker error', e ) );

const run = ( id, source, options ) =>
	new Promise( ( resolve ) => {
		pending.set( id, resolve );
		worker.postMessage(
			{ type: 'optimize', id, source, options, codecBase },
			[ source ]
		);
	} );

const dims = async ( blob ) => {
	const bitmap = await createImageBitmap( blob, {
		imageOrientation: 'none',
	} );
	const result = `${ bitmap.width }×${ bitmap.height }`;
	bitmap.close();
	return result;
};

let id = 0;
const process = async ( files ) => {
	const tbody = document.getElementById( 'oo-results' );
	const lossy = document.getElementById( 'oo-lossy' ).checked;
	for ( const file of files ) {
		const row = tbody.insertRow();
		const cells = Array.from( { length: 8 }, () => row.insertCell() );
		cells[ 0 ].textContent = file.name;
		cells[ 1 ].textContent = file.type;
		cells[ 2 ].textContent = file.size.toLocaleString();
		cells[ 7 ].textContent = 'working…';
		const reply = await run( ++id, await file.arrayBuffer(), {
			pngLossy: lossy,
		} );
		cells[ 6 ].textContent = Math.round( reply.elapsedMs || 0 );
		if ( reply.outcome !== 'optimized' ) {
			cells[ 3 ].textContent = reply.outputBytes
				? reply.outputBytes.toLocaleString()
				: '';
			cells[ 7 ].textContent = `${ reply.outcome }: ${ reply.reason }${
				reply.detail ? ` (${ reply.detail })` : ''
			}`;
			continue;
		}
		const out = new Blob( [ reply.output ], { type: file.type } );
		const [ before, after ] = await Promise.all( [
			dims( file ),
			dims( out ),
		] );
		cells[ 3 ].textContent = out.size.toLocaleString();
		cells[ 4 ].textContent = `${ ( 100 * ( 1 - out.size / file.size ) ).toFixed( 1 ) }%`;
		cells[ 5 ].textContent =
			before === after ? after : `${ before } → ${ after } MISMATCH`;
		cells[ 7 ].textContent = 'optimized';
	}
	window.ooSpikeDone = true;
};

document
	.getElementById( 'oo-files' )
	.addEventListener( 'change', ( event ) => process( event.target.files ) );
document
	.getElementById( 'oo-fixtures' )
	.addEventListener( 'click', async () => {
		window.ooSpikeDone = false;
		const files = await Promise.all(
			fixtures.map( async ( url ) => {
				const blob = await ( await fetch( url ) ).blob();
				const type = {
					gif: 'image/gif',
					jpg: 'image/jpeg',
					png: 'image/png',
					webp: 'image/webp',
				}[ url.split( '.' ).pop() ];
				return new File( [ blob ], url.split( '/' ).pop(), { type } );
			} )
		);
		process( files );
	} );
