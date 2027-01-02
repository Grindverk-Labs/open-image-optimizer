/**
 * The plugin's codecs and the metric, for the scripts here. Run
 * from the plugin's root. METRIC is the file metric/build.sh makes.
 */
import fs from 'node:fs';
import { createRequire } from 'node:module';

import { createCodecs } from '../../../src/codecs/index.js';
import manifest from '../../../src/codecs/manifest.json';
import { createMetric } from './metric.js';

export { sample } from './sample.js';

const require = createRequire( process.cwd() + '/package.json' );
globalThis.ImageData ??= class {
	constructor( data, width, height ) {
		Object.assign( this, { data, width, height } );
	}
};

const compile = ( file ) => WebAssembly.compile( fs.readFileSync( file ) );
export const codecs = createCodecs( ( file ) =>
	compile( require.resolve( manifest[ file ] ) )
);
const module = await compile( process.env.METRIC );

/**
 * A fresh metric per image, so its memory goes away with it.
 * @param pixels
 */
export const prepare = async ( pixels ) =>
	( await createMetric( module ) ).prepare( pixels );

export const encode = ( format, pixels, quality ) =>
	format === 'jpeg'
		? codecs.jpeg( null, { quality, pixels } )
		: codecs.encodeWebp( pixels, { quality } );

export const readJpeg = ( file ) =>
	codecs.decode( new Uint8Array( fs.readFileSync( file ) ), 'jpeg' );
