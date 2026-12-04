<?php
/**
 * Fills a throwaway compat site with generated images, for the large library
 * measurements (`bin/compat fill`). Run through `wp eval-file`, never on the
 * dev site.
 *
 * Arguments: <count> <first index>. Images are JPEGs (four in five) and PNGs,
 * of a few sizes (some over the 2560 px threshold), drawn from the index so a
 * run is repeatable. Each is added like an upload: attachment, sizes,
 * metadata.
 *
 * @package OpenOptimizer
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A test tool writing its own temporary files.

if ( ! defined( 'WP_CLI' ) ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/image.php';

$open_optimizer_count = (int) ( $args[0] ?? 100 );
$open_optimizer_first = (int) ( $args[1] ?? 0 );
$open_optimizer_sizes = array( array( 1200, 800 ), array( 1600, 1067 ), array( 2000, 1333 ), array( 800, 600 ), array( 3000, 2000 ) );
$open_optimizer_tmp   = get_temp_dir() . 'oo-fill-' . getmypid();
wp_mkdir_p( $open_optimizer_tmp );

for ( $open_optimizer_i = $open_optimizer_first; $open_optimizer_i < $open_optimizer_first + $open_optimizer_count; $open_optimizer_i++ ) {
	mt_srand( $open_optimizer_i );
	list( $open_optimizer_w, $open_optimizer_h ) = $open_optimizer_sizes[ $open_optimizer_i % count( $open_optimizer_sizes ) ];
	$open_optimizer_png                          = 0 === $open_optimizer_i % 5;
	$open_optimizer_image                        = imagecreatetruecolor( $open_optimizer_w, $open_optimizer_h );
	imagefill( $open_optimizer_image, 0, 0, imagecolorallocate( $open_optimizer_image, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) ) );
	// Shapes, then a blur and noise, so files compress somewhat like photos.
	for ( $open_optimizer_s = 0; $open_optimizer_s < 60; $open_optimizer_s++ ) {
		imagefilledellipse(
			$open_optimizer_image,
			mt_rand( 0, $open_optimizer_w ),
			mt_rand( 0, $open_optimizer_h ),
			mt_rand( 20, (int) ( $open_optimizer_w / 2 ) ),
			mt_rand( 20, (int) ( $open_optimizer_h / 2 ) ),
			imagecolorallocatealpha( $open_optimizer_image, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 90 ) )
		);
	}
	imagefilter( $open_optimizer_image, IMG_FILTER_GAUSSIAN_BLUR );
	imagefilter( $open_optimizer_image, IMG_FILTER_SMOOTH, 4 );
	$open_optimizer_name = sprintf( 'fill-%05d.%s', $open_optimizer_i, $open_optimizer_png ? 'png' : 'jpg' );
	$open_optimizer_path = $open_optimizer_tmp . '/' . $open_optimizer_name;
	if ( $open_optimizer_png ) {
		imagepng( $open_optimizer_image, $open_optimizer_path, 6 );
	} else {
		imagejpeg( $open_optimizer_image, $open_optimizer_path, 92 );
	}
	imagedestroy( $open_optimizer_image );

	$open_optimizer_upload = wp_upload_bits( $open_optimizer_name, null, (string) file_get_contents( $open_optimizer_path ) );
	unlink( $open_optimizer_path );
	if ( $open_optimizer_upload['error'] ) {
		WP_CLI::warning( $open_optimizer_upload['error'] );
		continue;
	}
	$open_optimizer_id = wp_insert_attachment(
		array(
			'post_mime_type' => $open_optimizer_png ? 'image/png' : 'image/jpeg',
			'post_title'     => $open_optimizer_name,
			'post_status'    => 'inherit',
		),
		$open_optimizer_upload['file']
	);
	wp_update_attachment_metadata( $open_optimizer_id, wp_generate_attachment_metadata( $open_optimizer_id, $open_optimizer_upload['file'] ) );
	// Keep memory flat over long runs.
	wp_cache_flush_runtime();
}
rmdir( $open_optimizer_tmp );
WP_CLI::log( sprintf( 'Added %d images from %d.', $open_optimizer_count, $open_optimizer_first ) );
