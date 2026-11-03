/**
 * Opt-in baseline: what WordPress itself does with uploads, before this
 * plugin touches anything. Records which hooks fire and which files, sizes,
 * and metadata blocks each upload path produces.
 *
 *   OO_SAMPLE_IMAGES=/path/to/images npx playwright test upload-baseline
 *
 * Results go to test-results/upload-baseline/*.json. Uploaded attachments
 * are deleted afterwards unless OO_KEEP_UPLOADS=1.
 */
import { test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

import { WP_PATH, wp, wpJson } from './wp.mjs';

const SAMPLES = process.env.OO_SAMPLE_IMAGES;
const OUT = path.resolve(
	import.meta.dirname,
	'../../test-results/upload-baseline'
);
const HOOK_LOG = path.join(
	WP_PATH,
	'wp-content/open-optimizer-hook-log.jsonl'
);
const MIME = {
	jpg: 'image/jpeg',
	jpeg: 'image/jpeg',
	png: 'image/png',
	webp: 'image/webp',
	gif: 'image/gif',
};

test.skip( ! SAMPLES, 'Set OO_SAMPLE_IMAGES to run the upload baseline.' );
test.use( { baseURL: 'https://oio.local', ignoreHTTPSErrors: true } );
test.describe.configure( { mode: 'serial', timeout: 15 * 60 * 1000 } );

const all = () =>
	fs
		.readdirSync( SAMPLES )
		.filter( ( f ) => /\.(jpe?g|png|webp|gif)$/i.test( f ) )
		.map( ( f ) => path.join( SAMPLES, f ) );

// A smaller representative set for the slower paths.
const representative = () =>
	all().filter( ( f ) =>
		/PXL_20260727|Gemini|Screenshot|maximilian/.test( f )
	);

const maxId = () =>
	Number(
		wp(
			'eval',
			'global $wpdb; echo (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );'
		)
	);

const newAttachmentIds = ( since ) =>
	wpJson(
		`echo wp_json_encode( array_map( 'intval', get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'suppress_filters' => true ) ) ) );`
	).filter( ( id ) => id > since );

const describe = ( ids ) =>
	ids.map( ( id ) =>
		wpJson(
			`echo wp_json_encode( open_optimizer_test_describe( ${ id } ) );`
		)
	);

const readHooks = () =>
	fs.existsSync( HOOK_LOG )
		? fs
				.readFileSync( HOOK_LOG, 'utf8' )
				.trim()
				.split( '\n' )
				.filter( Boolean )
				.map( JSON.parse )
		: [];

// Everything created after this ID is deleted in afterAll, even on failure.
let firstRunId;

function save( name, data ) {
	fs.mkdirSync( OUT, { recursive: true } );
	fs.writeFileSync(
		path.join( OUT, `${ name }.json` ),
		JSON.stringify( data, null, 2 )
	);
	for ( const a of data.attachments ) {
		const files = Object.entries( a.files )
			.map(
				( [ k, f ] ) =>
					`${ k }:${ f.width }x${ f.height }/${ Math.round( f.bytes / 1024 ) }K[${ Object.keys( f.blocks || {} ).join( ',' ) }]${ f.gps ? '+gps' : '' }`
			)
			.join( '  ' );
		console.log( `${ name } #${ a.id } ${ a.title }: ${ files }` );
	}
}

test.beforeAll( () => {
	fs.rmSync( OUT, { recursive: true, force: true } );
	firstRunId = maxId();
} );

test.afterAll( () => {
	const ids = newAttachmentIds( firstRunId );
	if ( process.env.OO_KEEP_UPLOADS !== '1' && ids.length ) {
		wp( 'post', 'delete', ...ids.map( String ), '--force' );
	}
} );

test( 'Media › Add New (classic uploader)', async ( { page } ) => {
	const files = all();
	const since = maxId();
	fs.rmSync( HOOK_LOG, { force: true } );

	await page.goto( '/wp-admin/media-new.php' );
	await page
		.locator( '#plupload-upload-ui input[type=file]' )
		.setInputFiles( files );
	// Each item finishes with an edit link or a non-empty error message.
	await page.waitForFunction(
		( count ) =>
			[
				...document.querySelectorAll( '#media-items .media-item' ),
			].filter(
				( item ) =>
					item.querySelector( '.edit-attachment' ) ||
					item.querySelector( '.error-div' )?.textContent.trim()
			).length === count,
		files.length,
		{ timeout: 10 * 60 * 1000, polling: 1000 }
	);
	const errors = (
		await page.locator( '#media-items .error-div' ).allTextContents()
	)
		.map( ( t ) => t.trim() )
		.filter( Boolean );

	const ids = newAttachmentIds( since );
	save( 'media-new', {
		errors,
		hooks: readHooks(),
		attachments: describe( ids ),
	} );
} );

test( 'REST POST /wp/v2/media', async ( { page } ) => {
	const since = maxId();
	fs.rmSync( HOOK_LOG, { force: true } );

	await page.goto( '/wp-admin/' );
	const nonce = await page.evaluate( () => window.wpApiSettings?.nonce );
	const statuses = [];
	for ( const file of representative() ) {
		const response = await page.request.post( '/wp-json/wp/v2/media', {
			headers: { 'X-WP-Nonce': nonce },
			multipart: {
				file: {
					name: path.basename( file ),
					mimeType: MIME[ file.split( '.' ).pop().toLowerCase() ],
					buffer: fs.readFileSync( file ),
				},
			},
			timeout: 5 * 60 * 1000,
		} );
		statuses.push( [ path.basename( file ), response.status() ] );
	}

	const ids = newAttachmentIds( since );
	save( 'rest', {
		statuses,
		hooks: readHooks(),
		attachments: describe( ids ),
	} );
} );

test( 'Block editor upload', async ( { page } ) => {
	const since = maxId();
	fs.rmSync( HOOK_LOG, { force: true } );
	const consoleErrors = [];
	page.on(
		'console',
		( m ) => m.type() === 'error' && consoleErrors.push( m.text() )
	);

	await page.goto( '/wp-admin/post-new.php' );
	await page.waitForFunction(
		() =>
			window.wp?.data?.select( 'core/block-editor' )?.getSettings()
				?.mediaUpload
	);
	const flags = await page.evaluate( () => ( {
		clientSideMediaProcessing: window.__clientSideMediaProcessing === true,
		documentIsolationPolicy: window.__documentIsolationPolicy === true,
		crossOriginIsolated: window.crossOriginIsolated,
		isSecureContext: window.isSecureContext,
	} ) );

	const results = [];
	for ( const file of representative() ) {
		const name = path.basename( file );
		const result = await page.evaluate(
			async ( { fileName, type, base64 } ) => {
				const bytes = Uint8Array.from( atob( base64 ), ( c ) =>
					c.charCodeAt( 0 )
				);
				const upload = new File( [ bytes ], fileName, { type } );
				const { mediaUpload } = window.wp.data
					.select( 'core/block-editor' )
					.getSettings();
				return new Promise( ( resolve ) => {
					const timer = setTimeout(
						() => resolve( { name: fileName, timeout: true } ),
						5 * 60 * 1000
					);
					mediaUpload( {
						filesList: [ upload ],
						onFileChange: ( [ media ] ) => {
							if ( media?.id ) {
								clearTimeout( timer );
								resolve( {
									name: fileName,
									id: media.id,
									url: media.url,
								} );
							}
						},
						onError: ( error ) => {
							clearTimeout( timer );
							resolve( {
								name: fileName,
								error: String( error?.message || error ),
							} );
						},
					} );
				} );
			},
			{
				fileName: name,
				type: MIME[ name.split( '.' ).pop().toLowerCase() ],
				base64: fs.readFileSync( file ).toString( 'base64' ),
			}
		);
		results.push( result );
	}

	// Client-side processing sideloads sub-sizes after the upload resolves,
	// then finalizes. Wait for each attachment's finalize, if it happens.
	const deadline = Date.now() + 5 * 60 * 1000;
	const pending = () =>
		results.filter(
			( r ) =>
				r.id &&
				! readHooks().some(
					( h ) =>
						h.hook === 'wp_generate_attachment_metadata' &&
						h.id === r.id &&
						h.context === 'update'
				)
		);
	while (
		flags.clientSideMediaProcessing &&
		pending().length &&
		Date.now() < deadline
	) {
		await page.waitForTimeout( 2000 );
	}

	const ids = newAttachmentIds( since );
	wp(
		'eval',
		`foreach ( get_posts( array( 'post_status' => 'auto-draft', 'post_type' => 'post', 'numberposts' => -1, 'fields' => 'ids' ) ) as $p ) { if ( $p > ${ since } ) { wp_delete_post( $p, true ); } }`
	);
	save( 'block-editor', {
		flags,
		results,
		consoleErrors,
		unfinalized: pending().map( ( r ) => r.id ),
		hooks: readHooks(),
		attachments: describe( ids ),
	} );
} );
