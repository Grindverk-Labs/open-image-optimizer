/**
 * Ultra HDR / multi-picture JPEG support (D1).
 *
 * The images appended after the primary (an HDR gain map) are kept byte for
 * byte. Their MPF index entries hold offsets relative to the MPF header,
 * which moves when the primary is re-encoded, so the index is rebuilt.
 * Secondary images are located by their MPF offsets (what decoders use);
 * the primary-size field written by cameras is not trusted.
 */
import { concat } from '../formats/bytes';
import { parseJpeg } from '../formats/jpeg';

const MP_ENTRY = 0xb002;

/**
 * @param {Uint8Array} mp MPF payload after "MPF\0" (a TIFF structure).
 * @return {{ le: boolean, entriesAt: number, entries: Array<{size: number, offset: number}> }} Index.
 */
function parseIndex( mp ) {
	const le = mp[ 0 ] === 0x49;
	if ( ! le && mp[ 0 ] !== 0x4d ) {
		throw new Error( 'bad MPF byte order' );
	}
	const view = new DataView( mp.buffer, mp.byteOffset, mp.byteLength );
	const ifd = view.getUint32( 4, le );
	const count = view.getUint16( ifd, le );
	for ( let n = 0; n < count; n++ ) {
		const at = ifd + 2 + n * 12;
		if ( view.getUint16( at, le ) !== MP_ENTRY ) {
			continue;
		}
		const bytes = view.getUint32( at + 4, le );
		const entriesAt = bytes <= 4 ? at + 8 : view.getUint32( at + 8, le );
		const entries = [];
		for ( let e = 0; e < bytes / 16; e++ ) {
			entries.push( {
				size: view.getUint32( entriesAt + e * 16 + 4, le ),
				offset: view.getUint32( entriesAt + e * 16 + 8, le ),
			} );
		}
		return { le, entriesAt, entries };
	}
	throw new Error( 'MPF has no MP entries' );
}

/**
 * Checks that the source's appended images can be carried over.
 *
 * @param {Object} info inspect() result for a JPEG with gainMap set.
 * @return {{ mpf: Uint8Array, images: Array<{ at: number, size: number }>, trailing: Uint8Array }|null} Plan, or null when it can't be kept.
 */
export function planGainMap( info ) {
	const { segments, eoi, trailing } = info.container;
	const mpfSegment = segments.find( ( s ) => s.kind === 'mpf' );
	if ( ! mpfSegment ) {
		return null;
	}
	try {
		const mp = mpfSegment.data.subarray( 4 );
		const header = mpfSegment.offset + 8; // Marker, length, "MPF\0".
		const { entries } = parseIndex( mp );
		if ( entries.length < 2 || entries[ 0 ].offset !== 0 ) {
			return null;
		}
		const images = entries
			.slice( 1 )
			.map( ( e ) => ( { at: header + e.offset - eoi, size: e.size } ) );
		const valid = images.every(
			( img ) =>
				img.at >= 0 &&
				img.at + img.size <= trailing.length &&
				trailing[ img.at ] === 0xff &&
				trailing[ img.at + 1 ] === 0xd8
		);
		return valid ? { mpf: mpfSegment.data, images, trailing } : null;
	} catch {
		return null;
	}
}

/**
 * Rewrites the MPF index inside `primary` for its new size and appends the
 * original trailing images.
 *
 * @param {Uint8Array} primary Re-encoded primary, already holding the plan's MPF segment.
 * @param {Object}     plan    From planGainMap().
 * @return {Uint8Array} Complete multi-picture JPEG.
 */
export function attachGainMap( primary, plan ) {
	const out = primary.slice();
	const mpfSegment = parseJpeg( out ).segments.find(
		( s ) => s.kind === 'mpf'
	);
	const header = mpfSegment.offset + 8;
	const mp = out.subarray( header, mpfSegment.end );
	const { le, entriesAt } = parseIndex( mp );
	const view = new DataView( mp.buffer, mp.byteOffset, mp.byteLength );

	view.setUint32( entriesAt + 4, out.length, le );
	plan.images.forEach( ( img, n ) => {
		view.setUint32(
			entriesAt + ( n + 1 ) * 16 + 8,
			out.length + img.at - header,
			le
		);
	} );
	return concat( [ out, plan.trailing ] );
}
