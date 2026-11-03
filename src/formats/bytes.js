/**
 * Byte helpers shared by the container parsers and writers. All functions
 * take Uint8Array input and never copy unless they return new bytes.
 */

export const u16be = ( b, o ) => ( b[ o ] << 8 ) | b[ o + 1 ];
export const u16le = ( b, o ) => b[ o ] | ( b[ o + 1 ] << 8 );
export const u24le = ( b, o ) =>
	b[ o ] | ( b[ o + 1 ] << 8 ) | ( b[ o + 2 ] << 16 );
export const u32be = ( b, o ) =>
	( ( b[ o ] << 24 ) |
		( b[ o + 1 ] << 16 ) |
		( b[ o + 2 ] << 8 ) |
		b[ o + 3 ] ) >>>
	0;
export const u32le = ( b, o ) =>
	( b[ o ] |
		( b[ o + 1 ] << 8 ) |
		( b[ o + 2 ] << 16 ) |
		( b[ o + 3 ] << 24 ) ) >>>
	0;

/**
 * @param {Uint8Array} b
 * @param {number}     o
 * @param {number}     n
 * @return {string} Latin-1 decoded bytes.
 */
export function ascii( b, o, n ) {
	let s = '';
	const end = Math.min( b.length, o + n );
	for ( let i = o; i < end; i++ ) {
		s += String.fromCharCode( b[ i ] );
	}
	return s;
}

/**
 * @param {Uint8Array} b
 * @param {string}     text Latin-1 signature.
 * @param {number}     [o]  Offset.
 * @return {boolean} Whether b contains text at o.
 */
export function startsWith( b, text, o = 0 ) {
	if ( b.length < o + text.length ) {
		return false;
	}
	for ( let i = 0; i < text.length; i++ ) {
		if ( b[ o + i ] !== text.charCodeAt( i ) ) {
			return false;
		}
	}
	return true;
}

/**
 * @param {string} text Latin-1 text.
 * @return {Uint8Array} Its bytes.
 */
export function latin1( text ) {
	const out = new Uint8Array( text.length );
	for ( let i = 0; i < text.length; i++ ) {
		out[ i ] = text.charCodeAt( i ) & 0xff;
	}
	return out;
}

/**
 * @param {Uint8Array[]} parts
 * @return {Uint8Array} One buffer holding every part in order.
 */
export function concat( parts ) {
	const out = new Uint8Array( parts.reduce( ( n, p ) => n + p.length, 0 ) );
	let o = 0;
	for ( const part of parts ) {
		out.set( part, o );
		o += part.length;
	}
	return out;
}

export const be16 = ( v ) => new Uint8Array( [ ( v >> 8 ) & 0xff, v & 0xff ] );
export const be32 = ( v ) =>
	new Uint8Array( [
		( v >>> 24 ) & 0xff,
		( v >> 16 ) & 0xff,
		( v >> 8 ) & 0xff,
		v & 0xff,
	] );
export const le24 = ( v ) =>
	new Uint8Array( [ v & 0xff, ( v >> 8 ) & 0xff, ( v >> 16 ) & 0xff ] );
export const le32 = ( v ) =>
	new Uint8Array( [
		v & 0xff,
		( v >> 8 ) & 0xff,
		( v >> 16 ) & 0xff,
		( v >>> 24 ) & 0xff,
	] );

let crcTable;

/**
 * CRC-32 as used by PNG and zlib.
 *
 * @param {Uint8Array} b
 * @return {number} Unsigned CRC.
 */
export function crc32( b ) {
	if ( ! crcTable ) {
		crcTable = new Uint32Array( 256 );
		for ( let n = 0; n < 256; n++ ) {
			let c = n;
			for ( let k = 0; k < 8; k++ ) {
				c = c & 1 ? 0xedb88320 ^ ( c >>> 1 ) : c >>> 1;
			}
			crcTable[ n ] = c >>> 0;
		}
	}
	let crc = 0xffffffff;
	for ( let i = 0; i < b.length; i++ ) {
		crc = crcTable[ ( crc ^ b[ i ] ) & 0xff ] ^ ( crc >>> 8 );
	}
	return ( crc ^ 0xffffffff ) >>> 0;
}

/**
 * Thrown when a file's structure cannot be parsed.
 */
export class FormatError extends Error {
	constructor( message ) {
		super( message );
		this.name = 'FormatError';
		this.code = 'corrupt';
	}
}
