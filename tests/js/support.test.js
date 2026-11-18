import { describe, expect, it } from 'vitest';

import { browserSupport, slowEngine } from '../../src/runner/support';

describe( 'browserSupport', () => {
	it( 'passes with Worker, WebAssembly and fetch', () => {
		const scope = {
			Worker: function Worker() {},
			WebAssembly,
			fetch: () => {},
		};
		expect( browserSupport( scope ) ).toEqual( {
			supported: true,
			missing: [],
		} );
	} );

	it( 'names what is missing', () => {
		expect( browserSupport( { fetch: () => {} } ) ).toEqual( {
			supported: false,
			missing: [ 'Web Workers', 'WebAssembly' ],
		} );
	} );

	it( 'treats a throwing WebAssembly as missing', () => {
		const scope = {
			Worker: function Worker() {},
			fetch: () => {},
			WebAssembly: {
				validate() {
					throw new Error( 'disabled' );
				},
			},
		};
		expect( browserSupport( scope ).missing ).toEqual( [ 'WebAssembly' ] );
	} );
} );

describe( 'slowEngine', () => {
	const MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)';
	const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)';
	const WEBKIT = 'AppleWebKit/605.1.15 (KHTML, like Gecko)';
	const BLINK = 'AppleWebKit/537.36 (KHTML, like Gecko)';

	it.each( [
		[
			'Safari on macOS',
			`${ MAC } ${ WEBKIT } Version/27.2 Safari/605.1.15`,
		],
		[
			'Safari on iPhone',
			`${ IPHONE } ${ WEBKIT } Version/18.0 Mobile/15E148 Safari/604.1`,
		],
		[
			'Chrome on iPhone',
			`${ IPHONE } ${ WEBKIT } CriOS/157.0.0.0 Mobile/15E148 Safari/604.1`,
		],
		[
			'Firefox on iPhone',
			`${ IPHONE } ${ WEBKIT } FxiOS/150.0 Mobile/15E148 Safari/605.1.15`,
		],
	] )( 'flags %s', ( name, userAgent ) => {
		expect( slowEngine( userAgent ) ).toBe( true );
	} );

	it.each( [
		[
			'Chrome on macOS',
			`${ MAC } ${ BLINK } Chrome/157.0.0.0 Safari/537.36`,
		],
		[
			'Edge on Windows',
			`Mozilla/5.0 (Windows NT 10.0; Win64; x64) ${ BLINK } Chrome/157.0.0.0 Safari/537.36 Edg/157.0.0.0`,
		],
		[
			'Chrome on Android',
			`Mozilla/5.0 (Linux; Android 10; K) ${ BLINK } Chrome/157.0.0.0 Mobile Safari/537.36`,
		],
		[
			'Firefox on macOS',
			'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:157.0) Gecko/20100101 Firefox/157.0',
		],
	] )( 'does not flag %s', ( name, userAgent ) => {
		expect( slowEngine( userAgent ) ).toBe( false );
	} );
} );
