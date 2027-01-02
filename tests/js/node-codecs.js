import fs from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';

import { createCodecs } from '../../src/codecs';
import manifest from '../../src/codecs/manifest.json';

const require = createRequire( import.meta.url );
const paths = [ path.resolve( import.meta.dirname, '../../src/codecs' ) ];

/**
 * Codecs that compile WASM straight from node_modules.
 *
 * @return {Object} createCodecs() result.
 */
export const nodeCodecs = () =>
	createCodecs( ( file ) =>
		WebAssembly.compile(
			fs.readFileSync( require.resolve( manifest[ file ], { paths } ) )
		)
	);
