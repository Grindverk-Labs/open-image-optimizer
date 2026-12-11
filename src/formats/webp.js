/**
 * WebP (RIFF) chunk parser and writer.
 */
import {
	FormatError,
	ascii,
	concat,
	latin1,
	le24,
	le32,
	startsWith,
	u16le,
	u24le,
	u32le,
} from './bytes';

export const VP8X_ICC = 0x20;
export const VP8X_ALPHA = 0x10;
export const VP8X_EXIF = 0x08;
export const VP8X_XMP = 0x04;
const VP8X_ANIMATION = 0x02;

/** Maximum chunks accepted in one WebP RIFF container. */
const MAX_CHUNKS = 10000;

/**
 * @typedef {Object} WebpChunk
 * @property {string}     fourcc Chunk type (note 'VP8 ' and 'XMP ' end in a space).
 * @property {number}     offset Offset of the FourCC.
 * @property {Uint8Array} data   Chunk payload (without padding).
 */

/**
 * @param {Uint8Array} bytes
 * @return {{ chunks: WebpChunk[], width: number, height: number, alpha: boolean, animated: boolean, lossless: boolean, flags: number }} Structure.
 */
export function parseWebp( bytes ) {
	if ( ! startsWith( bytes, 'RIFF' ) || ! startsWith( bytes, 'WEBP', 8 ) ) {
		throw new FormatError( 'Not a WebP' );
	}
	const riffEnd = Math.min( bytes.length, 8 + u32le( bytes, 4 ) );
	const chunks = [];
	for ( let i = 12; i + 8 <= riffEnd; ) {
		if ( chunks.length >= MAX_CHUNKS ) {
			throw new FormatError( 'Too many WebP chunks' );
		}
		const fourcc = ascii( bytes, i, 4 );
		const size = u32le( bytes, i + 4 );
		if ( i + 8 + size > riffEnd ) {
			throw new FormatError( `Truncated WebP ${ fourcc } chunk` );
		}
		chunks.push( {
			fourcc,
			offset: i,
			data: bytes.subarray( i + 8, i + 8 + size ),
		} );
		i += 8 + size + ( size & 1 );
	}
	if ( ! chunks.length ) {
		throw new FormatError( 'WebP has no chunks' );
	}

	const find = ( fourcc ) => chunks.find( ( c ) => c.fourcc === fourcc );
	const vp8x = find( 'VP8X' );
	const vp8 = find( 'VP8 ' );
	const vp8l = find( 'VP8L' );
	const hasAnimChunk = Boolean( find( 'ANIM' ) || find( 'ANMF' ) );
	const info = {
		chunks,
		flags: 0,
		width: 0,
		height: 0,
		alpha: false,
		animated: hasAnimChunk,
		lossless: !! vp8l,
	};

	if ( vp8x ) {
		if ( vp8x.data.length < 10 ) {
			throw new FormatError( 'Short VP8X chunk' );
		}
		info.flags = vp8x.data[ 0 ];
		info.width = u24le( vp8x.data, 4 ) + 1;
		info.height = u24le( vp8x.data, 7 ) + 1;
		info.alpha = !! ( info.flags & VP8X_ALPHA ) || !! find( 'ALPH' );
		info.animated = !! ( info.flags & VP8X_ANIMATION ) || hasAnimChunk;
	} else if ( vp8 ) {
		// Key frame: 3-byte frame tag, start code 9d 01 2a, then 14-bit dimensions.
		const d = vp8.data;
		if (
			d.length < 10 ||
			d[ 3 ] !== 0x9d ||
			d[ 4 ] !== 0x01 ||
			d[ 5 ] !== 0x2a
		) {
			throw new FormatError( 'Bad VP8 frame header' );
		}
		info.width = u16le( d, 6 ) & 0x3fff;
		info.height = u16le( d, 8 ) & 0x3fff;
	} else if ( vp8l ) {
		const d = vp8l.data;
		if ( d.length < 5 || d[ 0 ] !== 0x2f ) {
			throw new FormatError( 'Bad VP8L header' );
		}
		const bits = u32le( d, 1 );
		info.width = ( bits & 0x3fff ) + 1;
		info.height = ( ( bits >>> 14 ) & 0x3fff ) + 1;
		info.alpha = !! ( ( bits >>> 28 ) & 1 );
	} else {
		throw new FormatError( 'WebP has no image data' );
	}
	return info;
}

/**
 * @param {string}     fourcc
 * @param {Uint8Array} data
 * @return {Uint8Array} FourCC + size + data (+ pad byte when odd).
 */
export function riffChunk( fourcc, data ) {
	return concat( [
		latin1( fourcc ),
		le32( data.length ),
		data,
		data.length & 1 ? new Uint8Array( 1 ) : new Uint8Array( 0 ),
	] );
}

/**
 * @param {Uint8Array[]} chunks Encoded chunks.
 * @return {Uint8Array} Complete RIFF WebP file.
 */
export function riffFile( chunks ) {
	const body = concat( [ latin1( 'WEBP' ), ...chunks ] );
	return concat( [ latin1( 'RIFF' ), le32( body.length ), body ] );
}

/**
 * @param {number} flags
 * @param {number} width
 * @param {number} height
 * @return {Uint8Array} Encoded VP8X chunk.
 */
export function vp8xChunk( flags, width, height ) {
	return riffChunk(
		'VP8X',
		concat( [
			new Uint8Array( [ flags, 0, 0, 0 ] ),
			le24( width - 1 ),
			le24( height - 1 ),
		] )
	);
}
