import { describe, expect, it } from 'vitest';

import {
	MAX_SCALE,
	clampView,
	fitScale,
	fitView,
	isFitted,
	panBy,
	resizeView,
	splitForKey,
	stepScale,
	wheelScale,
	zoomAt,
} from '../../src/admin/media/compare/view-math';

const image = { width: 2000, height: 1000 };
const pane = { width: 800, height: 600 };

describe( 'fit', () => {
	it( 'shows the whole image, centered', () => {
		expect( fitScale( image, pane ) ).toBe( 0.4 );
		expect( fitView( image, pane ) ).toEqual( {
			scale: 0.4,
			x: 0,
			y: 100,
		} );
	} );

	it( 'never goes above 100%', () => {
		const small = { width: 200, height: 100 };
		expect( fitView( small, pane ) ).toEqual( {
			scale: 1,
			x: 300,
			y: 250,
		} );
	} );

	it( 'is 100% before anything has a size', () => {
		expect( fitScale( { width: 0, height: 0 }, pane ) ).toBe( 1 );
		expect( fitScale( image, { width: 0, height: 0 } ) ).toBe( 1 );
	} );

	it( 'knows when the view is at Fit', () => {
		expect( isFitted( fitView( image, pane ), image, pane ) ).toBe( true );
		expect( isFitted( { scale: 1, x: 0, y: 0 }, image, pane ) ).toBe(
			false
		);
	} );
} );

describe( 'clampView', () => {
	it( 'keeps the scale between Fit and the maximum', () => {
		expect(
			clampView( { scale: 0.1, x: 0, y: 0 }, image, pane ).scale
		).toBe( 0.4 );
		expect(
			clampView( { scale: 99, x: 0, y: 0 }, image, pane ).scale
		).toBe( MAX_SCALE );
	} );

	it( 'leaves no gap at the edges of a larger image', () => {
		expect(
			clampView( { scale: 1, x: 50, y: -900 }, image, pane )
		).toEqual( { scale: 1, x: 0, y: -400 } );
	} );

	it( 'keeps a shorter image inside the pane, where it is', () => {
		// 1000 px wide, 500 px high at 50%: wider than the pane, not taller.
		expect(
			clampView( { scale: 0.5, x: -100, y: 30 }, image, pane )
		).toEqual( { scale: 0.5, x: -100, y: 30 } );
		expect(
			clampView( { scale: 0.5, x: -100, y: -20 }, image, pane ).y
		).toBe( 0 );
		expect(
			clampView( { scale: 0.5, x: -100, y: 150 }, image, pane ).y
		).toBe( 100 );
	} );
} );

describe( 'zoomAt', () => {
	it( 'keeps the pixel under the point', () => {
		const view = { scale: 1, x: -600, y: -200 };
		const point = { x: 400, y: 300 };
		const next = zoomAt( view, 2, point, image, pane );
		expect( next.scale ).toBe( 2 );
		// Image pixel (1000, 500) stays at (400, 300).
		expect( ( point.x - next.x ) / next.scale ).toBe( 1000 );
		expect( ( point.y - next.y ) / next.scale ).toBe( 500 );
	} );

	it( 'keeps the pixel under the point from Fit, where the image is shorter than the pane', () => {
		// At Fit (40%) the image is 400 px high in a 600 px pane.
		const point = { x: 400, y: 150 };
		const next = zoomAt( fitView( image, pane ), 0.5, point, image, pane );
		// Image pixel (1000, 125) stays at (400, 150); not centered (y 50).
		expect( ( point.x - next.x ) / next.scale ).toBe( 1000 );
		expect( ( point.y - next.y ) / next.scale ).toBe( 125 );
		expect( next.y ).toBe( 87.5 );
	} );

	it( 'centers the image again back at Fit', () => {
		const view = { scale: 0.5, x: -100, y: 0 };
		expect( zoomAt( view, 0.3, { x: 0, y: 0 }, image, pane ) ).toEqual(
			fitView( image, pane )
		);
	} );

	it( 'clamps the scale and position', () => {
		const next = zoomAt(
			{ scale: 1, x: 0, y: 0 },
			0.01,
			{ x: 0, y: 0 },
			image,
			pane
		);
		expect( next ).toEqual( fitView( image, pane ) );
	} );
} );

describe( 'panBy', () => {
	it( 'moves only where the image is larger than the pane', () => {
		const view = { scale: 0.5, x: -100, y: 30 };
		expect( panBy( view, -50, 50, image, pane ) ).toEqual( {
			scale: 0.5,
			x: -150,
			y: 30,
		} );
	} );

	it( 'moves and stops at the edges', () => {
		const view = { scale: 1, x: -100, y: -100 };
		expect( panBy( view, -50, 20, image, pane ) ).toEqual( {
			scale: 1,
			x: -150,
			y: -80,
		} );
		expect( panBy( view, 500, -5000, image, pane ) ).toEqual( {
			scale: 1,
			x: 0,
			y: -400,
		} );
	} );
} );

describe( 'stepScale', () => {
	it( 'zooms in to the next step', () => {
		expect( stepScale( 0.4, 1, 0.4 ) ).toBe( 0.5 );
		expect( stepScale( 1, 1, 0.4 ) ).toBe( 2 );
		expect( stepScale( 0.9999, 1, 0.4 ) ).toBe( 2 );
		expect( stepScale( 16, 1, 0.4 ) ).toBe( MAX_SCALE );
	} );

	it( 'zooms out to the previous step, then Fit', () => {
		expect( stepScale( 2, -1, 0.4 ) ).toBe( 1 );
		expect( stepScale( 3, -1, 0.4 ) ).toBe( 2 );
		expect( stepScale( 0.5, -1, 0.4 ) ).toBe( 0.4 );
		expect( stepScale( 0.4, -1, 0.4 ) ).toBe( 0.4 );
		expect( stepScale( 0.3, -1, 0.1 ) ).toBe( 0.25 );
	} );
} );

describe( 'wheelScale', () => {
	it( 'zooms in when scrolling up, out when down, evenly', () => {
		const up = wheelScale( 1, { deltaY: -100, deltaMode: 0 } );
		const down = wheelScale( 1, { deltaY: 100, deltaMode: 0 } );
		expect( up ).toBeGreaterThan( 1 );
		expect( down ).toBeLessThan( 1 );
		expect( up * down ).toBeCloseTo( 1 );
	} );

	it( 'counts lines and pinches as more', () => {
		const pixels = wheelScale( 1, { deltaY: -45, deltaMode: 0 } );
		expect( wheelScale( 1, { deltaY: -3, deltaMode: 1 } ) ).toBeCloseTo(
			pixels
		);
		expect(
			wheelScale( 1, { deltaY: -45, deltaMode: 0, ctrlKey: true } )
		).toBeGreaterThan( pixels );
	} );
} );

describe( 'resizeView', () => {
	const wide = { width: 1200, height: 600 };

	it( 'fits again when it was at Fit', () => {
		expect(
			resizeView( fitView( image, pane ), image, pane, wide )
		).toEqual( fitView( image, wide ) );
	} );

	it( 'keeps the center pixel otherwise', () => {
		const view = { scale: 1, x: -600, y: -200 };
		const next = resizeView( view, image, pane, wide );
		// Pixel (1000, 500) was at the center, and still is.
		expect( ( 600 - next.x ) / next.scale ).toBe( 1000 );
		expect( ( 300 - next.y ) / next.scale ).toBe( 500 );
	} );
} );

describe( 'splitForKey', () => {
	it( 'moves by 1, 10, or to an end', () => {
		expect( splitForKey( 50, 'ArrowRight' ) ).toBe( 51 );
		expect( splitForKey( 50, 'ArrowDown' ) ).toBe( 49 );
		expect( splitForKey( 50, 'PageUp' ) ).toBe( 60 );
		expect( splitForKey( 5, 'PageDown' ) ).toBe( 0 );
		expect( splitForKey( 50, 'Home' ) ).toBe( 0 );
		expect( splitForKey( 50, 'End' ) ).toBe( 100 );
	} );

	it( 'ignores other keys', () => {
		expect( splitForKey( 50, 'a' ) ).toBeNull();
	} );
} );
