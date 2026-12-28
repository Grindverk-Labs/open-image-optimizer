/**
 * Elementor, on a throwaway site where it is installed (docs/hooks.md,
 * "Integrations with other plugins"): its image widgets are sent as WebP, and
 * the HTML it saves never keeps the address of a deleted WebP version.
 */
import { expect, test } from './test.mjs';
import path from 'node:path';

import {
	cleanUpAfterAll,
	optimize,
	settingsDuringAll,
} from './media-helpers.mjs';
import { importMedia, wp, wpJson } from './wp.mjs';

const PHOTO = path.resolve( import.meta.dirname, '../fixtures/photo.jpg' );

const installed =
	process.env.OO_DISPOSABLE_SITE === '1' &&
	wp( 'eval', "echo did_action( 'elementor/loaded' ) ? 1 : 0;" ) === '1';

test.skip( ! installed, 'Needs Elementor on a bin/compat site.' );
cleanUpAfterAll( () => {
	if ( installed ) {
		wp(
			'eval',
			`foreach ( get_posts( array( 'post_type' => array( 'page', 'post' ), 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_oo_e2e', 'fields' => 'ids' ) ) as $id ) { wp_delete_post( $id, true ); }
			delete_option( 'elementor_google_font' );`
		);
	}
} );
settingsDuringAll( {
	automatic: false,
	setup_complete: true,
	formats: { webp: true },
} );

/** Widgets on the page, by name; each image in them should be WebP. */
const WIDGETS = [
	'image',
	'image-box',
	'testimonial',
	'image-gallery',
	'text-editor',
	'image-carousel',
	'image-carousel-lazy',
	'e-image',
];

let image;
let url;
let post;

/**
 * Makes a page with the image in every widget.
 *
 * @return {{ post: number, url: string }} Its ID and address.
 */
const makePage = () =>
	wpJson( `
		$image  = array( 'id' => ${ image }, 'url' => wp_get_attachment_url( ${ image } ) );
		$prop   = fn( $type, $value ) => array( '$$type' => $type, 'value' => $value );
		$medium = wp_get_attachment_image_url( ${ image }, 'medium' );
		$made   = array();
		foreach ( array(
			'image'               => array( 'image' => $image, 'image_size' => 'medium' ),
			'image-box'           => array( 'image' => $image, 'thumbnail_size' => 'medium', 'title_text' => 'Box' ),
			'testimonial'         => array( 'testimonial_image' => $image, 'testimonial_image_size' => 'thumbnail' ),
			'image-gallery'       => array( 'wp_gallery' => array( $image ), 'thumbnail_size' => 'medium' ),
			'text-editor'         => array( 'editor' => '<p><img class="wp-image-${ image }" src="' . $medium . '" alt=""></p>' ),
			'image-carousel'      => array( 'carousel' => array( $image, $image ), 'thumbnail_size' => 'medium' ),
			'image-carousel-lazy' => array( 'carousel' => array( $image, $image ), 'thumbnail_size' => 'medium', 'lazyload' => 'yes' ),
			'e-image'             => array( 'image' => $prop( 'image', array( 'src' => $prop( 'image-src', array( 'id' => $prop( 'image-attachment-id', ${ image } ), 'url' => null ) ), 'size' => $prop( 'string', 'medium' ) ) ) ),
		) as $name => $settings ) {
			$type   = 'image-carousel-lazy' === $name ? 'image-carousel' : $name;
			$widget = array( 'id' => substr( md5( $name ), 0, 7 ), 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => array() );
			$made[] = array( 'id' => substr( md5( "in $name" ), 0, 7 ), 'elType' => 'container', 'settings' => array( 'css_classes' => "oo-$name" ), 'elements' => array( $widget ), 'isInner' => false );
		}
		$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Widgets' ) );
		update_post_meta( $page, '_oo_e2e', 1 );
		update_post_meta( $page, '_elementor_edit_mode', 'builder' );
		update_post_meta( $page, '_elementor_version', ELEMENTOR_VERSION );
		update_post_meta( $page, '_elementor_data', wp_slash( wp_json_encode( $made ) ) );
		echo wp_json_encode( array( 'post' => $page, 'url' => get_permalink( $page ) ) );` );

/**
 * Opens the page and scrolls through it, so lazy images load.
 *
 * @param {import('@playwright/test').Page} page Browser page.
 * @return {Promise<Object>} By widget: the files its images show, or "broken".
 */
const shown = async ( page ) => {
	await page.goto( url );
	const read = () =>
		page.evaluate(
			( names ) =>
				Object.fromEntries(
					names.map( ( name ) => [
						name,
						[
							...document.querySelectorAll( `.oo-${ name } img` ),
						].map( ( img ) => {
							img.loading = 'eager';
							const file = ( img.currentSrc || img.src )
								.split( '/' )
								.pop();
							if ( ! img.complete || ! file ) {
								return 'loading';
							}
							return img.naturalWidth ? file : 'broken';
						} ),
					] )
				),
			WIDGETS
		);
	for ( const name of WIDGETS ) {
		await page.locator( `.oo-${ name }` ).scrollIntoViewIfNeeded();
	}
	await expect
		.poll( async () =>
			Object.values( await read() )
				.flat()
				.includes( 'loading' )
		)
		.toBe( false );
	return read();
};

const expectAll = ( widgets, file ) => {
	for ( const name of WIDGETS ) {
		expect( widgets[ name ].length, name ).toBeGreaterThan( 0 );
		for ( const image_ of widgets[ name ] ) {
			expect( image_, name ).toMatch( file );
		}
	}
};

const savedHtml = () =>
	wp(
		'eval',
		`echo implode( '', $GLOBALS['wpdb']->get_col( "SELECT meta_value FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key = '_elementor_element_cache'" ) );`
	);

/**
 * Optimizes the image in its own browser context: Elementor's admin pages load
 * Google Fonts, which the test's own page may not (test.mjs).
 *
 * @param {import('@playwright/test').Browser} browser Browser.
 */
const optimizeImage = async ( browser ) => {
	const page = await browser.newPage();
	await page.goto( `/wp-admin/post.php?post=${ image }&action=edit` );
	await optimize( page.locator( '#open-optimizer .open-optimizer-panel' ) );
	await page.close();
};

const setWebp = ( on ) =>
	wp(
		'eval',
		`OpenOptimizer\\Settings\\Settings::update( array( 'formats' => array( 'webp' => ${ on } ) ) );`
	);

const deleteVersions = () =>
	wp( 'eval', 'OpenOptimizer\\Media\\Versions::delete_everywhere();' );

const WEBP = /^photo[^/]*\.jpg\.webp$/;
const JPEG = /^photo[^/]*\.jpg$/;

test.beforeAll( () => {
	[ image ] = importMedia( [ PHOTO ] );
	( { post, url } = makePage() );
	// Elementor sends the first admin visit to its welcome page, and loads
	// Google Fonts on its pages.
	wp(
		'eval',
		`delete_option( 'elementor_onboarding_pending' ); update_option( 'elementor_google_font', '0' );`
	);
} );

test( 'every image widget shows WebP once optimized, and the JPEG once WebP is off and deleted', async ( {
	page,
	browser,
} ) => {
	expectAll( await shown( page ), JPEG );
	expect( savedHtml().includes( 'photo' ) ).toBe( true );

	await optimizeImage( browser );
	expectAll( await shown( page ), WEBP );
	expect( savedHtml().includes( '.jpg.webp' ) ).toBe( true );
	expectAll( await shown( page ), WEBP ); // From the saved HTML.

	// Off: no script on the page loads the JPEG for a missing WebP version.
	setWebp( false );
	expect( savedHtml().length ).toBe( 0 );
	expectAll( await shown( page ), JPEG );
	deleteVersions();
	expectAll( await shown( page ), JPEG );
} );

test( 'feeds and REST responses get no WebP from the saved HTML', async ( {
	page,
	browser,
	request,
} ) => {
	setWebp( true );
	await optimizeImage( browser );
	expectAll( await shown( page ), WEBP );
	const saved = savedHtml();
	expect( saved.includes( '.jpg.webp' ) ).toBe( true );

	// The page as a post, which feeds have.
	wp(
		'eval',
		`$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_type' => 'post' ), array( 'ID' => ${ post } ) ); clean_post_cache( ${ post } );`
	);
	for ( const address of [
		'/?feed=rss2',
		`/?rest_route=/wp/v2/posts/${ post }`,
	] ) {
		const body = await ( await request.get( address ) ).text();
		expect( /photo[^"]*\.jpg/.test( body ), address ).toBe( true );
		expect( body.includes( '.jpg.webp' ), address ).toBe( false );
	}
	expect( savedHtml() === saved, 'Visitors keep theirs.' ).toBe( true );
	wp(
		'eval',
		`$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_type' => 'page' ), array( 'ID' => ${ post } ) ); clean_post_cache( ${ post } );`
	);
	deleteVersions();
} );

test( 'deleting the WebP versions alone leaves no broken image', async ( {
	page,
	browser,
} ) => {
	setWebp( true );
	await optimizeImage( browser );
	expectAll( await shown( page ), WEBP );
	expect( savedHtml().includes( '.jpg.webp' ) ).toBe( true );
	deleteVersions();
	expect( savedHtml().length ).toBe( 0 );
	expectAll( await shown( page ), JPEG );
} );
