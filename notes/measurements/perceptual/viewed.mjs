/**
 * Score of each file at many qualities, pixel for pixel and as seen at half
 * size (a large file on a dense screen, or shown smaller than its pixels).
 * Prints JSON lines. Bundle and run it like scheme.mjs, with files to read.
 */
import { codecs, encode, prepare, readJpeg } from './setup.mjs';

const QS = [ 20, 30, 40, 50, 60, 70, 80, 88 ];

/**
 * Half the width and height, each pixel the average of four.
 *
 * @param {ImageData} pixels
 * @return {ImageData} The smaller image.
 */
function half( { data, width, height } ) {
	const w = width >> 1,
		h = height >> 1,
		out = new Uint8ClampedArray( w * h * 4 );
	for ( let y = 0, o = 0; y < h; y++ ) {
		for ( let x = 0; x < w; x++ ) {
			const a = ( y * 2 * width + x * 2 ) * 4,
				b = a + width * 4;
			for ( let c = 0; c < 4; c++, o++ ) {
				out[ o ] =
					( data[ a + c ] +
						data[ a + c + 4 ] +
						data[ b + c ] +
						data[ b + c + 4 ] ) /
					4;
			}
		}
	}
	return new ImageData( out, w, h );
}

for ( const file of process.argv.slice( 2 ) ) {
	const [ id, s ] = file
		.split( '/' )
		.pop()
		.replace( '.jpg', '' )
		.split( '-' );
	const px = await readJpeg( file ),
		ref = await prepare( px ),
		seen = await prepare( half( px ) );
	for ( const f of [ 'jpeg', 'webp' ] ) {
		for ( const q of QS ) {
			const bytes = await encode( f, px, q ),
				d = await codecs.decode( bytes, f );
			console.log(
				JSON.stringify( {
					id,
					s: +s,
					f,
					q,
					bytes: bytes.length,
					s2: ref.score( d ),
					half: seen.score( half( d ) ),
				} )
			);
		}
	}
}
