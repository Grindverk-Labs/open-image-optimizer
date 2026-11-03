/**
 * Carries allowed metadata from the source into the re-encoded image.
 */
import { collectMetadata } from './policy';
import { writeMetadata } from './write';

/**
 * @param {Object}     info    inspect() result for the source.
 * @param {Uint8Array} encoded Codec output (same format as the source).
 * @param {Object}     options Metadata options: { mode, keepIcc, embedded, keepHdr }.
 * @return {Promise<{ bytes: Uint8Array, report: Object }>} Output and report.
 */
export async function carryMetadata( info, encoded, options ) {
	const { bundle, report } = await collectMetadata( info, options );
	const { bytes, lost } = writeMetadata( info.format, encoded, bundle );
	report.unretainable.push( ...lost );
	report.kept = report.kept.filter( ( k ) => ! lost.includes( k ) );
	return { bytes, report };
}
