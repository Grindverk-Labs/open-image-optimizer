<?php
/**
 * TEST-ONLY must-use plugin, installed by the Playwright global setup and
 * removed by its teardown. Records the media hooks WordPress fires during
 * uploads and describes the files an attachment ends up with.
 *
 * @package OpenOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Appends one hook record to wp-content/open-optimizer-hook-log.jsonl.
 * Sideload requests run concurrently, so writes use an exclusive lock.
 *
 * @param string $hook Hook name.
 * @param array  $data Details.
 */
function open_optimizer_test_record( string $hook, array $data = array() ): void {
	// 'via' is the request type; hook arguments (including a hook's own
	// 'context' argument) are merged in without being overwritten.
	$via  = wp_is_serving_rest_request() ? 'rest' : ( wp_doing_ajax() ? 'ajax' : ( is_admin() ? 'admin' : 'other' ) );
	$line = wp_json_encode(
		array_merge(
			array(
				't'    => microtime( true ),
				'hook' => $hook,
				'via'  => $via,
				'uri'  => isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '',
			),
			$data
		)
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only log.
	file_put_contents( WP_CONTENT_DIR . '/open-optimizer-hook-log.jsonl', $line . "\n", FILE_APPEND | LOCK_EX );
}

add_filter(
	'wp_handle_upload',
	static function ( $upload ) {
		open_optimizer_test_record(
			'wp_handle_upload',
			array(
				'file' => basename( $upload['file'] ?? '' ),
				'type' => $upload['type'] ?? '',
			)
		);
		return $upload;
	}
);
add_action( 'add_attachment', static fn( $id ) => open_optimizer_test_record( 'add_attachment', array( 'id' => $id ) ) );
add_filter(
	'big_image_size_threshold',
	static function ( $threshold, $imagesize, $file, $id ) {
		open_optimizer_test_record(
			'big_image_size_threshold',
			array(
				'id'        => $id,
				'threshold' => $threshold,
				'file'      => basename( $file ),
			)
		);
		return $threshold;
	},
	1000,
	4
);
add_filter(
	'intermediate_image_sizes_advanced',
	static function ( $sizes, $meta, $id ) {
		open_optimizer_test_record(
			'intermediate_image_sizes_advanced',
			array(
				'id'    => $id,
				'sizes' => array_keys( $sizes ),
			)
		);
		return $sizes;
	},
	1000,
	3
);
add_filter(
	'image_make_intermediate_size',
	static function ( $filename ) {
		open_optimizer_test_record( 'image_make_intermediate_size', array( 'file' => basename( $filename ) ) );
		return $filename;
	}
);
add_filter(
	'wp_generate_attachment_metadata',
	static function ( $meta, $id, $context ) {
		open_optimizer_test_record(
			'wp_generate_attachment_metadata',
			array(
				'id'             => $id,
				'context'        => $context,
				'sizes'          => array_keys( $meta['sizes'] ?? array() ),
				'original_image' => $meta['original_image'] ?? null,
			)
		);
		return $meta;
	},
	1000,
	3
);
add_filter(
	'wp_update_attachment_metadata',
	static function ( $meta, $id ) {
		open_optimizer_test_record(
			'wp_update_attachment_metadata',
			array(
				'id'    => $id,
				'sizes' => array_keys( $meta['sizes'] ?? array() ),
			)
		);
		return $meta;
	},
	1000,
	2
);
add_filter(
	'rest_pre_dispatch',
	static function ( $result, $server, $request ) {
		if ( str_starts_with( $request->get_route(), '/wp/v2/media' ) && 'GET' !== $request->get_method() ) {
			open_optimizer_test_record(
				'rest_media_request',
				array(
					'route'              => $request->get_route(),
					'method'             => $request->get_method(),
					'generate_sub_sizes' => $request['generate_sub_sizes'],
					'image_size'         => $request['image_size'],
				)
			);
		}
		return $result;
	},
	10,
	3
);

/**
 * Describes every file of an attachment: dimensions, bytes, and which
 * metadata blocks it carries. Used from wp-cli by the baseline test.
 *
 * @param int $id Attachment ID.
 * @return array<string, mixed>
 */
function open_optimizer_test_describe( int $id ): array {
	$meta  = wp_get_attachment_metadata( $id, true );
	$file  = get_attached_file( $id, true );
	$dir   = dirname( $file );
	$files = array( 'attached' => basename( $file ) );
	if ( ! empty( $meta['original_image'] ) ) {
		$files['original_image'] = $meta['original_image'];
	}
	foreach ( $meta['sizes'] ?? array() as $name => $size ) {
		$files[ $name ] = $size['file'];
	}

	$out = array();
	foreach ( $files as $key => $name ) {
		$path        = $dir . '/' . $name;
		$out[ $key ] = file_exists( $path ) ? open_optimizer_test_inspect( $path ) + array( 'file' => $name ) : array(
			'file'    => $name,
			'missing' => true,
		);
	}

	return array(
		'id'        => $id,
		'mime'      => get_post_mime_type( $id ),
		'title'     => get_the_title( $id ),
		'width'     => $meta['width'] ?? null,
		'height'    => $meta['height'] ?? null,
		'orient'    => $meta['image_meta']['orientation'] ?? null,
		'rights'    => array_filter( array_intersect_key( $meta['image_meta'] ?? array(), array_flip( array( 'copyright', 'credit', 'camera' ) ) ) ),
		'files'     => $out,
		'sideloads' => get_post_meta( $id, '_wp_sideloaded_file', false ),
	);
}

/**
 * Inspects one image file's container for metadata blocks.
 *
 * @param string $path File path.
 * @return array<string, mixed>
 */
function open_optimizer_test_inspect( string $path ): array {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
	$d      = (string) file_get_contents( $path );
	$length = strlen( $d );
	$size   = getimagesize( $path );
	$info   = array(
		'bytes'  => $length,
		'mime'   => $size['mime'] ?? '?',
		'width'  => $size[0] ?? 0,
		'height' => $size[1] ?? 0,
		'blocks' => array(),
	);

	if ( "\xFF\xD8" === substr( $d, 0, 2 ) ) {
		$i = 2;
		while ( $i + 4 <= $length && "\xFF" === $d[ $i ] ) {
			$marker = ord( $d[ $i + 1 ] );
			if ( 0xDA === $marker ) {
				break;
			}
			$len = unpack( 'n', substr( $d, $i + 2, 2 ) )[1];
			$id  = substr( $d, $i + 4, 40 );
			$tag = match ( true ) {
				0xE1 === $marker && str_starts_with( $id, "Exif\0" ) => 'exif',
				0xE1 === $marker && str_starts_with( $id, 'http://ns.adobe.com/xap/1.0/' ) => 'xmp',
				0xE1 === $marker && str_starts_with( $id, 'http://ns.adobe.com/xmp/extension/' ) => 'xmp-ext',
				0xE2 === $marker && str_starts_with( $id, 'ICC_PROFILE' ) => 'icc',
				0xE2 === $marker && str_starts_with( $id, "MPF\0" ) => 'mpf',
				0xEB === $marker => 'app11-jumbf',
				0xED === $marker => 'app13-iptc',
				0xE0 === $marker => 'jfif',
				default => null,
			};
			if ( $tag ) {
				$info['blocks'][ $tag ] = ( $info['blocks'][ $tag ] ?? 0 ) + 1;
			}
			$i += 2 + $len;
		}
		$second = strpos( $d, "\xFF\xD8\xFF", $i );
		if ( false !== $second ) {
			$info['blocks']['trailing-jpeg'] = $length - $second;
		}
		$info['hdrgm']       = str_contains( $d, 'hdrgm:' );
		$exif                = function_exists( 'exif_read_data' ) ? @exif_read_data( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$info['gps']         = is_array( $exif ) && isset( $exif['GPSLatitude'] );
		$info['orientation'] = is_array( $exif ) ? ( $exif['Orientation'] ?? null ) : null;
		$info['progressive'] = str_contains( substr( $d, 0, $i + 4 ), "\xFF\xC2" );
	} elseif ( "\x89PNG" === substr( $d, 0, 4 ) ) {
		$i = 8;
		while ( $i + 8 <= $length ) {
			$len  = unpack( 'N', substr( $d, $i, 4 ) )[1];
			$type = substr( $d, $i + 4, 4 );
			if ( ! in_array( $type, array( 'IHDR', 'IDAT', 'IEND', 'PLTE' ), true ) ) {
				$key                    = 'iTXt' === $type || 'tEXt' === $type ? $type . ':' . strtok( substr( $d, $i + 8, 80 ), "\0" ) : $type;
				$info['blocks'][ $key ] = ( $info['blocks'][ $key ] ?? 0 ) + 1;
			}
			$i += 12 + $len;
		}
		$info['bit_depth']  = ord( $d[24] );
		$info['color_type'] = ord( $d[25] );
	} elseif ( 'RIFF' === substr( $d, 0, 4 ) && 'WEBP' === substr( $d, 8, 4 ) ) {
		$i = 12;
		while ( $i + 8 <= $length ) {
			$type                    = substr( $d, $i, 4 );
			$len                     = unpack( 'V', substr( $d, $i + 4, 4 ) )[1];
			$info['blocks'][ $type ] = ( $info['blocks'][ $type ] ?? 0 ) + 1;
			$i                      += 8 + $len + ( $len % 2 );
		}
	}

	return $info;
}
