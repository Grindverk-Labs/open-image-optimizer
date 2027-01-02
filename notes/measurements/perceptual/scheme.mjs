/**
 * One search per photo, on its 1024 px size, and the other sizes' quality
 * derived from it. Prints JSON lines: time, then bytes and score per file.
 *
 *   npx rolldown notes/measurements/perceptual/scheme.mjs --platform node --format esm --dir <work>/scheme
 *   METRIC=<work>/metric.wasm node <work>/scheme/scheme.js <folder> 00 01 ...
 *
 * The folder holds <id>-300.jpg, -768, -1024, -1536 and -2560, made by
 * WordPress's image editor at its default quality.
 */
import fs from 'node:fs';
import { codecs, encode as enc, prepare, readJpeg } from './setup.mjs';
const DIR = process.argv[ 2 ],
	START = {
		jpeg: { 70: 66, 75: 73, 80: 78 },
		webp: { 70: 67, 75: 78, 80: 86 },
	},
	STEP = { jpeg: 0.55, webp: 0.75 };
// Quality offset from the 1024 px size, by size in px.
const OFF = {
	jpeg: {
		300: { 70: -6, 75: -3, 80: -1 },
		2560: { 70: 0.5, 75: 0, 80: 0.5 },
	},
	webp: { 300: { 70: -11.5, 75: -7, 80: -4 }, 2560: { 70: 6, 75: 3, 80: 3 } },
};
const offset = ( f, t, px ) =>
	px < 1024
		? ( OFF[ f ][ 300 ][ t ] * Math.log2( 1024 / px ) ) /
			Math.log2( 1024 / 300 )
		: ( OFF[ f ][ 2560 ][ t ] * Math.log2( px / 1024 ) ) / Math.log2( 2.5 );
const clamp = ( q ) => Math.round( Math.max( 50, Math.min( 92, q ) ) );
for ( const id of process.argv.slice( 3 ) ) {
	const files = [ 300, 768, 1024, 1536, 2560 ]
		.map( ( s ) => [ s, `${ DIR }/${ id }-${ s }.jpg` ] )
		.filter( ( [ , f ] ) => fs.existsSync( f ) );
	if ( files.length < 3 ) {
		continue;
	}
	const px = {};
	let now = 0,
		t = performance.now();
	const today = {};
	for ( const [ s, f ] of files ) {
		px[ s ] = await readJpeg( f );
		today[ s ] = {
			jpeg: await enc( 'jpeg', px[ s ], 82 ),
			webp: await enc( 'webp', px[ s ], 80 ),
		};
	}
	now = performance.now() - t;
	const refs = {};
	for ( const s of Object.keys( px ) ) {
		refs[ s ] = await prepare( px[ s ] );
	}
	const score = async ( s, f, b ) =>
		refs[ s ].score( await codecs.decode( b, f ) );
	for ( const s of Object.keys( px ) ) {
		for ( const f of [ 'jpeg', 'webp' ] ) {
			console.log(
				JSON.stringify( {
					id,
					s: +s,
					f,
					t: 0,
					q: f === 'jpeg' ? 82 : 80,
					bytes: today[ s ][ f ].length,
					s2: await score( s, f, today[ s ][ f ] ),
				} )
			);
		}
	}
	for ( const target of [ 70, 75, 80 ] ) {
		t = performance.now();
		const anchor = px[ 1024 ],
			ref = await prepare( anchor ),
			found = {};
		for ( const f of [ 'jpeg', 'webp' ] ) {
			const q0 = START[ f ][ target ],
				a = ref.score(
					await codecs.decode( await enc( f, anchor, q0 ), f )
				);
			const q1 = clamp( q0 + ( target - a ) / STEP[ f ] );
			let q = q1;
			if ( Math.abs( q1 - q0 ) > 1 ) {
				const b = ref.score(
					await codecs.decode( await enc( f, anchor, q1 ), f )
				);
				const k = ( b - a ) / ( q1 - q0 );
				q = q1 + ( target - b ) / Math.max( 0.3, k );
			}
			found[ f ] = q;
		}
		const search = performance.now() - t;
		console.log(
			JSON.stringify( {
				id,
				target,
				now,
				search,
				mp: Object.values( px ).reduce(
					( n, p ) => n + ( p.width * p.height ) / 1e6,
					0
				),
			} )
		);
		for ( const s of Object.keys( px ) ) {
			for ( const f of [ 'jpeg', 'webp' ] ) {
				const q = clamp( found[ f ] + offset( f, target, +s ) );
				const b = await enc( f, px[ s ], q );
				console.log(
					JSON.stringify( {
						id,
						s: +s,
						f,
						t: target,
						q,
						bytes: b.length,
						s2: await score( s, f, b ),
					} )
				);
			}
		}
	}
}
