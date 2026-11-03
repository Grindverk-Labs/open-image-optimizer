/**
 * Carries allowed metadata from the source into the re-encoded image.
 *
 * Placeholder until the metadata filters land: nothing is carried over yet,
 * and the report says so.
 *
 * @param {Object}     info    inspect() result for the source.
 * @param {Uint8Array} encoded Codec output.
 * @return {{ bytes: Uint8Array, report: { kept: string[], dropped: string[], unretainable: string[] } }} Result.
 */
export function carryMetadata( info, encoded ) {
	return {
		bytes: encoded,
		report: { kept: [], dropped: [ 'all' ], unretainable: [] },
	};
}
