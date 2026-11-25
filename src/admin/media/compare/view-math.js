/**
 * Geometry of the compare view, shared by every pane.
 *
 * A view is { scale, x, y }: the image's top-left corner sits at (x, y) in
 * the pane, drawn at `scale` (1 is 100%: one image pixel per CSS pixel).
 * Images and panes are { width, height }.
 */

export const MAX_SCALE = 16;

/** Where the zoom buttons stop: 25% to 1600%. */
export const ZOOM_STEPS = [ 0.25, 0.5, 1, 2, 4, 8, 16 ];

// Scales this close count as equal, so a step from 99.99% lands on 200%.
const NEAR = 1e-3;

/**
 * @param {Object} image
 * @param {Object} pane
 * @return {number} The scale that shows the whole image, never above 100%.
 */
export function fitScale( image, pane ) {
	if ( ! image.width || ! image.height || ! pane.width || ! pane.height ) {
		return 1;
	}
	return Math.min( pane.width / image.width, pane.height / image.height, 1 );
}

/**
 * @param {number} offset   Position of the image's edge.
 * @param {number} length   Drawn length of the image.
 * @param {number} paneSize Length of the pane.
 * @return {number} Inside the pane when the image is shorter, else no gap at
 *                  either end. A shorter image is not centered here, so that
 *                  zooming keeps the pixel under the pointer (see fitView).
 */
function clampAxis( offset, length, paneSize ) {
	const lower = Math.min( 0, paneSize - length );
	const upper = Math.max( 0, paneSize - length );
	return Math.min( upper, Math.max( lower, offset ) );
}

/**
 * @param {number} scale
 * @param {Object} image
 * @param {Object} pane
 * @return {number} The scale, between Fit and MAX_SCALE.
 */
export function clampScale( scale, image, pane ) {
	return Math.min( MAX_SCALE, Math.max( fitScale( image, pane ), scale ) );
}

/**
 * @param {Object} view
 * @param {Object} image
 * @param {Object} pane
 * @return {Object} The view with its scale in range and the image in the pane.
 */
export function clampView( view, image, pane ) {
	const scale = clampScale( view.scale, image, pane );
	return {
		scale,
		x: clampAxis( view.x, image.width * scale, pane.width ),
		y: clampAxis( view.y, image.height * scale, pane.height ),
	};
}

/**
 * @param {Object} image
 * @param {Object} pane
 * @return {Object} The whole image, centered.
 */
export function fitView( image, pane ) {
	const scale = fitScale( image, pane );
	return {
		scale,
		x: ( pane.width - image.width * scale ) / 2,
		y: ( pane.height - image.height * scale ) / 2,
	};
}

/**
 * @param {Object} view
 * @param {Object} image
 * @param {Object} pane
 * @return {boolean} The view is at Fit.
 */
export const isFitted = ( view, image, pane ) =>
	Math.abs( view.scale - fitScale( image, pane ) ) < NEAR * view.scale;

/**
 * Zooms keeping one point of the pane over the same image pixel.
 *
 * @param {Object} view
 * @param {number} scale Wanted scale, clamped.
 * @param {Object} point { x, y } in the pane.
 * @param {Object} image
 * @param {Object} pane
 * @return {Object} The new view.
 */
export function zoomAt( view, scale, point, image, pane ) {
	const next = clampScale( scale, image, pane );
	// Back at Fit, the whole image, centered again.
	if ( isFitted( { scale: next }, image, pane ) ) {
		return fitView( image, pane );
	}
	const imageX = ( point.x - view.x ) / view.scale;
	const imageY = ( point.y - view.y ) / view.scale;
	return clampView(
		{
			scale: next,
			x: point.x - imageX * next,
			y: point.y - imageY * next,
		},
		image,
		pane
	);
}

/**
 * @param {Object} pane
 * @return {Object} The pane's center.
 */
export const center = ( pane ) => ( { x: pane.width / 2, y: pane.height / 2 } );

/**
 * @param {Object} view
 * @param {number} dx
 * @param {number} dy
 * @param {Object} image
 * @param {Object} pane
 * @return {Object} The view moved by (dx, dy), kept in the pane. Only a
 *                  direction where the image is larger than the pane moves.
 */
export function panBy( view, dx, dy, image, pane ) {
	const moves = ( length, paneSize ) => length * view.scale > paneSize;
	return clampView(
		{
			...view,
			x: view.x + ( moves( image.width, pane.width ) ? dx : 0 ),
			y: view.y + ( moves( image.height, pane.height ) ? dy : 0 ),
		},
		image,
		pane
	);
}

/**
 * @param {number} scale     Current scale.
 * @param {number} direction 1 to zoom in, -1 to zoom out.
 * @param {number} fit       Fit scale, the lowest.
 * @return {number} The next of ZOOM_STEPS that way, or Fit, or MAX_SCALE.
 */
export function stepScale( scale, direction, fit ) {
	if ( direction > 0 ) {
		return (
			ZOOM_STEPS.find( ( step ) => step > scale * ( 1 + NEAR ) ) ??
			MAX_SCALE
		);
	}
	const lower = ZOOM_STEPS.filter( ( step ) => step < scale * ( 1 - NEAR ) );
	return Math.max( lower.length ? lower[ lower.length - 1 ] : fit, fit );
}

// WheelEvent.deltaMode: pixels, lines, pages.
const DELTA_UNIT = [ 1, 15, 300 ];

/**
 * A wheel turn or trackpad pinch (which browsers report as a wheel event
 * with ctrlKey) zooms smoothly; scrolling down zooms out.
 *
 * @param {number}  scale
 * @param {Object}  event           A WheelEvent, or its fields.
 * @param {number}  event.deltaY
 * @param {number}  event.deltaMode
 * @param {boolean} event.ctrlKey
 * @return {number} The new scale, before clamping.
 */
export function wheelScale( scale, { deltaY, deltaMode, ctrlKey } ) {
	const pixels = deltaY * ( DELTA_UNIT[ deltaMode ] ?? 1 );
	return scale * Math.exp( -pixels / ( ctrlKey ? 100 : 300 ) );
}

/**
 * Keeps the view when the pane changes size: at Fit it fits again,
 * otherwise the image pixel at the pane's center stays there.
 *
 * @param {Object} view
 * @param {Object} image
 * @param {Object} from  Old pane.
 * @param {Object} to    New pane.
 * @return {Object} The view for the new pane.
 */
export function resizeView( view, image, from, to ) {
	if ( isFitted( view, image, from ) ) {
		return fitView( image, to );
	}
	const imageX = ( from.width / 2 - view.x ) / view.scale;
	const imageY = ( from.height / 2 - view.y ) / view.scale;
	return clampView(
		{
			scale: view.scale,
			x: to.width / 2 - imageX * view.scale,
			y: to.height / 2 - imageY * view.scale,
		},
		image,
		to
	);
}

/**
 * The split slider's keys (WAI-ARIA slider pattern).
 *
 * @param {number} value Position, 0 to 100.
 * @param {string} key   KeyboardEvent.key.
 * @return {?number} The new position, or null for other keys.
 */
export function splitForKey( value, key ) {
	const moves = {
		ArrowLeft: -1,
		ArrowDown: -1,
		ArrowRight: 1,
		ArrowUp: 1,
		PageDown: -10,
		PageUp: 10,
		Home: -100,
		End: 100,
	};
	if ( ! ( key in moves ) ) {
		return null;
	}
	return Math.min( 100, Math.max( 0, value + moves[ key ] ) );
}

/**
 * The image pane's zoom keys (KeyboardEvent.key): zoom in, zoom out, Fit
 * and 100%. Only the pane takes them; the split divider stops them.
 */
export const ZOOM_KEYS = {
	'+': 'in',
	'=': 'in',
	'-': 'out',
	0: 'fit',
	1: 'actual',
};
