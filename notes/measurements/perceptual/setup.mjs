/**
 * The plugin's codecs and the metric, for the scripts here. Run
 * from the plugin's root.
 */
import fs from 'node:fs';
import { createRequire } from 'node:module';

import { createCodecs } from '../../../src/codecs/index.js';
import manifest from '../../../src/codecs/manifest.json';

export { sample } from '../../../src/worker/sample.js';

const require = createRequire( process.cwd() + '/package.json' );
globalThis.ImageData ??= class {
	constructor( data, width, height ) {
		Object.assign( this, { data, width, height } );
	}
};

const paths = [ process.cwd() + '/src/codecs' ];
export const codecs = createCodecs( ( file ) =>
	WebAssembly.compile(
		fs.readFileSync( require.resolve( manifest[ file ], { paths } ) )
	)
);

/**
 * Prepares an original to score copies against.
 * @param pixels
 */
export const prepare = async ( pixels ) => {
	const score = await codecs.scorer( pixels, false );
	return { score };
};

export const encode = ( format, pixels, quality ) =>
	format === 'jpeg'
		? codecs.jpeg( null, { quality, pixels } )
		: codecs.encodeWebp( pixels, { quality } );

export const readJpeg = ( file ) =>
	codecs.decode( new Uint8Array( fs.readFileSync( file ) ), 'jpeg' );
