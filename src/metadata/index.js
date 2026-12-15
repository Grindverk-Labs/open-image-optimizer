/**
 * Carries allowed metadata from the source into the re-encoded image.
 */
import { body } from '../formats/jpeg';
import { entryNumber, parseTiff } from './exif';
import { attachGainMap, planGainMap } from './gainmap';
import { collectMetadata } from './policy';
import { retarget } from './retarget';
import { writeMetadata } from './write';

/**
 * @param {Object}      info    inspect() result for the source.
 * @param {Uint8Array}  encoded Codec output, in `format`.
 * @param {Object}      options Metadata options.
 * @param {Object|null} plan    Gain-map plan, or null to drop any gain map.
 * @param {string}      format  Format of `encoded`.
 * @return {Promise<{ bytes: Uint8Array, report: Object }>} Output and report.
 */
async function carry( info, encoded, options, plan, format ) {
	const { bundle, report } = await collectMetadata( info, {
		...options,
		keepHdr: !! plan,
	} );
	if ( plan ) {
		bundle.mpf = plan.mpf;
	}

	const moved = retarget( bundle, report, info.format, format );
	const written = writeMetadata( format, encoded, bundle );
	let bytes = written.bytes;
	if ( plan ) {
		bytes = attachGainMap( bytes, plan );
		report.kept.push( 'gain-map' );
	} else if ( info.gainMap ) {
		report.dropped.push( 'gain-map' );
		report.notes.push( 'HDR gain map removed' );
	}

	const lost = [ ...moved, ...written.lost ];
	report.unretainable.push( ...lost );
	report.kept = report.kept.filter( ( k ) => ! lost.includes( k ) );
	return { bytes, report };
}

/**
 * @param {Object}     info     inspect() result for the source.
 * @param {Uint8Array} encoded  Codec output.
 * @param {Object}     options  Metadata options: { mode, keepIcc, embedded }.
 * @param {string}     [format] Format of `encoded` when it is a version in
 *                              another format; the source's by default.
 * @return {Promise<{ bytes: Uint8Array, report: Object }>} Output and report.
 */
export async function carryMetadata( info, encoded, options, format ) {
	const to = format || info.format;
	// An Ultra HDR gain map is kept when its MPF index checks out;
	// its HDR XMP and ISO 21496-1 segments are kept along with it. If
	// keeping it fails, the image is written without them instead. A version
	// in another format has nowhere to keep it.
	const plan =
		info.gainMap && to === info.format ? planGainMap( info ) : null;
	if ( plan ) {
		try {
			return await carry( info, encoded, options, plan, to );
		} catch {}
	}
	return carry( info, encoded, options, null, to );
}

/**
 * @param {Object} info inspect() result.
 * @return {number} The EXIF Orientation (1 to 8), 1 when absent or unreadable.
 */
export function orientationOf( info ) {
	let tiff = null;
	if ( info.format === 'jpeg' ) {
		const exif = info.container.segments.find( ( s ) => s.kind === 'exif' );
		tiff = exif ? body( exif ) : null;
	} else if ( info.format === 'png' ) {
		tiff =
			info.container.chunks.find( ( c ) => c.type === 'eXIf' )?.data ||
			null;
	}
	if ( ! tiff ) {
		return 1;
	}
	try {
		const parsed = parseTiff( tiff );
		const entry = parsed.ifd0.find( ( e ) => e.tag === 0x0112 );
		const value = entry ? entryNumber( parsed, entry ) : 1;
		return value >= 1 && value <= 8 ? value : 1;
	} catch {
		return 1;
	}
}
