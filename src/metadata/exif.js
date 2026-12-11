/**
 * EXIF (TIFF structure) reader, filter and writer.
 *
 * Filtering rewrites the TIFF in the source's byte order, copying each kept
 * entry's raw value bytes unchanged; only directory offsets are rebuilt.
 * Entries whose values hold offsets into other data (MakerNote, Interop and
 * thumbnail pointers) are never kept by a filter. "Preserve all" copies the
 * original block verbatim and never comes through here.
 */
import { FormatError } from '../formats/bytes';

const TYPE_SIZES = {
	1: 1,
	2: 1,
	3: 2,
	4: 4,
	5: 8,
	6: 1,
	7: 1,
	8: 2,
	9: 4,
	10: 8,
	11: 4,
	12: 8,
};

const EXIF_POINTER = 0x8769;
const GPS_POINTER = 0x8825;
const INTEROP_POINTER = 0xa005;

/** Tag names used in whitelists and reports. Unlisted tags report as hex. */
const TAG_NAMES = {
	ifd0: {
		0x010e: 'ImageDescription',
		0x010f: 'Make',
		0x0110: 'Model',
		0x0112: 'Orientation',
		0x011a: 'XResolution',
		0x011b: 'YResolution',
		0x0128: 'ResolutionUnit',
		0x0131: 'Software',
		0x0132: 'DateTime',
		0x013b: 'Artist',
		0x8298: 'Copyright',
	},
	exif: {
		0x829a: 'ExposureTime',
		0x829d: 'FNumber',
		0x8827: 'ISOSpeedRatings',
		0x9003: 'DateTimeOriginal',
		0x9004: 'DateTimeDigitized',
		0x9286: 'UserComment',
		0x927c: 'MakerNote',
		0xa001: 'ColorSpace',
		0xa002: 'PixelXDimension',
		0xa003: 'PixelYDimension',
		0xa420: 'ImageUniqueID',
		0xa430: 'CameraOwnerName',
		0xa431: 'BodySerialNumber',
		0xa434: 'LensModel',
	},
};

const POINTERS = new Set( [ EXIF_POINTER, GPS_POINTER, INTEROP_POINTER ] );

/** Maximum entries parsed from a single TIFF IFD. */
const MAX_IFD_ENTRIES = 512;

/** Absolute upper bound on a rebuilt TIFF block (4 MB). */
const MAX_TIFF_OUTPUT_BYTES = 4 * 1024 * 1024;

/**
 * @param {string} dir Directory name (ifd0, exif, gps).
 * @param {number} tag Tag number.
 * @return {string} Name for whitelists and reports, e.g. "Copyright" or "GPSLatitude".
 */
function tagName( dir, tag ) {
	if ( dir === 'gps' ) {
		return 'GPS';
	}
	return (
		TAG_NAMES[ dir ]?.[ tag ] ||
		`0x${ tag.toString( 16 ).padStart( 4, '0' ) }`
	);
}

/**
 * @typedef {Object} TiffEntry
 * @property {number}     tag   Tag number.
 * @property {number}     type  TIFF field type.
 * @property {number}     count Number of values.
 * @property {Uint8Array} value Raw value bytes, in the file's byte order.
 */

/**
 * @param {Uint8Array} tiff TIFF bytes (EXIF payload without "Exif\0\0").
 * @return {{ le: boolean, ifd0: TiffEntry[], exif: TiffEntry[], gps: TiffEntry[], hasThumbnail: boolean }} Parsed directories.
 */
export function parseTiff( tiff ) {
	if ( tiff.length < 8 ) {
		throw new FormatError( 'Short EXIF block' );
	}
	const le = tiff[ 0 ] === 0x49 && tiff[ 1 ] === 0x49;
	if ( ! le && ! ( tiff[ 0 ] === 0x4d && tiff[ 1 ] === 0x4d ) ) {
		throw new FormatError( 'Bad EXIF byte order' );
	}
	const view = new DataView( tiff.buffer, tiff.byteOffset, tiff.byteLength );
	const u16 = ( o ) => view.getUint16( o, le );
	const u32 = ( o ) => view.getUint32( o, le );

	const readIfd = ( offset ) => {
		if ( ! offset || offset + 2 > tiff.length ) {
			return { entries: [], next: 0 };
		}
		const count = u16( offset );
		if ( count > MAX_IFD_ENTRIES ) {
			throw new FormatError( 'Too many EXIF directory entries' );
		}
		const entries = [];
		for ( let n = 0; n < count; n++ ) {
			const at = offset + 2 + n * 12;
			if ( at + 12 > tiff.length ) {
				throw new FormatError( 'Truncated EXIF directory' );
			}
			const tag = u16( at );
			const type = u16( at + 2 );
			const valueCount = u32( at + 4 );
			const size = ( TYPE_SIZES[ type ] || 1 ) * valueCount;
			const start = size <= 4 ? at + 8 : u32( at + 8 );
			if ( start + size > tiff.length ) {
				continue; // Value points outside the block: drop the entry.
			}
			entries.push( {
				tag,
				type,
				count: valueCount,
				value: tiff.subarray( start, start + size ),
			} );
		}
		const nextAt = offset + 2 + count * 12;
		return { entries, next: nextAt + 4 <= tiff.length ? u32( nextAt ) : 0 };
	};

	const pointer = ( entries, tag ) => {
		const e = entries.find( ( entry ) => entry.tag === tag );
		return e && e.value.byteLength >= 4
			? new DataView( e.value.buffer, e.value.byteOffset, 4 ).getUint32(
					0,
					le
				)
			: 0;
	};

	const ifd0 = readIfd( u32( 4 ) );
	return {
		le,
		ifd0: ifd0.entries,
		exif: readIfd( pointer( ifd0.entries, EXIF_POINTER ) ).entries,
		gps: readIfd( pointer( ifd0.entries, GPS_POINTER ) ).entries,
		hasThumbnail: ifd0.next > 0,
	};
}

/**
 * Writes a TIFF with IFD0, and optional Exif and GPS directories.
 *
 * @param {{ le: boolean, ifd0: TiffEntry[], exif?: TiffEntry[], gps?: TiffEntry[] }} dirs
 * @param {number}                                                                    [maxBytes] Maximum output byte size.
 * @return {Uint8Array} TIFF bytes.
 */
function writeTiff(
	{ le, ifd0, exif = [], gps = [] },
	maxBytes = MAX_TIFF_OUTPUT_BYTES
) {
	const strip = ( entries ) =>
		entries.filter( ( e ) => ! POINTERS.has( e.tag ) );
	const dirs = [ [ 'ifd0', strip( ifd0 ) ] ];
	if ( exif.length ) {
		dirs.push( [ 'exif', strip( exif ) ] );
	}
	if ( gps.length ) {
		dirs.push( [ 'gps', gps ] );
	}
	// Pointer placeholders, filled once offsets are known.
	const pointerEntry = ( tag ) => ( {
		tag,
		type: 4,
		count: 1,
		value: new Uint8Array( 4 ),
	} );
	if ( exif.length ) {
		dirs[ 0 ][ 1 ].push( pointerEntry( EXIF_POINTER ) );
	}
	if ( gps.length ) {
		dirs[ 0 ][ 1 ].push( pointerEntry( GPS_POINTER ) );
	}
	for ( const [ , entries ] of dirs ) {
		entries.sort( ( a, b ) => a.tag - b.tag );
	}

	const dataSize = ( entries ) =>
		entries.reduce(
			( n, e ) =>
				n +
				( e.value.length > 4
					? e.value.length + ( e.value.length & 1 )
					: 0 ),
			0
		);
	const offsets = {};
	let cursor = 8;
	for ( const [ name, entries ] of dirs ) {
		offsets[ name ] = cursor;
		cursor += 2 + entries.length * 12 + 4 + dataSize( entries );
	}
	if ( cursor > maxBytes ) {
		throw new FormatError( 'EXIF block too large' );
	}

	const out = new Uint8Array( cursor );
	const view = new DataView( out.buffer );
	out.set( le ? [ 0x49, 0x49 ] : [ 0x4d, 0x4d ] );
	view.setUint16( 2, 42, le );
	view.setUint32( 4, 8, le );

	for ( const [ name, entries ] of dirs ) {
		const at = offsets[ name ];
		let data = at + 2 + entries.length * 12 + 4;
		view.setUint16( at, entries.length, le );
		entries.forEach( ( e, n ) => {
			const slot = at + 2 + n * 12;
			view.setUint16( slot, e.tag, le );
			view.setUint16( slot + 2, e.type, le );
			view.setUint32( slot + 4, e.count, le );
			if ( e.tag === EXIF_POINTER || e.tag === GPS_POINTER ) {
				view.setUint32(
					slot + 8,
					offsets[ e.tag === EXIF_POINTER ? 'exif' : 'gps' ],
					le
				);
			} else if ( e.value.length <= 4 ) {
				out.set( e.value, slot + 8 );
			} else {
				view.setUint32( slot + 8, data, le );
				out.set( e.value, data );
				data += e.value.length + ( e.value.length & 1 );
			}
		} );
		view.setUint32( at + 2 + entries.length * 12, 0, le ); // No IFD1: thumbnails are dropped.
	}
	return out;
}

/**
 * @param {{ le: boolean }} parsed
 * @param {TiffEntry}       entry
 * @return {number} First value of a SHORT or LONG entry.
 */
export function entryNumber( { le }, entry ) {
	const needed = entry.type === 3 ? 2 : 4;
	if ( entry.value.byteLength < needed ) {
		throw new FormatError( 'Truncated EXIF numeric entry' );
	}
	const view = new DataView(
		entry.value.buffer,
		entry.value.byteOffset,
		entry.value.byteLength
	);
	return entry.type === 3 ? view.getUint16( 0, le ) : view.getUint32( 0, le );
}

/**
 * Builds a TIFF holding only an Orientation tag.
 *
 * @param {number} orientation 1–8.
 * @return {Uint8Array} TIFF bytes (big-endian).
 */
export function orientationTiff( orientation ) {
	return writeTiff( {
		le: false,
		ifd0: [
			{
				tag: 0x0112,
				type: 3,
				count: 1,
				value: new Uint8Array( [ 0, orientation, 0, 0 ] ),
			},
		],
	} );
}

/**
 * Filters an EXIF block.
 *
 * @param {Uint8Array}               tiff
 * @param {(key: string) => boolean} keep Decides per "exif:Name" key.
 * @return {{ tiff: Uint8Array|null, kept: string[], dropped: string[] }} Filtered TIFF (null when empty).
 */
export function filterExif( tiff, keep ) {
	const parsed = parseTiff( tiff );
	const kept = [];
	const dropped = [];
	const pick = ( dir, entries ) =>
		entries.filter( ( e ) => {
			if ( POINTERS.has( e.tag ) ) {
				return false;
			}
			const key = `exif:${ tagName( dir, e.tag ) }`;
			const yes = keep( key );
			( yes ? kept : dropped ).push( key );
			return yes;
		} );

	const result = {
		le: parsed.le,
		ifd0: pick( 'ifd0', parsed.ifd0 ),
		exif: pick( 'exif', parsed.exif ),
		gps: pick( 'gps', parsed.gps ),
	};
	if ( parsed.hasThumbnail ) {
		dropped.push( 'exif:Thumbnail' );
	}
	const unique = ( list ) => [ ...new Set( list ) ];
	const empty =
		! result.ifd0.length && ! result.exif.length && ! result.gps.length;
	const maxOutput = Math.min(
		MAX_TIFF_OUTPUT_BYTES,
		Math.max( 65536, tiff.length * 2 )
	);
	return {
		tiff: empty ? null : writeTiff( result, maxOutput ),
		kept: unique( kept ),
		dropped: unique( dropped ),
	};
}
