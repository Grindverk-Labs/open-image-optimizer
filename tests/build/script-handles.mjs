/**
 * Fails when a built script depends on a script handle that WordPress 6.6,
 * the oldest version the plugin supports, doesn't register. Runs after the
 * build (bin/check build).
 */
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve( import.meta.dirname, '../..' );
const known = new Set(
	JSON.parse(
		readFileSync(
			path.join( ROOT, 'tests/fixtures/wp-6.6-script-handles.json' ),
			'utf8'
		)
	).handles
);

const assets = readdirSync( path.join( ROOT, 'build' ) ).filter( ( name ) =>
	name.endsWith( '.asset.php' )
);
if ( ! assets.length ) {
	console.error( 'script-handles: no build/*.asset.php; build first.' );
	process.exit( 1 );
}

let failed = false;
for ( const name of assets ) {
	const source = readFileSync( path.join( ROOT, 'build', name ), 'utf8' );
	const list = source.match( /'dependencies'\s*=>\s*array\(([^)]*)\)/ );
	const handles = list ? [ ...list[ 1 ].matchAll( /'([^']+)'/g ) ] : [];
	for ( const [ , handle ] of handles ) {
		if ( ! known.has( handle ) ) {
			console.error(
				`script-handles: build/${ name } needs '${ handle }', which WordPress 6.6 does not register.`
			);
			failed = true;
		}
	}
}
process.exit( failed ? 1 : 0 );
