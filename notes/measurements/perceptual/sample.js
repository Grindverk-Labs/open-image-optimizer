/**
 * Joins evenly spread square tiles of an image into one smaller image. Tiles
 * start on multiples of 16 pixels, so JPEG blocks stay where they were.
 *
 * @param {ImageData} pixels
 * @param {number}    tile   Tile side in pixels, a multiple of 16.
 * @param {number}    across Tiles per row and per column.
 * @return {ImageData} The sample, or `pixels` when it isn't clearly smaller.
 */
export function sample( pixels, tile, across ) {
	const { width, height, data } = pixels;
	const cols = Math.min( across, Math.floor( width / tile ) );
	const rows = Math.min( across, Math.floor( height / tile ) );
	if (
		cols < 1 ||
		rows < 1 ||
		cols * rows * tile * tile > 0.7 * width * height
	) {
		return pixels;
	}
	const out = new Uint8ClampedArray( cols * rows * tile * tile * 4 );
	const start = ( i, n, size ) =>
		Math.floor( ( ( ( i + 0.5 ) * size ) / n - tile / 2 ) / 16 ) * 16;
	for ( let r = 0; r < rows; r++ ) {
		for ( let c = 0; c < cols; c++ ) {
			const x = Math.max( 0, start( c, cols, width ) );
			const y = Math.max( 0, start( r, rows, height ) );
			for ( let line = 0; line < tile; line++ ) {
				const from = ( ( y + line ) * width + x ) * 4;
				out.set(
					data.subarray( from, from + tile * 4 ),
					( ( r * tile + line ) * cols + c ) * tile * 4
				);
			}
		}
	}
	return new ImageData( out, cols * tile, rows * tile );
}
