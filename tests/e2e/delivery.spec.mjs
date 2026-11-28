/**
 * Sending WebP copies on a published post: the browser loads the copy,
 * the image lays out as without copies, and core's image lightbox opens.
 */
import { expect, test } from './test.mjs';

import { cleanUpAfterAll, settingsDuringAll } from './media-helpers.mjs';
import { wp, wpJson } from './wp.mjs';

test.describe.configure( { mode: 'serial' } );

let image;
let post;

cleanUpAfterAll( () => {
	if ( post ) {
		wp( 'post', 'delete', String( post.id ), '--force' );
	}
} );
settingsDuringAll( {
	automatic: false,
	setup_complete: true,
	formats: { webp: true },
	delivery: 'picture',
} );

test.beforeAll( () => {
	image = Number(
		wp(
			'media',
			'import',
			`${ import.meta.dirname }/../fixtures/photo.jpg`,
			'--porcelain'
		)
	);
	// Real WebP copies of every file, recorded as the server records them.
	wp(
		'eval',
		`foreach ( OpenOptimizer\\Media\\FileSet::for_attachment( ${ image }, false ) as $key => $f ) {
			$editor = wp_get_image_editor( $f['path'] );
			$saved  = $editor->save( $f['path'] . '.webp', 'image/webp' );
			OpenOptimizer\\Media\\State::record_copy( ${ image }, $key, 'webp', array( 'bytes' => filesize( $saved['path'] ) ) );
		}`
	);
	const block = `<!-- wp:image {"id":${ image },"sizeSlug":"large","linkDestination":"none","lightbox":{"enabled":true}} -->
<figure class="wp-block-image size-large"><img src="${ wp(
		'eval',
		`echo wp_get_attachment_image_url( ${ image }, 'large' );`
	) }" alt="A photo" class="wp-image-${ image }"/></figure>
<!-- /wp:image -->`;
	post = wpJson( `
		$id = wp_insert_post( array(
			'post_title'   => 'WebP delivery',
			'post_status'  => 'publish',
			'post_content' => ${ JSON.stringify( block ) },
		) );
		set_post_thumbnail( $id, ${ image } );
		echo wp_json_encode( array( 'id' => $id, 'url' => get_permalink( $id ) ) );
	` );
} );

/**
 * Switches the delivery setting without touching the rest.
 *
 * @param {Object} changes Settings to merge.
 */
const setSettings = ( changes ) =>
	wp(
		'eval',
		`update_option( 'open_optimizer_settings', array_merge( get_option( 'open_optimizer_settings' ), json_decode( '${ JSON.stringify(
			changes
		) }', true ) ) );`
	);

/**
 * Opens the post and waits for the content image to load.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<{ image: import('@playwright/test').Locator, box: Object, currentSrc: string, webp: string[] }>} The image, its box, what it loaded, and the WebP responses.
 */
async function openPost( page ) {
	const webp = [];
	page.on( 'response', ( response ) => {
		if ( response.headers()[ 'content-type' ] === 'image/webp' ) {
			webp.push( response.url() );
		}
	} );
	await page.goto( post.url );
	const content = page.locator(
		`.wp-block-post-content img.wp-image-${ image }`
	);
	await expect( content ).toBeVisible();
	await expect
		.poll( () =>
			content.evaluate( ( img ) => img.complete && img.naturalWidth > 0 )
		)
		.toBe( true );
	return {
		image: content,
		box: await content.boundingBox(),
		currentSrc: await content.evaluate( ( img ) => img.currentSrc ),
		webp,
	};
}

test( 'the browser loads the copies, laid out as without them', async ( {
	page,
} ) => {
	setSettings( { formats: { webp: false } } );
	const without = await openPost( page );
	expect( without.currentSrc ).toMatch( /\.jpg$/ );
	expect( without.webp ).toEqual( [] );

	setSettings( { formats: { webp: true } } );
	const sent = await openPost( page );
	await expect(
		page.locator(
			'.wp-block-post-content picture > source[type="image/webp"]'
		)
	).toHaveCount( 1 );
	expect( sent.currentSrc ).toMatch( /\.jpg\.webp$/ );
	expect( sent.webp ).toContain( sent.currentSrc );
	// The featured image too.
	expect(
		await page
			.locator( '.wp-block-post-featured-image img' )
			.evaluate( ( img ) => img.currentSrc )
	).toMatch( /\.jpg\.webp$/ );
	// <picture style="display: contents"> adds no box: same place, same size.
	expect( sent.box ).toEqual( without.box );
} );

test( "core's image lightbox still opens", async ( { page } ) => {
	const { image: content } = await openPost( page );
	await content.click();
	const overlay = page.locator( '.wp-lightbox-overlay' );
	await expect( overlay ).toHaveClass( /active/ );
	await expect( overlay.locator( 'img' ).first() ).toBeVisible();
	// Its Close button: in WebKit, Escape doesn't close core's lightbox even
	// without copies.
	await overlay.getByRole( 'button', { name: 'Close' } ).click();
	await expect( overlay ).not.toHaveClass( /active/ );
} );

test( 'swapped URLs load the copies without a picture element', async ( {
	page,
} ) => {
	setSettings( { delivery: 'swap' } );
	try {
		const sent = await openPost( page );
		await expect(
			page.locator( '.wp-block-post-content picture' )
		).toHaveCount( 0 );
		expect( await sent.image.getAttribute( 'src' ) ).toMatch(
			/\.jpg\.webp$/
		);
		expect( sent.currentSrc ).toMatch( /\.jpg\.webp$/ );
		expect( sent.webp ).toContain( sent.currentSrc );
	} finally {
		setSettings( { delivery: 'picture' } );
	}
} );
