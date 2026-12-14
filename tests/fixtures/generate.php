<?php
/**
 * Generates the image fixtures in tests/fixtures/gen/.
 *
 * Imagick encodes pixels; metadata is written byte by byte here so tests know
 * exactly what each file contains. Run with any PHP that has Imagick:
 *
 *   php tests/fixtures/generate.php
 *
 * The output is committed, so tests never need Imagick.
 *
 * @package OpenOptimizer
 */

// phpcs:disable -- Standalone dev script, not loaded by WordPress.

const OUT = __DIR__ . '/gen';

if ( ! is_dir( OUT ) ) {
	mkdir( OUT, 0777, true );
}

/* ------------------------------------------------------------------ pixels */

/**
 * 64×48 test card: gradient, with a red block top-left and blue block
 * bottom-right so orientation is visible.
 */
function card( int $w = 64, int $h = 48 ): Imagick {
	$im = new Imagick();
	$im->newPseudoImage( $w, $h, 'gradient:#30a050-#f0e0a0' );
	$draw = new ImagickDraw();
	$draw->setFillColor( '#d02020' );
	$draw->rectangle( 0, 0, (int) ( $w / 4 ), (int) ( $h / 4 ) );
	$draw->setFillColor( '#2040d0' );
	$draw->rectangle( (int) ( $w * 3 / 4 ), (int) ( $h * 3 / 4 ), $w - 1, $h - 1 );
	$im->drawImage( $draw );
	$im->setImageColorspace( Imagick::COLORSPACE_SRGB );
	return $im;
}

function encode( Imagick $im, string $format, array $options = array() ): string {
	$im = clone $im;
	$im->stripImage();
	$im->setImageFormat( $format );
	foreach ( $options as $key => $value ) {
		$im->setOption( $key, (string) $value );
	}
	if ( isset( $options['quality'] ) ) {
		$im->setImageCompressionQuality( (int) $options['quality'] );
	}
	return $im->getImagesBlob();
}

function jpeg( Imagick $im, int $quality = 90 ): string {
	return encode( $im, 'jpeg', array( 'quality' => $quality ) );
}

/* -------------------------------------------------------------- byte tools */

function u16be( int $v ): string { return pack( 'n', $v ); }
function u32be( int $v ): string { return pack( 'N', $v ); }

/* -------------------------------------------------------------------- TIFF */

/**
 * Minimal TIFF/EXIF writer.
 *
 * @param array $ifds   [ 'ifd0' => entries, 'exif' => entries, 'gps' => entries, 'ifd1' => entries ]
 *                      entries: [ tag => [ type, value ] ], type: 'ascii'|'short'|'long'|'rational'|'undefined'
 * @param bool  $le     Little-endian ("II") when true.
 * @param string $thumb Optional JPEG thumbnail bytes for IFD1.
 */
function tiff( array $ifds, bool $le = false, string $thumb = '' ): string {
	$p16 = fn( $v ) => pack( $le ? 'v' : 'n', $v );
	$p32 = fn( $v ) => pack( $le ? 'V' : 'N', $v );
	$types = array( 'byte' => 1, 'ascii' => 2, 'short' => 3, 'long' => 4, 'rational' => 5, 'undefined' => 7 );

	$encode = function ( string $type, $value ) use ( $p16, $p32 ): array {
		switch ( $type ) {
			case 'ascii':
				return array( $value . "\0", strlen( $value ) + 1 );
			case 'short':
				$v = (array) $value;
				return array( implode( '', array_map( $p16, $v ) ), count( $v ) );
			case 'long':
				$v = (array) $value;
				return array( implode( '', array_map( $p32, $v ) ), count( $v ) );
			case 'rational':
				$v = is_array( $value[0] ) ? $value : array( $value );
				return array( implode( '', array_map( fn( $r ) => $p32( $r[0] ) . $p32( $r[1] ), $v ) ), count( $v ) );
			default:
				return array( $value, strlen( $value ) );
		}
	};

	// Layout: header(8) → IFD0 → its data → ExifIFD → GPS → IFD1 → thumbnail.
	$order  = array_values( array_filter( array( 'ifd0', 'exif', 'gps', 'ifd1' ), fn( $k ) => isset( $ifds[ $k ] ) ) );
	$sizeOf = function ( array $entries ) use ( $encode ): array {
		$data = 0;
		foreach ( $entries as [ $type, $value ] ) {
			[ $bytes ] = $encode( $type, $value );
			if ( strlen( $bytes ) > 4 ) {
				$data += strlen( $bytes ) + ( strlen( $bytes ) % 2 );
			}
		}
		return array( 2 + 12 * count( $entries ) + 4, $data );
	};

	// Add pointer tags with placeholder values, then compute offsets.
	if ( isset( $ifds['exif'] ) ) {
		$ifds['ifd0'][0x8769] = array( 'long', 0 );
	}
	if ( isset( $ifds['gps'] ) ) {
		$ifds['ifd0'][0x8825] = array( 'long', 0 );
	}
	if ( isset( $ifds['ifd1'] ) && '' !== $thumb ) {
		$ifds['ifd1'][0x0201] = array( 'long', 0 );
		$ifds['ifd1'][0x0202] = array( 'long', strlen( $thumb ) );
	}

	$offsets = array();
	$cursor  = 8;
	foreach ( $order as $name ) {
		ksort( $ifds[ $name ] );
		$offsets[ $name ] = $cursor;
		[ $dir, $data ]   = $sizeOf( $ifds[ $name ] );
		$cursor          += $dir + $data;
	}
	$thumbOffset = $cursor;

	if ( isset( $ifds['exif'] ) ) {
		$ifds['ifd0'][0x8769] = array( 'long', $offsets['exif'] );
	}
	if ( isset( $ifds['gps'] ) ) {
		$ifds['ifd0'][0x8825] = array( 'long', $offsets['gps'] );
	}
	if ( isset( $ifds['ifd1'] ) && '' !== $thumb ) {
		$ifds['ifd1'][0x0201] = array( 'long', $thumbOffset );
	}

	$out = ( $le ? 'II' : 'MM' ) . $p16( 42 ) . $p32( 8 );
	foreach ( $order as $name ) {
		$entries = $ifds[ $name ];
		[ $dir ] = $sizeOf( $entries );
		$dataAt  = $offsets[ $name ] + $dir;
		$dirBin  = $p16( count( $entries ) );
		$dataBin = '';
		foreach ( $entries as $tag => [ $type, $value ] ) {
			[ $bytes, $count ] = $encode( $type, $value );
			$dirBin           .= $p16( $tag ) . $p16( $types[ $type ] ) . $p32( $count );
			if ( strlen( $bytes ) <= 4 ) {
				$dirBin .= str_pad( $bytes, 4, "\0" );
			} else {
				$dirBin  .= $p32( $dataAt + strlen( $dataBin ) );
				$dataBin .= $bytes . ( strlen( $bytes ) % 2 ? "\0" : '' );
			}
		}
		$next = ( 'ifd0' === $name && isset( $ifds['ifd1'] ) ) ? $offsets['ifd1'] : 0;
		$out .= $dirBin . $p32( $next ) . $dataBin;
	}
	return $out . $thumb;
}

/** Full EXIF used by the metadata fixtures. */
function full_exif( bool $le, int $orientation = 1 ): string {
	$thumb = jpeg( card( 16, 12 ), 60 );
	return tiff(
		array(
			'ifd0' => array(
				0x010F => array( 'ascii', 'TestCam' ),          // Make (dropped by the keep list)
				0x0112 => array( 'short', $orientation ),        // Orientation
				0x011A => array( 'rational', array( 300, 1 ) ),  // XResolution
				0x011B => array( 'rational', array( 300, 1 ) ),  // YResolution
				0x0128 => array( 'short', 2 ),                   // ResolutionUnit
				0x013B => array( 'ascii', 'Test Artist' ),      // Artist
				0x8298 => array( 'ascii', 'Copyright Test Co' ), // Copyright
			),
			'exif' => array(
				0x9003 => array( 'ascii', '2026:01:02 03:04:05' ), // DateTimeOriginal (dropped)
				0xA001 => array( 'short', 1 ),                     // ColorSpace
				0x927C => array( 'undefined', str_repeat( "\x42", 40 ) ), // MakerNote (dropped)
			),
			'gps'  => array(
				0x0001 => array( 'ascii', 'N' ),
				0x0002 => array( 'rational', array( array( 40, 1 ), array( 26, 1 ), array( 4630, 100 ) ) ),
				0x0003 => array( 'ascii', 'W' ),
				0x0004 => array( 'rational', array( array( 79, 1 ), array( 58, 1 ), array( 5600, 100 ) ) ),
			),
			'ifd1' => array(
				0x0103 => array( 'short', 6 ), // Compression: JPEG
			),
		),
		$le,
		$thumb
	);
}

/* --------------------------------------------------------------------- ICC */

/**
 * Minimal ICC v2 profile with a 'desc' tag (and optional padding tag).
 * The plugin treats ICC as opaque bytes and identifies sRGB by description.
 */
function icc( string $description, int $padding = 0 ): string {
	$desc = 'desc' . "\0\0\0\0" . u32be( strlen( $description ) + 1 ) . $description . "\0" . str_repeat( "\0", 4 + 2 + 1 + 67 );
	$tags = array( 'desc' => $desc );
	if ( $padding > 0 ) {
		$tags['zpad'] = 'zpad' . "\0\0\0\0" . str_repeat( "\x5A", $padding );
	}
	$table  = u32be( count( $tags ) );
	$offset = 128 + 4 + 12 * count( $tags );
	$data   = '';
	foreach ( $tags as $sig => $bytes ) {
		$table .= $sig . u32be( $offset + strlen( $data ) ) . u32be( strlen( $bytes ) );
		$data  .= $bytes . str_repeat( "\0", ( 4 - strlen( $bytes ) % 4 ) % 4 );
	}
	$body   = $table . $data;
	$size   = 128 + strlen( $body );
	$header = u32be( $size ) . 'none' . u32be( 0x02100000 ) . 'mntr' . 'RGB ' . 'XYZ '
		. str_repeat( "\0", 12 ) . 'acsp' . 'APPL' . u32be( 0 ) . 'none' . 'none'
		. str_repeat( "\0", 8 ) . u32be( 0 ) . pack( 'N3', 0xF6D6, 0x10000, 0xD32D ) . 'none'
		. str_repeat( "\0", 16 ) . str_repeat( "\0", 28 );
	return $header . $body;
}

/* -------------------------------------------------------------- XMP / IPTC */

function xmp( array $extra = array() ): string {
	$props = array_merge(
		array(
			'<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">Copyright Test Co</rdf:li></rdf:Alt></dc:rights>',
			'<dc:creator><rdf:Seq><rdf:li>Test Artist</rdf:li></rdf:Seq></dc:creator>',
			'<photoshop:Credit>Test Credit</photoshop:Credit>',
			'<xmpRights:UsageTerms><rdf:Alt><rdf:li xml:lang="x-default">All rights reserved</rdf:li></rdf:Alt></xmpRights:UsageTerms>',
			'<mwg-rs:Regions rdf:parseType="Resource"><mwg-rs:RegionList><rdf:Bag><rdf:li rdf:parseType="Resource"><mwg-rs:Name>Focus</mwg-rs:Name><mwg-rs:Type>Focus</mwg-rs:Type><mwg-rs:Area stArea:x="0.25" stArea:y="0.3" stArea:w="0.2" stArea:h="0.2" stArea:unit="normalized"/></rdf:li></rdf:Bag></mwg-rs:RegionList></mwg-rs:Regions>',
			'<xmp:CreatorTool>Fixture Generator</xmp:CreatorTool>',
			'<exif:GPSLatitude>40,26.7716N</exif:GPSLatitude>',
		),
		$extra
	);
	return '<?xpacket begin="' . "\xEF\xBB\xBF" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>'
		. '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
		. '<rdf:Description rdf:about=""'
		. ' xmlns:dc="http://purl.org/dc/elements/1.1/"'
		. ' xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"'
		. ' xmlns:xmpRights="http://ns.adobe.com/xap/1.0/rights/"'
		. ' xmlns:mwg-rs="http://www.metadataworkinggroup.com/schemas/regions/"'
		. ' xmlns:stArea="http://ns.adobe.com/xmp/sType/Area#"'
		. ' xmlns:xmp="http://ns.adobe.com/xap/1.0/"'
		. ' xmlns:xmpNote="http://ns.adobe.com/xmp/note/"'
		. ' xmlns:hdrgm="http://ns.adobe.com/hdr-gain-map/1.0/"'
		. ' xmlns:exif="http://ns.adobe.com/exif/1.0/">'
		. implode( '', $props )
		. '</rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
}

function iptc(): string {
	$record = fn( int $dataset, string $value ) => "\x1C\x02" . chr( $dataset ) . u16be( strlen( $value ) ) . $value;
	$iim    = $record( 0, "\0\4" ) // Record version
		. $record( 116, 'Copyright Test Co' )
		. $record( 80, 'Test Artist' )
		. $record( 110, 'Test Credit' )
		. $record( 25, 'keyword-dropped' );
	$resource = '8BIM' . u16be( 0x0404 ) . "\0\0" . u32be( strlen( $iim ) ) . $iim . ( strlen( $iim ) % 2 ? "\0" : '' );
	return "Photoshop 3.0\0" . $resource;
}

/* -------------------------------------------------------------------- JPEG */

function app( int $marker, string $payload ): string {
	return "\xFF" . chr( $marker ) . u16be( strlen( $payload ) + 2 ) . $payload;
}

/** Inserts segments after SOI and any JFIF APP0. */
function with_segments( string $jpeg, string $segments ): string {
	$at = 2;
	if ( "\xFF\xE0" === substr( $jpeg, 2, 2 ) ) {
		$at += 2 + unpack( 'n', substr( $jpeg, 4, 2 ) )[1];
	}
	return substr( $jpeg, 0, $at ) . $segments . substr( $jpeg, $at );
}

function icc_segments( string $profile ): string {
	$chunks = str_split( $profile, 65519 );
	$out    = '';
	foreach ( $chunks as $i => $chunk ) {
		$out .= app( 0xE2, "ICC_PROFILE\0" . chr( $i + 1 ) . chr( count( $chunks ) ) . $chunk );
	}
	return $out;
}

function exif_segment( string $tiff ): string {
	return app( 0xE1, "Exif\0\0" . $tiff );
}

function xmp_segment( string $packet ): string {
	return app( 0xE1, "http://ns.adobe.com/xap/1.0/\0" . $packet );
}

$base = card();

for ( $o = 1; $o <= 8; $o++ ) {
	$tiff = tiff( array( 'ifd0' => array( 0x0112 => array( 'short', $o ) ) ) );
	file_put_contents( OUT . "/orient-{$o}.jpg", with_segments( jpeg( $base ), exif_segment( $tiff ) ) );
}

$p3   = icc( 'Synthetic Display P3' );
$srgb = icc( 'sRGB IEC61966-2.1' );

file_put_contents(
	OUT . '/meta-be.jpg',
	with_segments( jpeg( $base ), exif_segment( full_exif( false, 6 ) ) . xmp_segment( xmp() ) . icc_segments( $p3 ) . app( 0xED, iptc() ) . app( 0xFE, 'comment dropped' ) )
);
file_put_contents( OUT . '/meta-le.jpg', with_segments( jpeg( $base ), exif_segment( full_exif( true, 3 ) ) ) );
file_put_contents( OUT . '/icc-srgb.jpg', with_segments( jpeg( $base ), icc_segments( $srgb ) ) );
file_put_contents( OUT . '/icc-large.jpg', with_segments( jpeg( $base ), icc_segments( icc( 'Synthetic Large', 150000 ) ) ) );

// Extended XMP: main packet names the GUID; the extension is split in two segments.
$ext_packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"><photoshop:Source>' . str_repeat( 'S', 2000 ) . '</photoshop:Source></rdf:Description></rdf:RDF></x:xmpmeta>';
$guid       = strtoupper( md5( $ext_packet ) );
$half       = intdiv( strlen( $ext_packet ), 2 );
$ext        = '';
foreach ( array( 0 => substr( $ext_packet, 0, $half ), $half => substr( $ext_packet, $half ) ) as $offset => $part ) {
	$ext .= app( 0xE1, "http://ns.adobe.com/xmp/extension/\0" . $guid . u32be( strlen( $ext_packet ) ) . u32be( $offset ) . $part );
}
file_put_contents(
	OUT . '/xmp-extended.jpg',
	with_segments( jpeg( $base ), xmp_segment( xmp( array( '<xmpNote:HasExtendedXMP>' . $guid . '</xmpNote:HasExtendedXMP>' ) ) ) . $ext )
);

/*
 * Ultra HDR: primary JPEG with hdrgm/Container XMP and an MPF index, followed
 * by a gain-map JPEG. MPF offsets are relative to the MPF TIFF header.
 */
function mpf_payload( int $primary_size, int $gain_offset, int $gain_size ): string {
	$entries = u32be( 0x030000 ) . u32be( $primary_size ) . u32be( 0 ) . "\0\0\0\0"
		. u32be( 0 ) . u32be( $gain_size ) . u32be( $gain_offset ) . "\0\0\0\0";
	$ifd     = u16be( 3 )
		. u16be( 0xB000 ) . u16be( 7 ) . u32be( 4 ) . '0100'
		. u16be( 0xB001 ) . u16be( 4 ) . u32be( 1 ) . u32be( 2 )
		. u16be( 0xB002 ) . u16be( 7 ) . u32be( 32 ) . u32be( 50 )
		. u32be( 0 );
	return "MPF\0" . 'MM' . u16be( 42 ) . u32be( 8 ) . $ifd . $entries;
}

$gain_xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:hdrgm="http://ns.adobe.com/hdr-gain-map/1.0/" hdrgm:Version="1.0" hdrgm:GainMapMax="2.0" hdrgm:HDRCapacityMax="2.0"/></rdf:RDF></x:xmpmeta>';
$gain_px  = card( 32, 24 );
$gain_px->transformImageColorspace( Imagick::COLORSPACE_GRAY );
$gain     = with_segments( jpeg( $gain_px, 80 ), xmp_segment( $gain_xmp ) );
$hdr_xmp  = xmp(
	array(
		'<hdrgm:Version>1.0</hdrgm:Version>',
		'<Container:Directory xmlns:Container="http://ns.google.com/photos/1.0/container/" xmlns:Item="http://ns.google.com/photos/1.0/container/item/"><rdf:Seq><rdf:li rdf:parseType="Resource"><Container:Item Item:Semantic="Primary" Item:Mime="image/jpeg"/></rdf:li><rdf:li rdf:parseType="Resource"><Container:Item Item:Semantic="GainMap" Item:Mime="image/jpeg" Item:Length="' . strlen( $gain ) . '"/></rdf:li></rdf:Seq></Container:Directory>',
	)
);
$head        = exif_segment( full_exif( false, 1 ) ) . xmp_segment( $hdr_xmp ) . icc_segments( $p3 ) . app( 0xE2, "urn:iso:std:iso:ts:21496:-1\0\0\0\0\0" ) . app( 0xEB, 'JP' . str_repeat( "\0", 30 ) );
$placeholder = with_segments( jpeg( $base ), $head . app( 0xE2, mpf_payload( 0, 0, 0 ) ) );
$primary_len = strlen( $placeholder );
$mpf_header  = strpos( $placeholder, "MPF\0" ) + 4;
$primary     = with_segments( jpeg( $base ), $head . app( 0xE2, mpf_payload( $primary_len, $primary_len - $mpf_header, strlen( $gain ) ) ) );
file_put_contents( OUT . '/ultrahdr.jpg', $primary . $gain );

$cmyk = clone $base;
$cmyk->transformImageColorspace( Imagick::COLORSPACE_CMYK );
file_put_contents( OUT . '/cmyk.jpg', jpeg( $cmyk ) );

$gray = clone $base;
$gray->transformImageColorspace( Imagick::COLORSPACE_GRAY );
file_put_contents( OUT . '/gray.jpg', jpeg( $gray ) );

$prog = clone $base;
$prog->stripImage();
$prog->setImageFormat( 'jpeg' );
$prog->setInterlaceScheme( Imagick::INTERLACE_PLANE );
file_put_contents( OUT . '/progressive.jpg', $prog->getImagesBlob() );

/* --------------------------------------------------------------------- PNG */

function png_chunk( string $type, string $data ): string {
	return u32be( strlen( $data ) ) . $type . $data . u32be( crc32( $type . $data ) );
}

/** Inserts chunks after IHDR. */
function with_chunks( string $png, string $chunks ): string {
	$ihdr_end = 8 + 12 + 13;
	return substr( $png, 0, $ihdr_end ) . $chunks . substr( $png, $ihdr_end );
}

file_put_contents( OUT . '/rgb8.png', encode( $base, 'png24' ) );
$alpha = clone $base;
$alpha->setImageAlphaChannel( Imagick::ALPHACHANNEL_SET );
$alpha->evaluateImage( Imagick::EVALUATE_MULTIPLY, 0.5, Imagick::CHANNEL_ALPHA );
file_put_contents( OUT . '/rgba8.png', encode( $alpha, 'png32' ) );
file_put_contents( OUT . '/rgb16.png', encode( $base, 'png48' ) );
file_put_contents( OUT . '/gray.png', encode( $gray, 'png' ) );
$pal = clone $base;
$pal->quantizeImage( 16, Imagick::COLORSPACE_SRGB, 0, false, false );
file_put_contents( OUT . '/palette.png', encode( $pal, 'png8' ) );

file_put_contents(
	OUT . '/meta.png',
	with_chunks(
		encode( $base, 'png24' ),
		png_chunk( 'iCCP', "Synthetic P3\0\0" . gzcompress( $p3 ) )
		. png_chunk( 'pHYs', u32be( 11811 ) . u32be( 11811 ) . "\1" )
		. png_chunk( 'eXIf', full_exif( false, 1 ) )
		. png_chunk( 'iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . xmp() )
		. png_chunk( 'tEXt', "Copyright\0Copyright Test Co" )
		. png_chunk( 'tEXt', "Author\0Test Artist" )
		. png_chunk( 'tEXt', "Comment\0comment dropped" )
	)
);

/** Returns the concatenated IDAT payload of a PNG. */
function png_idat( string $png ): string {
	$data = '';
	for ( $i = 8; $i < strlen( $png ); ) {
		$len = unpack( 'N', substr( $png, $i, 4 ) )[1];
		if ( 'IDAT' === substr( $png, $i + 4, 4 ) ) {
			$data .= substr( $png, $i + 8, $len );
		}
		$i += 12 + $len;
	}
	return $data;
}

// Two-frame APNG assembled from chunks (Imagick's APNG writer needs ffmpeg).
$frames = array();
foreach ( array( '#d02020', '#2040d0' ) as $color ) {
	$frame = new Imagick();
	$frame->newImage( 32, 24, $color );
	$frames[] = encode( $frame, 'png24' );
}
$fctl = fn( int $seq ) => png_chunk( 'fcTL', u32be( $seq ) . u32be( 32 ) . u32be( 24 ) . u32be( 0 ) . u32be( 0 ) . u16be( 1 ) . u16be( 2 ) . "\0\0" );
file_put_contents(
	OUT . '/animated.png',
	substr( $frames[0], 0, 33 )
	. png_chunk( 'acTL', u32be( 2 ) . u32be( 0 ) )
	. $fctl( 0 ) . png_chunk( 'IDAT', png_idat( $frames[0] ) )
	. $fctl( 1 ) . png_chunk( 'fdAT', u32be( 2 ) . png_idat( $frames[1] ) )
	. png_chunk( 'IEND', '' )
);

/* -------------------------------------------------------------------- WebP */

file_put_contents( OUT . '/lossy.webp', encode( $base, 'webp', array( 'quality' => 90 ) ) );
file_put_contents( OUT . '/lossless.webp', encode( $base, 'webp', array( 'webp:lossless' => 'true' ) ) );
file_put_contents( OUT . '/alpha.webp', encode( $alpha, 'webp', array( 'quality' => 90 ) ) );

function riff_chunk( string $fourcc, string $data ): string {
	return $fourcc . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' );
}

/** Wraps a simple VP8 WebP in VP8X with ICCP, EXIF and XMP chunks. */
function webp_with_meta( string $webp, int $w, int $h, string $icc, string $exif, string $xmp ): string {
	$image = substr( $webp, 12 ); // The VP8 chunk.
	$flags = 0x20 | 0x08 | 0x04;
	$vp8x  = chr( $flags ) . "\0\0\0" . substr( pack( 'V', $w - 1 ), 0, 3 ) . substr( pack( 'V', $h - 1 ), 0, 3 );
	$body  = 'WEBP' . riff_chunk( 'VP8X', $vp8x ) . riff_chunk( 'ICCP', $icc ) . $image . riff_chunk( 'EXIF', $exif ) . riff_chunk( 'XMP ', $xmp );
	return 'RIFF' . pack( 'V', strlen( $body ) ) . $body;
}

file_put_contents( OUT . '/meta.webp', webp_with_meta( encode( $base, 'webp', array( 'quality' => 90 ) ), 64, 48, $p3, full_exif( true, 1 ), xmp() ) );

$anim = new Imagick();
foreach ( array( '#d02020', '#2040d0' ) as $color ) {
	$frame = new Imagick();
	$frame->newImage( 32, 24, $color );
	$frame->setImageFormat( 'webp' );
	$frame->setImageDelay( 50 );
	$anim->addImage( $frame );
}
$anim->setFormat( 'webp' );
file_put_contents( OUT . '/animated.webp', $anim->getImagesBlob() );

/* --------------------------------------------------------------- not ours */

file_put_contents( OUT . '/not-supported.gif', encode( $base, 'gif' ) );

/* ------------------------------------------------------------ large images */

// 4000×3000 (12 MP): over WordPress's big image threshold (2560 px), so an
// upload gets a "-scaled" main file and keeps the upload as original_image.
// Each must leave the plugin something to remove from WordPress's own scaled
// file, not only from the upload, or the main file is skipped as not smaller.
//
// JPEG: a photo-like texture (seeded plasma, made small and enlarged) with
// enough detail that MozJPEG beats WordPress's encoder; a smoother one doesn't.
Imagick::setSeed( 1 );
$large = new Imagick();
$large->newPseudoImage( 700, 525, 'plasma:#30a050-#f0e0a0' );
$large->resizeImage( 4000, 3000, Imagick::FILTER_LANCZOS, 1 );
$large->setImageColorspace( Imagick::COLORSPACE_SRGB );
file_put_contents( OUT . '/large.jpg', jpeg( $large, 85 ) );

// PNG: a flat-color graphic, saved with fast compression as many exporters
// do. WordPress writes its scaled copy as truecolor; oxipng can use a palette.
// (The gradient test card is already as small as oxipng makes it.)
$flat = new Imagick();
$flat->newImage( 4000, 3000, '#f0e0a0' );
$draw = new ImagickDraw();
$draw->setFillColor( '#d02020' );
$draw->rectangle( 0, 0, 1000, 750 );
$draw->setFillColor( '#30a050' );
$draw->rectangle( 1333, 1000, 2666, 2000 );
$draw->setFillColor( '#2040d0' );
$draw->rectangle( 3000, 2250, 3999, 2999 );
$draw->setFillColor( '#202020' );
$draw->circle( 2000, 1500, 2375, 1500 );
$flat->drawImage( $draw );
$flat->setImageColorspace( Imagick::COLORSPACE_SRGB );
file_put_contents( OUT . '/large.png', encode( $flat, 'png24', array( 'png:compression-level' => 1 ) ) );

foreach ( glob( OUT . '/*' ) as $file ) {
	printf( "%-24s %7d\n", basename( $file ), filesize( $file ) );
}
