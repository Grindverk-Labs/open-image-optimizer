/**
 * PNG chunk parser and writer.
 */
import {
	FormatError,
	ascii,
	be32,
	concat,
	crc32,
	latin1,
	startsWith,
	u32be,
} from './bytes';

export const SIGNATURE = '\x89PNG\r\n\x1a\n';

/** Maximum chunks accepted in one PNG file. */
const MAX_CHUNKS = 10000;

/**
 * @typedef {Object} PngChunk
 * @property {string}     type   Four-letter chunk type.
 * @property {number}     offset Offset of the length field.
 * @property {number}     end    Offset just past the CRC.
 * @property {Uint8Array} data   Chunk data.
 */

/**
 * @param {Uint8Array} bytes
 * @return {{ chunks: PngChunk[], ihdr: Object, animated: boolean }} Structure.
 */
export function parsePng( bytes ) {
	if ( ! startsWith( bytes, SIGNATURE ) ) {
		throw new FormatError( 'Not a PNG' );
	}
	const chunks = [];
	let animated = false;
	let seenIdat = false;
	for ( let i = 8; i < bytes.length; ) {
		if ( chunks.length >= MAX_CHUNKS ) {
			throw new FormatError( 'Too many PNG chunks' );
		}
		if ( i + 12 > bytes.length ) {
			throw new FormatError( 'Truncated PNG chunk' );
		}
		const length = u32be( bytes, i );
		const type = ascii( bytes, i + 4, 4 );
		const end = i + 12 + length;
		if ( end > bytes.length ) {
			throw new FormatError( `Truncated PNG ${ type } chunk` );
		}
		const data = bytes.subarray( i + 8, i + 8 + length );
		chunks.push( { type, offset: i, end, data } );
		if ( type === 'IDAT' ) {
			seenIdat = true;
		}
		// APNG requires acTL before the first IDAT.
		if ( type === 'acTL' && ! seenIdat ) {
			animated = true;
		}
		i = end;
		if ( type === 'IEND' ) {
			break;
		}
	}
	const ihdr = chunks[ 0 ];
	if ( ! ihdr || ihdr.type !== 'IHDR' || ihdr.data.length < 13 ) {
		throw new FormatError( 'PNG has no IHDR' );
	}
	return {
		chunks,
		animated,
		ihdr: {
			width: u32be( ihdr.data, 0 ),
			height: u32be( ihdr.data, 4 ),
			bitDepth: ihdr.data[ 8 ],
			colorType: ihdr.data[ 9 ],
			interlace: ihdr.data[ 12 ],
		},
	};
}

/**
 * @param {string}     type Four-letter chunk type.
 * @param {Uint8Array} data Chunk data.
 * @return {Uint8Array} Length + type + data + CRC.
 */
export function chunk( type, data ) {
	const typed = concat( [ latin1( type ), data ] );
	return concat( [ be32( data.length ), typed, be32( crc32( typed ) ) ] );
}

/**
 * Keyword of a tEXt, zTXt or iTXt chunk.
 *
 * @param {PngChunk} c
 * @return {string} Keyword, or '' for other chunk types.
 */
export function textKeyword( c ) {
	if ( c.type !== 'tEXt' && c.type !== 'zTXt' && c.type !== 'iTXt' ) {
		return '';
	}
	const nul = c.data.indexOf( 0 );
	return ascii( c.data, 0, nul < 0 ? Math.min( 79, c.data.length ) : nul );
}
