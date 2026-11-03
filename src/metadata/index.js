/**
 * Carries allowed metadata from the source into the re-encoded image.
 */
import { attachGainMap, planGainMap } from './gainmap';
import { collectMetadata } from './policy';
import { writeMetadata } from './write';

/**
 * @param {Object}     info    inspect() result for the source.
 * @param {Uint8Array} encoded Codec output (same format as the source).
 * @param {Object}     options Metadata options: { mode, keepIcc, embedded }.
 * @return {Promise<{ bytes: Uint8Array, report: Object }>} Output and report.
 */
export async function carryMetadata( info, encoded, options ) {
	// An Ultra HDR gain map is kept when its MPF index checks out (D1);
	// its HDR XMP and ISO 21496-1 segments are kept along with it.
	const plan = info.gainMap ? planGainMap( info ) : null;
	const { bundle, report } = await collectMetadata( info, {
		...options,
		keepHdr: !! plan,
	} );
	if ( plan ) {
		bundle.mpf = plan.mpf;
	}

	const written = writeMetadata( info.format, encoded, bundle );
	let bytes = written.bytes;
	if ( plan ) {
		bytes = attachGainMap( bytes, plan );
		report.kept.push( 'gain-map' );
	} else if ( info.gainMap ) {
		report.dropped.push( 'gain-map' );
		report.notes.push( 'HDR gain map removed' );
	}

	report.unretainable.push( ...written.lost );
	report.kept = report.kept.filter( ( k ) => ! written.lost.includes( k ) );
	return { bytes, report };
}
