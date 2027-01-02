/**
 * The plugin's own search (src/worker/search.js) against fixed numbers, on
 * whole files: time, size and score of each. Prints JSON lines.
 *
 *   npx rolldown notes/measurements/perceptual/search.mjs --platform node --format esm --dir <work>/search
 *   node <work>/search/search.js high <files>     (or medium, low, or fixed)
 */
import fs from 'node:fs';
import { targetScore } from '../../../src/worker/levels.js';
import { optimize } from '../../../src/worker/pipeline.js';
import { codecs, prepare, readJpeg } from './setup.mjs';

const level = process.argv[ 2 ] === 'fixed' ? null : process.argv[ 2 ];
let encodes = 0;
// What the last size of each image found, as the runner passes it on.
const hints = {};
const counted = { ...codecs };
for ( const name of [ 'jpeg', 'encodeWebp' ] ) {
	counted[ name ] = ( ...args ) => {
		encodes++;
		return codecs[ name ]( ...args );
	};
}
for ( const file of process.argv.slice( 3 ) ) {
	const source = new Uint8Array( fs.readFileSync( file ) );
	encodes = 0;
	const name = file.split( '/' ).pop().replace( '.jpg', '' ),
		image = name.split( '-' )[ 0 ];
	const r = await optimize(
		source,
		{ level, hints: hints[ image ], targets: [ 'webp' ] },
		counted
	);
	if ( ! process.env.NO_HINTS ) {
		hints[ image ] = {
			jpeg: r.encoding,
			webp: r.versions.webp.encoding,
		};
	}
	const pixels = await readJpeg( file ),
		whole = await prepare( pixels ),
		row = {
			name,
			level,
			ms: Math.round( r.elapsedMs ),
			encodes,
			target: targetScore( level ?? 'high', r.width, r.height ),
			source: source.length,
			outcome: r.outcome,
			reason: r.reason ?? r.versions?.webp.reason,
		};
	for ( const [ f, v ] of [
		[ 'jpeg', r ],
		[ 'webp', r.versions.webp ],
	] ) {
		const out =
			v.output ??
			// Not kept: make it again, to score it.
			( v.encoding &&
				( f === 'jpeg'
					? await codecs.jpeg( null, {
							quality: v.encoding.quality,
							pixels,
						} )
					: await codecs.encodeWebp( pixels, v.encoding ) ) );
		row[ f ] = {
			...v.encoding,
			bytes: v.outputBytes,
			kept: Boolean( v.output ),
			real: out && whole.score( await codecs.decode( out, f ) ),
		};
	}
	console.log( JSON.stringify( row ) );
}
