/**
 * JPEG segment parser. Reads markers up to the first scan, then walks the
 * entropy-coded data (and any further scans of a progressive file) to find
 * the primary image's EOI, so data appended after it (an Ultra HDR gain map)
 * is reported separately.
 */
import { FormatError, be16, concat, latin1, startsWith, u16be } from './bytes';

const SOF_MARKERS = new Set( [
	0xc0, 0xc1, 0xc2, 0xc3, 0xc5, 0xc6, 0xc7, 0xc9, 0xca, 0xcb, 0xcd, 0xce,
	0xcf,
] );
const PROGRESSIVE = new Set( [ 0xc2, 0xc6, 0xca, 0xce ] );

const SIGNATURES = {
	exif: 'Exif\0\0',
	xmp: 'http://ns.adobe.com/xap/1.0/\0',
	xmpExt: 'http://ns.adobe.com/xmp/extension/\0',
	icc: 'ICC_PROFILE\0',
	mpf: 'MPF\0',
	isoGainMap: 'urn:iso:std:iso:ts:21496:-1\0',
	iptc: 'Photoshop 3.0\0',
	jfif: 'JFIF\0',
	adobe: 'Adobe',
};

/** Largest ICC chunk payload per APP2 segment: 65535 - 2 (length) - 14 (header). */
export const ICC_CHUNK = 65519;

/** Maximum header segments accepted in one JPEG file. */
const MAX_SEGMENTS = 10000;

/**
 * Markers that carry no length field (TEM, SOI, EOI, RST0..RST7).
 *
 * @param {number} marker Second marker byte.
 * @return {boolean} True when the marker has no payload length.
 */
const isStandaloneMarker = ( marker ) =>
	marker === 0x01 ||
	marker === 0xd8 ||
	marker === 0xd9 ||
	( marker >= 0xd0 && marker <= 0xd7 );

/**
 * @param {number}     marker
 * @param {Uint8Array} data   Segment payload (after the length field).
 * @return {string} Segment kind.
 */
function classify( marker, data ) {
	switch ( marker ) {
		case 0xe0:
			return startsWith( data, SIGNATURES.jfif ) ? 'jfif' : 'app0';
		case 0xe1:
			if ( startsWith( data, SIGNATURES.exif ) ) {
				return 'exif';
			}
			if ( startsWith( data, SIGNATURES.xmp ) ) {
				return 'xmp';
			}
			return startsWith( data, SIGNATURES.xmpExt ) ? 'xmp-ext' : 'app1';
		case 0xe2:
			if ( startsWith( data, SIGNATURES.icc ) ) {
				return 'icc';
			}
			if ( startsWith( data, SIGNATURES.isoGainMap ) ) {
				return 'iso-gainmap';
			}
			return startsWith( data, SIGNATURES.mpf ) ? 'mpf' : 'app2';
		case 0xeb:
			return 'jumbf';
		case 0xed:
			return startsWith( data, SIGNATURES.iptc ) ? 'iptc' : 'app13';
		case 0xee:
			return startsWith( data, SIGNATURES.adobe ) ? 'adobe' : 'app14';
		case 0xfe:
			return 'comment';
		default:
			return marker >= 0xe0 && marker <= 0xef
				? `app${ marker - 0xe0 }`
				: 'table';
	}
}

/**
 * @typedef {Object} JpegSegment
 * @property {number}     marker Second marker byte.
 * @property {string}     kind   Classification (exif, xmp, icc, mpf, …).
 * @property {number}     offset Offset of the 0xFF marker byte.
 * @property {number}     end    Offset just past the segment.
 * @property {Uint8Array} data   Payload after the length field.
 */

/**
 * @param {Uint8Array} bytes
 * @return {{ segments: JpegSegment[], sof: Object, headerEnd: number, eoi: number, trailing: Uint8Array }} Structure.
 */
export function parseJpeg( bytes ) {
	if ( bytes[ 0 ] !== 0xff || bytes[ 1 ] !== 0xd8 ) {
		throw new FormatError( 'Not a JPEG' );
	}

	const segments = [];
	let sof = null;
	let i = 2;

	// Header segments, up to the first SOS.
	for (;;) {
		while ( bytes[ i ] === 0xff && bytes[ i + 1 ] === 0xff ) {
			i++; // Fill bytes.
		}
		if ( i + 2 > bytes.length || bytes[ i ] !== 0xff ) {
			throw new FormatError( 'Truncated JPEG header' );
		}
		const marker = bytes[ i + 1 ];
		if ( marker === 0xda ) {
			break;
		}
		if ( marker === 0xd9 ) {
			throw new FormatError( 'JPEG ended before scan' );
		}
		if ( isStandaloneMarker( marker ) ) {
			i += 2;
			continue;
		}
		if ( i + 4 > bytes.length ) {
			throw new FormatError( 'Truncated JPEG header' );
		}
		if ( segments.length >= MAX_SEGMENTS ) {
			throw new FormatError( 'Too many JPEG segments' );
		}
		const length = u16be( bytes, i + 2 );
		const end = i + 2 + length;
		if ( length < 2 || end > bytes.length ) {
			throw new FormatError( 'Bad JPEG segment length' );
		}
		const data = bytes.subarray( i + 4, end );
		if ( SOF_MARKERS.has( marker ) ) {
			if ( data.length < 6 ) {
				throw new FormatError( 'Truncated JPEG frame header' );
			}
			sof = {
				marker,
				precision: data[ 0 ],
				height: u16be( data, 1 ),
				width: u16be( data, 3 ),
				components: data[ 5 ],
				progressive: PROGRESSIVE.has( marker ),
			};
		}
		segments.push( {
			marker,
			kind: classify( marker, data ),
			offset: i,
			end,
			data,
		} );
		i = end;
	}

	if ( ! sof ) {
		throw new FormatError( 'JPEG has no frame header' );
	}
	const headerEnd = i;

	// Walk scans and inter-scan segments until the primary EOI.
	let eoi = -1;
	while ( i < bytes.length - 1 ) {
		if ( bytes[ i ] !== 0xff ) {
			throw new FormatError( 'Bad JPEG marker in scan' );
		}
		const marker = bytes[ i + 1 ];
		if ( marker === 0xd9 ) {
			eoi = i + 2;
			break;
		}
		if ( isStandaloneMarker( marker ) ) {
			i += 2;
			continue;
		}
		if ( i + 4 > bytes.length ) {
			throw new FormatError( 'Truncated JPEG segment' );
		}
		const length = u16be( bytes, i + 2 );
		if ( length < 2 || i + 2 + length > bytes.length ) {
			throw new FormatError( 'Bad JPEG segment length' );
		}
		i += 2 + length;
		if ( marker === 0xda ) {
			// Entropy-coded data: stop at a marker that isn't stuffing or RSTn.
			while ( i < bytes.length - 1 ) {
				if ( bytes[ i ] === 0xff ) {
					const next = bytes[ i + 1 ];
					if (
						next !== 0x00 &&
						next !== 0xff &&
						( next < 0xd0 || next > 0xd7 )
					) {
						break;
					}
				}
				i++;
			}
		} else {
			while ( bytes[ i ] === 0xff && bytes[ i + 1 ] === 0xff ) {
				i++;
			}
		}
	}
	if ( eoi < 0 ) {
		throw new FormatError( 'JPEG has no end of image' );
	}

	return { segments, sof, headerEnd, eoi, trailing: bytes.subarray( eoi ) };
}

/**
 * Reassembles an ICC profile from its APP2 chunks (ordered by sequence number).
 *
 * @param {JpegSegment[]} segments
 * @return {Uint8Array|null} Profile bytes.
 */
export function readIcc( segments ) {
	const chunks = segments
		.filter( ( s ) => s.kind === 'icc' && s.data.length >= 14 )
		.map( ( s ) => ( { seq: s.data[ 12 ], bytes: s.data.subarray( 14 ) } ) )
		.sort( ( a, b ) => a.seq - b.seq );
	return chunks.length ? concat( chunks.map( ( c ) => c.bytes ) ) : null;
}

/**
 * Splits an ICC profile into APP2 segments (marker and length included).
 *
 * @param {Uint8Array} profile
 * @return {Uint8Array[]} Segments.
 */
export function iccSegments( profile ) {
	const count = Math.ceil( profile.length / ICC_CHUNK );
	const out = [];
	for ( let n = 0; n < count; n++ ) {
		const part = profile.subarray( n * ICC_CHUNK, ( n + 1 ) * ICC_CHUNK );
		out.push(
			segment(
				0xe2,
				concat( [
					latin1( SIGNATURES.icc ),
					new Uint8Array( [ n + 1, count ] ),
					part,
				] )
			)
		);
	}
	return out;
}

/**
 * Builds one marker segment.
 *
 * @param {number}     marker
 * @param {Uint8Array} payload
 * @return {Uint8Array} Segment bytes.
 */
export function segment( marker, payload ) {
	if ( payload.length + 2 > 0xffff ) {
		throw new RangeError( 'JPEG segment too large' );
	}
	return concat( [
		new Uint8Array( [ 0xff, marker ] ),
		be16( payload.length + 2 ),
		payload,
	] );
}

/**
 * @param {JpegSegment} s
 * @return {Uint8Array} Payload without the kind's signature prefix.
 */
export function body( s ) {
	const prefix = {
		exif: SIGNATURES.exif,
		xmp: SIGNATURES.xmp,
		'xmp-ext': SIGNATURES.xmpExt,
		mpf: SIGNATURES.mpf,
	}[ s.kind ];
	return prefix ? s.data.subarray( prefix.length ) : s.data;
}

/**
 * Adobe APP14 transform flag: 2 means YCCK (CMYK encoded as YCC).
 *
 * @param {JpegSegment[]} segments
 * @return {number|null} Transform, or null when absent.
 */
export function adobeTransform( segments ) {
	const s = segments.find( ( seg ) => seg.kind === 'adobe' );
	return s && s.data.length >= 12 ? s.data[ 11 ] : null;
}
