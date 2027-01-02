/**
 * Size and score of each file at many qualities, whole and from sample areas.
 * Prints JSON lines. Bundle and run it like scheme.mjs, with files to read.
 */
import { codecs, encode, prepare, readJpeg, sample } from './setup.mjs';

const QS = [ 40, 50, 60, 65, 70, 75, 80, 82, 85, 90, 95 ];
const LAYOUTS = [
	[ 128, 4 ],
	[ 256, 3 ],
	[ 256, 4 ],
];
for ( const file of process.argv.slice( 2 ) ) {
	const name = file.split( '/' ).pop().replace( '.jpg', '' );
	const px = await readJpeg( file );
	const ref = await prepare( px );
	const samples = LAYOUTS.map( ( l ) => sample( px, ...l ) ),
		sref = await Promise.all(
			samples.map( async ( s ) => ( s === px ? ref : prepare( s ) ) )
		);
	for ( const format of [ 'jpeg', 'webp' ] ) {
		for ( const q of QS ) {
			const bytes = await encode( format, px, q ),
				d = await codecs.decode( bytes, format );
			const row = {
				name,
				w: px.width,
				h: px.height,
				format,
				q,
				bytes: bytes.length,
				s2: ref.score( d ),
			};
			row.sampled = [];
			for ( let i = 0; i < samples.length; i++ ) {
				row.sampled.push(
					samples[ i ] === px
						? row.s2
						: sref[ i ].score(
								await codecs.decode(
									await encode( format, samples[ i ], q ),
									format
								)
							)
				);
			}
			console.log( JSON.stringify( row ) );
		}
	}
}
