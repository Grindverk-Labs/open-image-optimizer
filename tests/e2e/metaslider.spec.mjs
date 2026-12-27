/**
 * MetaSlider, on a throwaway site where it is installed (docs/hooks.md,
 * "Integrations with other plugins"): its cropped slides are sent as WebP, and
 * an image it crops again can still be optimized. Run it alone: other tests
 * upload on the Add New screen, where MetaSlider draws its own rows.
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
	wp( 'eval', "echo class_exists( 'MetaImageSlide' ) ? 1 : 0;" ) === '1';

test.skip( ! installed, 'Needs MetaSlider on a bin/compat site.' );
cleanUpAfterAll( () => {
	if ( installed ) {
		wp(
			'eval',
			`foreach ( get_posts( array( 'post_type' => array( 'ml-slider', 'ml-slide', 'page' ), 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_oo_e2e', 'fields' => 'ids' ) ) as $id ) { wp_delete_post( $id, true ); }`
		);
	}
} );
settingsDuringAll( {
	automatic: false,
	setup_complete: true,
	formats: { webp: true },
} );

let image;
let slider;

/**
 * The slide's crop as MetaSlider names it, with what the plugin knows of it.
 *
 * @return {Object} { key, sha1, optimized, original, version }.
 */
const crop = () =>
	wpJson( `
		foreach ( OpenOptimizer\\Media\\FileSet::for_attachment( ${ image } ) as $key => $f ) {
			if ( preg_grep( '/^meta-slider-resized-700x300$/', $f['size_names'] ) ) {
				echo wp_json_encode( array(
					'key'       => $key,
					'sha1'      => sha1_file( $f['path'] ),
					'optimized' => (bool) $f['optimized'],
					'original'  => (bool) $f['original'],
					'version'   => file_exists( $f['path'] . '.webp' ),
				) );
			}
		}` );

/**
 * Makes a page with a slideshow of the image, cropped as when the editor saved
 * the default settings ('true'; the unsaved default, true, crops nothing).
 *
 * @param {Object} settings Slideshow settings to change.
 * @return {{ slideshow: number, slide: number, url: string }} What was made.
 */
const makeSlideshow = ( settings ) =>
	wpJson( `
		wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
		$slideshow = MetaSlider_Slideshows::create();
		$settings  = array_merge( (array) get_post_meta( $slideshow, 'ml-slider_settings', true ), array( 'width' => 700, 'height' => 300, 'smartCrop' => 'true' ), json_decode( '${ JSON.stringify(
			settings
		) }', true ) );
		update_post_meta( $slideshow, 'ml-slider_settings', $settings );
		$made  = ( new MetaImageSlide() )->add_slide( $slideshow, array( 'id' => ${ image }, 'type' => 'image' ) );
		$page  = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Slides', 'post_content' => "[metaslider id=\\"$slideshow\\"]" ) );
		foreach ( array( $slideshow, $made['slide_id'], $page ) as $id ) {
			update_post_meta( $id, '_oo_e2e', 1 );
		}
		echo wp_json_encode( array( 'slideshow' => $slideshow, 'slide' => $made['slide_id'], 'url' => get_permalink( $page ) ) );` );

const openPanel = async ( page ) => {
	await page.goto( `/wp-admin/post.php?post=${ image }&action=edit` );
	return page.locator( '#open-optimizer .open-optimizer-panel' );
};

test.beforeAll( async ( { browser } ) => {
	// MetaSlider draws its own rows on the upload screen, so no upload there.
	[ image ] = importMedia( [ PHOTO ] );
	slider = makeSlideshow( {} );
	const page = await browser.newPage();
	await page.goto( '/wp-admin/' ); // Just activated, MetaSlider redirects this once.
	await page.goto( slider.url ); // The first view makes the crop.
	await optimize( await openPanel( page ) );
	await page.close();
} );

test( 'an image can be optimized again after its slide is cropped differently', async ( {
	page,
} ) => {
	const before = crop();
	expect( before ).toMatchObject( {
		optimized: true,
		original: true,
		version: true,
	} );
	wp(
		'eval',
		`update_post_meta( ${ slider.slide }, 'ml-slider_crop_position', 'left-top' );
		( new MetaImageSlide() )->resize_slide( ${ slider.slide }, ${ slider.slideshow } );`
	);
	const cropped = crop();
	expect( cropped.sha1 ).not.toBe( before.sha1 );
	expect( cropped ).toMatchObject( {
		key: before.key,
		optimized: false,
		original: false,
		version: false,
	} );
	await optimize( await openPanel( page ) );
	expect( crop() ).toMatchObject( {
		optimized: true,
		original: true,
		version: true,
	} );
} );

test( 'an image stuck by an older version is freed by cropping its slide again', async ( {
	page,
} ) => {
	// As before the plugin listened to MetaSlider: the crop's record stays.
	wp(
		'eval',
		`remove_action( 'metaslider_after_resize_image', array( 'OpenOptimizer\\Integrations\\MetaSlider', 'on_cropped' ) );
		update_post_meta( ${ slider.slide }, 'ml-slider_crop_position', 'right-bottom' );
		( new MetaImageSlide() )->resize_slide( ${ slider.slide }, ${ slider.slideshow } );`
	);
	const panel = await openPanel( page );
	await panel.getByRole( 'button', { name: /^Optimize/ } ).click();
	await expect( panel ).toContainText(
		'do not match the optimization records'
	);

	// As "Re-crop image" on the slide's Crop tab, at the same position.
	wp(
		'eval',
		`( new MetaImageSlide() )->resize_slide( ${ slider.slide }, ${ slider.slideshow } );`
	);
	await optimize( await openPanel( page ) );
	expect( crop() ).toMatchObject( {
		optimized: true,
		original: true,
		version: true,
	} );
} );

for ( const [ name, settings ] of Object.entries( {
	flex: {},
	nivo: { type: 'nivo' },
	coin: { type: 'coin' },
	responsive: { type: 'responsive' },
	'lazy flex': { lazyLoad: 'true' },
	uncropped: { smartCrop: 'disabled' },
	'lazy uncropped': { smartCrop: 'disabled', lazyLoad: 'true' },
} ) ) {
	// A placeholder is as wide as the slide's ratio, 7 by 3.
	const file = settings.smartCrop
		? /\/photo[^/]*\.jpg\.webp$/
		: /\/photo[^/]*-700x300\.jpg\.webp$/;
	test( `${ name } slides are shown as WebP`, async ( { page } ) => {
		const { url } = makeSlideshow( settings );
		await page.goto( url );
		// FlexSlider's off-screen clones keep MetaSlider's placeholder.
		const shown = page.locator(
			'.metaslider img.msDefaultImage:not(.clone img)'
		);
		await expect
			.poll( () =>
				shown.evaluate(
					( img ) => img.naturalWidth > 7 && img.currentSrc
				)
			)
			.toMatch( file );
	} );
}
