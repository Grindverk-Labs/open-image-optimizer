/**
 * Metadata policy: reads the source container's metadata, applies the
 * configured mode, and returns a format-neutral bundle for the container
 * writers plus a report of what was kept and dropped.
 *
 * Modes:
 * - all:       every block is copied unchanged (except C2PA, see below).
 * - keep-list: only listed keys, plus the always-kept ones.
 * - strip:     only the always-kept keys.
 *
 * Always kept: the EXIF Orientation tag (codecs keep the stored pixel
 * order, so dropping it would rotate the image), the IPTC DigitalSourceType
 * XMP field (AI origin label), non-sRGB ICC profiles, PNG color chunks, and,
 * when the gain map is kept, the HDR XMP.
 *
 * Always dropped: C2PA/JUMBF content credentials, which re-encoding
 * invalidates, and EXIF thumbnails outside "all" mode.
 */
import { ascii, concat, startsWith, u32be } from '../formats/bytes';
import { body, readIcc, segment } from '../formats/jpeg';
import { textKeyword } from '../formats/png';
import { filterExif } from './exif';
import { isSrgb } from './icc';
import { filterIptc } from './iptc';
import { filterXmp } from './xmp';

const decoder = new TextDecoder();

/** XMP kept with a preserved gain map (Ultra HDR / Adobe gain map). */
const HDR_PREFIXES = [ 'hdrgm', 'Container', 'Item' ];

/** PNG chunks that describe color and are always kept. */
const PNG_COLOR = new Set( [ 'sRGB', 'gAMA', 'cHRM', 'cICP', 'mDCV', 'cLLI' ] );

/** PNG text keywords that map onto EXIF keep-list keys. */
export const PNG_TEXT_KEYS = {
	Copyright: 'exif:Copyright',
	Author: 'exif:Artist',
};

/**
 * @typedef {Object} MetadataBundle
 * @property {Uint8Array|null}                         exif        TIFF bytes (no "Exif\0\0" prefix).
 * @property {Uint8Array|null}                         xmp         XMP packet bytes.
 * @property {Uint8Array[]}                            xmpExtended Verbatim JPEG Extended XMP payloads ("all" mode only).
 * @property {Uint8Array|null}                         iptc        JPEG APP13 payload.
 * @property {Uint8Array|null}                         icc         ICC profile bytes (JPEG, WebP; for PNG, the inflated iCCP profile, written only into another format).
 * @property {Uint8Array[]}                            isoGainMap  ISO 21496-1 APP2 payloads kept with a gain map.
 * @property {Uint8Array|null}                         mpf         MPF APP2 payload, set when a gain map is kept.
 * @property {Uint8Array[]}                            jpegOther   Verbatim other APPn/COM segments, marker+length included ("all" mode).
 * @property {Array<{type: string, data: Uint8Array}>} pngChunks   PNG metadata chunks, in source order.
 */

/**
 * @typedef {Object} MetadataReport
 * @property {string[]} kept         Keys carried over.
 * @property {string[]} dropped      Keys removed by policy.
 * @property {string[]} unretainable Wanted keys that could not be written.
 * @property {string[]} notes        Log notes.
 */

/**
 * @param {Object}   options            Metadata options.
 * @param {string}   options.mode       'all', 'keep-list' or 'strip'.
 * @param {string[]} [options.embedded] Listed keys.
 * @param {boolean}  [options.keepHdr]  Keep gain-map XMP.
 * @return {(key: string) => boolean} Key filter for the chosen mode.
 */
export function keyFilter( { mode, embedded = [], keepHdr = false } ) {
	const listed = new Set( mode === 'keep-list' ? embedded : [] );
	const hdr = keepHdr ? HDR_PREFIXES.map( ( p ) => `xmp:${ p }:` ) : [];
	return ( key ) =>
		mode === 'all' ||
		key === 'exif:Orientation' ||
		key === 'xmp:Iptc4xmpExt:DigitalSourceType' ||
		listed.has( key ) ||
		hdr.some( ( p ) => key.startsWith( p ) );
}

/** Maximum decompressed size of a PNG iCCP profile (4 MB). */
const MAX_ICC_BYTES = 4 * 1024 * 1024;

/** Maximum reassembled size of JPEG Extended XMP (2 MB). */
const MAX_EXTENDED_XMP_BYTES = 2 * 1024 * 1024;

/**
 * @param {Uint8Array} data iCCP chunk data: name, NUL, method, zlib stream.
 * @return {Promise<{ status: 'ok', profile: Uint8Array }|{ status: 'unsupported' }|{ status: 'invalid' }>} Decompression outcome.
 */
async function inflateIccp( data ) {
	const nul = data.indexOf( 0 );
	if ( nul < 0 || nul + 2 >= data.length || data[ nul + 1 ] !== 0 ) {
		return { status: 'invalid' };
	}
	if ( typeof DecompressionStream === 'undefined' ) {
		return { status: 'unsupported' };
	}
	let reader;
	try {
		const stream = new Blob( [ data.subarray( nul + 2 ) ] )
			.stream()
			.pipeThrough( new DecompressionStream( 'deflate' ) );
		reader = stream.getReader();
		const chunks = [];
		let total = 0;
		for (;;) {
			const { done, value } = await reader.read();
			if ( done ) {
				break;
			}
			total += value.byteLength;
			if ( total > MAX_ICC_BYTES ) {
				await reader.cancel();
				return { status: 'invalid' };
			}
			chunks.push( value );
		}
		return { status: 'ok', profile: concat( chunks ) };
	} catch {
		if ( reader ) {
			reader.cancel().catch( () => {} );
		}
		return { status: 'invalid' };
	}
}

/**
 * Reassembles JPEG Extended XMP for the GUID the main packet names.
 *
 * @param {Array}  segments JPEG segments.
 * @param {string} main     Main XMP packet.
 * @return {string|null} Extended packet.
 */
function extendedXmp( segments, main ) {
	const guid = /HasExtendedXMP(?:="|>)([0-9A-Fa-f]{32})/.exec( main )?.[ 1 ];
	if ( ! guid ) {
		return null;
	}
	const parts = segments
		.filter( ( s ) => s.kind === 'xmp-ext' )
		.map( body )
		.filter( ( b ) => b.length >= 40 && ascii( b, 0, 32 ) === guid );
	if ( ! parts.length ) {
		return null;
	}
	const totalLength = u32be( parts[ 0 ], 32 );
	const availableBytes = parts.reduce(
		( sum, part ) => sum + ( part.length - 40 ),
		0
	);
	if (
		totalLength === 0 ||
		totalLength > MAX_EXTENDED_XMP_BYTES ||
		totalLength > availableBytes
	) {
		return null;
	}
	const full = new Uint8Array( totalLength );
	for ( const part of parts ) {
		const offset = u32be( part, 36 );
		const chunk = part.subarray( 40 );
		if ( offset > totalLength || chunk.length > totalLength - offset ) {
			return null;
		}
		full.set( chunk, offset );
	}
	return decoder.decode( full );
}

/**
 * Extracts raw metadata blocks from a JPEG container and populates JPEG-specific
 * bundle/report fields.
 *
 * @param {Object} info    inspect() result.
 * @param {Object} options Metadata options.
 * @param {Object} bundle  Target MetadataBundle.
 * @param {Object} report  Target MetadataReport.
 * @return {Object} `{ exif, xmp, iptc, icc, xmpPackets }`.
 */
function extractJpeg( info, options, bundle, report ) {
	const all = options.mode === 'all';
	const { segments } = info.container;
	const first = ( kind ) => segments.find( ( s ) => s.kind === kind );
	const exif = first( 'exif' ) && body( first( 'exif' ) );
	const xmp = first( 'xmp' ) && body( first( 'xmp' ) );
	const iptc = first( 'iptc' )?.data || null;
	const icc = readIcc( segments );
	const xmpPackets = [];

	if ( xmp && ! all ) {
		const extended = extendedXmp( segments, decoder.decode( xmp ) );
		if ( extended ) {
			xmpPackets.push( extended );
		}
	}
	if ( all ) {
		bundle.xmpExtended = segments
			.filter( ( s ) => s.kind === 'xmp-ext' )
			.map( body );
	}
	for ( const s of segments ) {
		if ( s.kind === 'mpf' || s.kind === 'iso-gainmap' ) {
			// Kept only with the gain map they describe (see gainmap.js).
			if ( options.keepHdr && s.kind === 'iso-gainmap' ) {
				bundle.isoGainMap.push( s.data );
			}
			( options.keepHdr ? report.kept : report.dropped ).push( s.kind );
		} else if ( s.kind === 'jumbf' ) {
			report.dropped.push( 'c2pa' );
			report.notes.push(
				'content credentials removed (invalidated by re-encoding)'
			);
		} else if ( s.kind === 'comment' || /^app\d+$/.test( s.kind ) ) {
			if ( all ) {
				bundle.jpegOther.push( segment( s.marker, s.data ) );
			}
			( all ? report.kept : report.dropped ).push( s.kind );
		}
	}
	return { exif, xmp, iptc, icc, xmpPackets };
}

/**
 * Extracts raw metadata blocks from a PNG container and collects PNG chunks.
 *
 * @param {Object}                   info   inspect() result.
 * @param {boolean}                  all    Whether mode is 'all'.
 * @param {(key: string) => boolean} keep   Key filter.
 * @param {Object}                   bundle Target MetadataBundle.
 * @param {Object}                   report Target MetadataReport.
 * @return {Promise<Object>} `{ exif, xmp, icc }`.
 */
async function extractPng( info, all, keep, bundle, report ) {
	let exif = null;
	let xmp = null;
	let icc = null;
	for ( const c of info.container.chunks ) {
		const keyword = textKeyword( c );
		if ( c.type === 'eXIf' ) {
			exif = c.data;
		} else if ( c.type === 'iTXt' && keyword === 'XML:com.adobe.xmp' ) {
			// iTXt: keyword\0 flag method lang\0 translated\0 text (uncompressed in practice).
			const nul1 = c.data.indexOf( 0 );
			const nul2 = nul1 >= 0 ? c.data.indexOf( 0, nul1 + 3 ) : -1;
			const nul3 = nul2 >= 0 ? c.data.indexOf( 0, nul2 + 1 ) : -1;
			if ( nul3 >= 0 && nul1 + 1 < c.data.length ) {
				if ( c.data[ nul1 + 1 ] === 0 ) {
					xmp = c.data.subarray( nul3 + 1 );
				} else {
					report.dropped.push( 'xmp' );
					report.notes.push( 'compressed PNG XMP dropped' );
				}
			}
		} else if ( c.type === 'iCCP' ) {
			const inflated = await inflateIccp( c.data );
			if ( inflated.status === 'invalid' ) {
				report.dropped.push( 'icc' );
				report.notes.push( 'unreadable ICC profile dropped' );
			} else {
				icc = { chunk: c, profile: inflated.profile || null };
			}
		} else if ( PNG_COLOR.has( c.type ) ) {
			bundle.pngChunks.push( { type: c.type, data: c.data } );
		} else if ( c.type === 'pHYs' ) {
			const yes = keep( 'exif:XResolution' );
			( yes ? report.kept : report.dropped ).push( 'png:pHYs' );
			if ( yes ) {
				bundle.pngChunks.push( { type: c.type, data: c.data } );
			}
		} else if ( keyword ) {
			const key = PNG_TEXT_KEYS[ keyword ] || `png:${ keyword }`;
			const yes = keep( key );
			( yes ? report.kept : report.dropped ).push( key );
			if ( yes ) {
				bundle.pngChunks.push( { type: c.type, data: c.data } );
			}
		} else if ( c.type === 'tIME' ) {
			( all ? report.kept : report.dropped ).push( 'png:tIME' );
			if ( all ) {
				bundle.pngChunks.push( { type: c.type, data: c.data } );
			}
		}
	}
	return { exif, xmp, icc };
}

/**
 * Extracts raw EXIF, XMP, and ICC chunks from a WebP container.
 *
 * @param {Object} info inspect() result.
 * @return {Object} `{ exif, xmp, icc }`.
 */
function extractWebp( info ) {
	const find = ( fourcc ) =>
		info.container.chunks.find( ( c ) => c.fourcc === fourcc )?.data ||
		null;
	let exif = find( 'EXIF' );
	if ( exif && startsWith( exif, 'Exif\0\0' ) ) {
		exif = exif.subarray( 6 );
	}
	return { exif, xmp: find( 'XMP ' ), icc: find( 'ICCP' ) };
}

/**
 * @param {Object} info    inspect() result for the source.
 * @param {Object} options { mode, keepIcc, embedded, keepHdr }.
 * @return {Promise<{ bundle: MetadataBundle, report: MetadataReport }>} Bundle and report.
 */
export async function collectMetadata( info, options ) {
	const all = options.mode === 'all';
	const keep = keyFilter( options );
	const bundle = {
		exif: null,
		xmp: null,
		xmpExtended: [],
		iptc: null,
		icc: null,
		isoGainMap: [],
		mpf: null,
		jpegOther: [],
		pngChunks: [],
	};
	const report = { kept: [], dropped: [], unretainable: [], notes: [] };
	const merge = ( result ) => {
		report.kept.push( ...result.kept );
		report.dropped.push( ...result.dropped );
	};

	// Gather raw blocks per container.
	let raw = { exif: null, xmp: null, iptc: null, icc: null, xmpPackets: [] };
	if ( info.format === 'jpeg' ) {
		raw = extractJpeg( info, options, bundle, report );
	} else if ( info.format === 'png' ) {
		raw = {
			...raw,
			...( await extractPng( info, all, keep, bundle, report ) ),
		};
	} else if ( info.format === 'webp' ) {
		raw = { ...raw, ...extractWebp( info ) };
	}
	const { exif, xmp, iptc, icc, xmpPackets } = raw;

	// EXIF.
	if ( exif ) {
		try {
			if ( all ) {
				bundle.exif = exif;
				report.kept.push( 'exif' );
			} else {
				const result = filterExif( exif, keep );
				bundle.exif = result.tiff;
				merge( result );
				if ( result.dropped.includes( 'exif:GPS' ) ) {
					report.notes.push( 'GPS location removed' );
				}
			}
		} catch {
			report.dropped.push( 'exif' );
			report.notes.push( 'unreadable EXIF dropped' );
			bundle.exif = null;
		}
	}

	// XMP.
	if ( xmp ) {
		if ( all ) {
			bundle.xmp = xmp;
			report.kept.push( 'xmp' );
		} else {
			try {
				const result = filterXmp(
					[ decoder.decode( xmp ), ...xmpPackets ],
					keep
				);
				bundle.xmp = result.packet
					? new TextEncoder().encode( result.packet )
					: null;
				merge( result );
			} catch {
				report.dropped.push( 'xmp' );
				report.notes.push( 'unreadable XMP dropped' );
			}
		}
	}

	// IPTC (JPEG only).
	if ( iptc ) {
		if ( all ) {
			bundle.iptc = iptc;
			report.kept.push( 'iptc' );
		} else {
			const result = filterIptc( iptc, keep );
			bundle.iptc = result.payload;
			merge( result );
		}
	}

	// ICC: kept in "all" mode or with keepIcc; otherwise only non-sRGB.
	if ( icc ) {
		const profile = icc.chunk ? icc.profile : icc;
		const srgb = profile ? isSrgb( profile ) : false;
		const yes = all || options.keepIcc || ! srgb;
		( yes ? report.kept : report.dropped ).push( 'icc' );
		if ( yes && ! all && ! options.keepIcc ) {
			report.notes.push( 'non-sRGB color profile kept' );
		}
		if ( yes ) {
			if ( icc.chunk ) {
				bundle.pngChunks.unshift( {
					type: 'iCCP',
					data: icc.chunk.data,
				} );
				bundle.icc = icc.profile;
			} else {
				bundle.icc = icc;
			}
		}
	}

	report.kept = [ ...new Set( report.kept ) ];
	report.dropped = [ ...new Set( report.dropped ) ].filter(
		( k ) => ! report.kept.includes( k )
	);
	return { bundle, report };
}
