/**
 * Runs the built codec worker in a real browser against every generated
 * fixture, loading WASM from the plugin's build/codecs/ directory exactly
 * as wp-admin does. Requires `npm run build` first.
 *
 * OO_SAMPLE_IMAGES=/path/to/images also runs real photos.
 */
import { expect, test } from './test.mjs';
import fs from 'node:fs';
import path from 'node:path';

import { inspect } from '../../src/formats/inspect.js';
import { collectMetadata } from '../../src/metadata/policy.js';
import { WP_PATH } from './wp.mjs';

const DEFAULT_EMBEDDED = JSON.parse(
	fs.readFileSync(
		path.resolve(
			import.meta.dirname,
			'../fixtures/default-embedded.json'
		),
		'utf8'
	)
);

const GEN = path.resolve( import.meta.dirname, '../fixtures/gen' );
const PLUGIN_SLUG = fs.existsSync(
	path.join(
		WP_PATH,
		'wp-content/plugins/open-image-optimizer/tests/e2e/worker-harness.html'
	)
)
	? 'open-image-optimizer'
	: 'open-optimizer';
const HARNESS = `/wp-content/plugins/${ PLUGIN_SLUG }/tests/e2e/worker-harness.html`;
const SAMPLES = process.env.OO_SAMPLE_IMAGES;
const SITE = new URL( process.env.WP_BASE_URL || 'http://oio.local' ).origin;

const OPTIONS = {
	quality: { jpeg: 82, webp: 80, png_lossy: 80 },
	metadata: { mode: 'keep-list', keepIcc: true, embedded: DEFAULT_EMBEDDED },
	limits: { maxBytes: 25 * 1024 * 1024, maxMegapixels: 24 },
};

/** Expected outcome per fixture; anything unlisted must be optimized or not-smaller. */
const SKIPS = {
	'cmyk.jpg': 'cmyk',
	'animated.png': 'animated',
	'animated.webp': 'animated',
	'not-supported.gif': 'unsupported-format',
};

test.describe( 'codec worker in the browser', () => {
	test.describe.configure( { timeout: 5 * 60 * 1000 } );
	// The harness ships with a checkout of the plugin, not with the release zip.
	test.skip(
		! fs.existsSync(
			path.join(
				WP_PATH,
				'wp-content/plugins',
				PLUGIN_SLUG,
				'tests/e2e/worker-harness.html'
			)
		),
		'Needs the plugin checkout (tests/) on the site.'
	);
	const offsite = [];

	test.beforeEach( async ( { page } ) => {
		page.on( 'request', ( r ) => {
			const url = new URL( r.url() );
			if ( ! [ 'http:', 'https:' ].includes( url.protocol ) ) {
				return;
			}
			if ( url.origin !== SITE ) {
				offsite.push( r.url() );
			}
		} );
		await page.goto( HARNESS );
		await page.waitForFunction( () => window.harnessReady );
	} );

	const run = ( page, bytes, options = OPTIONS ) =>
		page.evaluate(
			( [ b64, opts ] ) => window.optimizeInWorker( b64, opts ),
			[ Buffer.from( bytes ).toString( 'base64' ), options ]
		);
	const displaySize = ( page, bytes ) =>
		page.evaluate(
			( b64 ) => window.displaySize( b64, '' ),
			Buffer.from( bytes ).toString( 'base64' )
		);

	for ( const name of fs.readdirSync( GEN ).sort() ) {
		test( name, async ( { page } ) => {
			const source = new Uint8Array(
				fs.readFileSync( path.join( GEN, name ) )
			);
			const result = await run( page, source );

			if ( SKIPS[ name ] ) {
				expect( result ).toMatchObject( {
					outcome: 'skipped',
					reason: SKIPS[ name ],
				} );
				return;
			}
			expect( [ 'optimized', 'skipped' ] ).toContain( result.outcome );
			if ( result.outcome === 'skipped' ) {
				expect( result.reason ).toBe( 'not-smaller' );
				return;
			}

			const output = new Uint8Array(
				Buffer.from( result.output, 'base64' )
			);
			expect( output.length ).toBeLessThan( source.length );
			// Same format and pixel size by header, and the browser shows it the same way.
			expect( inspect( output ) ).toMatchObject( {
				format: inspect( source ).format,
				width: inspect( source ).width,
				height: inspect( source ).height,
			} );
			expect( result.outputDisplay ).toEqual(
				await displaySize( page, source )
			);
			// No GPS survives the default keep list.
			const { report } = await collectMetadata( inspect( output ), {
				mode: 'all',
			} );
			expect( report.kept ).not.toContain( 'exif:GPS' );
		} );
	}

	test( 'loads codecs only from this site', async () => {
		expect( offsite ).toEqual( [] );
	} );

	test.describe( 'real samples', () => {
		test.skip( ! SAMPLES, 'Set OO_SAMPLE_IMAGES to run real photos.' );

		const names = SAMPLES
			? fs
					.readdirSync( SAMPLES )
					.filter( ( f ) => /\.(jpe?g|png|webp|gif)$/i.test( f ) )
					.sort()
			: [ 'photos' ];
		for ( const name of names ) {
			test( name, async ( { page } ) => {
				const source = new Uint8Array(
					fs.readFileSync( path.join( SAMPLES, name ) )
				);
				const { format, megapixels } = inspect( source );
				const result = await run( page, source );
				if ( ! [ 'jpeg', 'png', 'webp' ].includes( format ) ) {
					expect( result.reason ).toBe( 'unsupported-format' );
					return;
				}
				if ( megapixels > OPTIONS.limits.maxMegapixels ) {
					expect( result.reason ).toBe( 'too-many-pixels' );
					return;
				}
				expect( result.outcome ).toBe( 'optimized' );
				expect( result.outputDisplay ).toEqual(
					await displaySize( page, source )
				);
				if ( name.startsWith( 'PXL_' ) ) {
					const output = new Uint8Array(
						Buffer.from( result.output, 'base64' )
					);
					expect( inspect( output ).gainMap ).toBe( true );
				}
			} );
		}
	} );
} );
