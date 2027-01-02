/**
 * What the search found for one size of an image, kept for its other sizes:
 * they start from it and need fewer tries (src/worker/search.js).
 */

/** Jobs remembered. Only the ones being worked on matter. */
const KEEP = 20;

const FORMATS = { 'image/jpeg': 'jpeg', 'image/webp': 'webp' };

/**
 * @return {{ of: (jobId: number) => Object|undefined, learn: (jobId: number, report: Object) => void }} Hints by job.
 */
export function createHints() {
	const jobs = new Map();
	return {
		of: ( jobId ) => jobs.get( jobId ),
		learn( jobId, report ) {
			const found = {};
			for ( const { encoding } of [
				report,
				...Object.values( report.versions ?? {} ),
			] ) {
				const format = FORMATS[ encoding?.mime ];
				if ( format && typeof encoding.score === 'number' ) {
					found[ format ] = {
						quality: encoding.quality,
						score: encoding.score,
					};
				}
			}
			if ( ! Object.keys( found ).length ) {
				return;
			}
			const known = jobs.get( jobId );
			jobs.delete( jobId );
			jobs.set( jobId, { ...known, ...found } );
			if ( jobs.size > KEEP ) {
				jobs.delete( jobs.keys().next().value );
			}
		},
	};
}
