/**
 * Writes a metadata bundle (from policy.collectMetadata) into a freshly
 * encoded image of the same format.
 */
import { concat, latin1 } from '../formats/bytes';
import { iccSegments, parseJpeg, segment } from '../formats/jpeg';
import { chunk, parsePng } from '../formats/png';
import {
	VP8X_ALPHA,
	VP8X_EXIF,
	VP8X_ICC,
	VP8X_XMP,
	parseWebp,
	riffChunk,
	riffFile,
	vp8xChunk,
} from '../formats/webp';

const EXIF_HEADER = latin1( 'Exif\0\0' );
const XMP_HEADER = latin1( 'http://ns.adobe.com/xap/1.0/\0' );
const XMP_EXT_HEADER = latin1( 'http://ns.adobe.com/xmp/extension/\0' );
const MAX_SEGMENT_PAYLOAD = 0xffff - 2;

/** Segments the JPEG writer owns; any the encoder emitted are replaced. */
const JPEG_MANAGED = new Set( [
	'exif',
	'xmp',
	'xmp-ext',
	'icc',
	'iso-gainmap',
	'iptc',
	'comment',
	'mpf',
	'jumbf',
] );

/** Chunks the PNG writer owns; any the encoder emitted are replaced. */
const PNG_MANAGED = new Set( [
	'iCCP',
	'sRGB',
	'gAMA',
	'cHRM',
	'cICP',
	'mDCV',
	'cLLI',
	'pHYs',
	'eXIf',
	'tEXt',
	'zTXt',
	'iTXt',
	'tIME',
] );

/**
 * @param {Uint8Array} encoded Codec output.
 * @param {Object}     bundle  Metadata bundle.
 * @param {string[]}   lost    Collects keys that could not be written.
 * @return {Uint8Array} JPEG with metadata.
 */
function writeJpeg( encoded, bundle, lost ) {
	const { segments, headerEnd } = parseJpeg( encoded );
	const fits = ( header, payload, key ) => {
		if ( header.length + payload.length > MAX_SEGMENT_PAYLOAD ) {
			lost.push( key );
			return false;
		}
		return true;
	};

	const inserted = [];
	if ( bundle.exif && fits( EXIF_HEADER, bundle.exif, 'exif' ) ) {
		inserted.push(
			segment( 0xe1, concat( [ EXIF_HEADER, bundle.exif ] ) )
		);
	}
	if ( bundle.xmp && fits( XMP_HEADER, bundle.xmp, 'xmp' ) ) {
		inserted.push( segment( 0xe1, concat( [ XMP_HEADER, bundle.xmp ] ) ) );
	}
	for ( const ext of bundle.xmpExtended ) {
		inserted.push( segment( 0xe1, concat( [ XMP_EXT_HEADER, ext ] ) ) );
	}
	if ( bundle.icc ) {
		inserted.push( ...iccSegments( bundle.icc ) );
	}
	for ( const iso of bundle.isoGainMap || [] ) {
		inserted.push( segment( 0xe2, iso ) );
	}
	if ( bundle.iptc && fits( new Uint8Array( 0 ), bundle.iptc, 'iptc' ) ) {
		inserted.push( segment( 0xed, bundle.iptc ) );
	}
	inserted.push( ...bundle.jpegOther );
	// MPF last; its offsets are fixed up once the file is complete.
	if ( bundle.mpf ) {
		inserted.push( segment( 0xe2, bundle.mpf ) );
	}

	// Encoder's JFIF (if any) stays first, then ours, then its other segments.
	const keep = segments.filter( ( s ) => ! JPEG_MANAGED.has( s.kind ) );
	const jfif = keep.filter( ( s ) => s.kind === 'jfif' );
	const rest = keep.filter( ( s ) => s.kind !== 'jfif' );
	const bytesOf = ( s ) => encoded.subarray( s.offset, s.end );
	return concat( [
		encoded.subarray( 0, 2 ),
		...jfif.map( bytesOf ),
		...inserted,
		...rest.map( bytesOf ),
		encoded.subarray( headerEnd ),
	] );
}

/**
 * @param {Uint8Array} encoded Codec output.
 * @param {Object}     bundle  Metadata bundle.
 * @return {Uint8Array} PNG with metadata, all placed right after IHDR.
 */
function writePng( encoded, bundle ) {
	const { chunks } = parsePng( encoded );
	const inserted = bundle.pngChunks.map( ( c ) => chunk( c.type, c.data ) );
	if ( bundle.exif ) {
		inserted.push( chunk( 'eXIf', bundle.exif ) );
	}
	if ( bundle.xmp ) {
		// iTXt: keyword, NUL, not compressed, method 0, empty language and translated keyword.
		inserted.push(
			chunk(
				'iTXt',
				concat( [
					latin1( 'XML:com.adobe.xmp\0\0\0\0\0' ),
					bundle.xmp,
				] )
			)
		);
	}
	const bytesOf = ( c ) => encoded.subarray( c.offset, c.end );
	const [ ihdr, ...others ] = chunks;
	return concat( [
		encoded.subarray( 0, 8 ),
		bytesOf( ihdr ),
		...inserted,
		...others.filter( ( c ) => ! PNG_MANAGED.has( c.type ) ).map( bytesOf ),
	] );
}

/**
 * @param {Uint8Array} encoded Codec output.
 * @param {Object}     bundle  Metadata bundle.
 * @return {Uint8Array} WebP with metadata (extended format when needed).
 */
function writeWebp( encoded, bundle ) {
	if ( ! bundle.icc && ! bundle.exif && ! bundle.xmp ) {
		return encoded;
	}
	const webp = parseWebp( encoded );
	const image = webp.chunks.filter( ( c ) =>
		[ 'ALPH', 'VP8 ', 'VP8L' ].includes( c.fourcc )
	);
	const flags =
		( bundle.icc ? VP8X_ICC : 0 ) |
		( webp.alpha ? VP8X_ALPHA : 0 ) |
		( bundle.exif ? VP8X_EXIF : 0 ) |
		( bundle.xmp ? VP8X_XMP : 0 );
	return riffFile( [
		vp8xChunk( flags, webp.width, webp.height ),
		...( bundle.icc ? [ riffChunk( 'ICCP', bundle.icc ) ] : [] ),
		...image.map( ( c ) => riffChunk( c.fourcc, c.data ) ),
		...( bundle.exif ? [ riffChunk( 'EXIF', bundle.exif ) ] : [] ),
		...( bundle.xmp ? [ riffChunk( 'XMP ', bundle.xmp ) ] : [] ),
	] );
}

/**
 * @param {'jpeg'|'png'|'webp'} format
 * @param {Uint8Array}          encoded Codec output.
 * @param {Object}              bundle  Metadata bundle.
 * @return {{ bytes: Uint8Array, lost: string[] }} Output and keys that could not be written.
 */
export function writeMetadata( format, encoded, bundle ) {
	const lost = [];
	const writers = { jpeg: writeJpeg, png: writePng, webp: writeWebp };
	return { bytes: writers[ format ]( encoded, bundle, lost ), lost };
}
