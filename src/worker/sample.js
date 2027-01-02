/* global ImageData */
/** Images up to this many pixels are used whole. */
const WHOLE = 1024 * 1024;

/** Areas per row and column, and their side in pixels. */
const ACROSS = 3;
const TILE = 256;

/**
 * Nine square areas, evenly spread over a large image and joined into one
 * small image. Scoring only those keeps time and memory flat. They start on
 * multiples of 16 pixels, so JPEG blocks stay where they were.
 *
 * @param {ImageData} pixels
 * @param {number}    [tile]   Side of an area, a multiple of 16.
 * @param {number}    [across] Areas per row and column.
 * @return {ImageData} The areas, or `pixels` itself when it is small.
 */
export function sample( pixels, tile = TILE, across = ACROSS ) {
	const { width, height, data } = pixels;
	const cols = Math.min( across, Math.floor( width / tile ) );
	const rows = Math.min( across, Math.floor( height / tile ) );
	const w = cols * tile;
	const h = rows * tile;
	if ( width * height <= WHOLE || ! w || ! h ) {
		return pixels;
	}
	const out = new Uint8ClampedArray( w * h * 4 );
	const start = ( i, n, size ) =>
		Math.max(
			0,
			Math.floor( ( ( ( i + 0.5 ) * size ) / n - tile / 2 ) / 16 ) * 16
		);
	for ( let r = 0; r < rows; r++ ) {
		const y = start( r, rows, height );
		for ( let c = 0; c < cols; c++ ) {
			const x = start( c, cols, width );
			for ( let line = 0; line < tile; line++ ) {
				const from = ( ( y + line ) * width + x ) * 4;
				out.set(
					data.subarray( from, from + tile * 4 ),
					( ( r * tile + line ) * w + c * tile ) * 4
				);
			}
		}
	}
	return new ImageData( out, w, h );
}
