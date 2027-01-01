/**
 * What the toolbar widget says when a run of work drains: that run only,
 * counted in images. A run made only of work this page announces itself (a
 * media panel's jobs, the Bulk page's runs) is not announced again.
 */
import { _n, sprintf } from '@wordpress/i18n';

import { formatBytes } from '../common/format';

/**
 * Work whose end this page announces: the jobs of its media panels and the
 * bulk runs of the Bulk page. On `window`, because those and the widget are
 * separate scripts.
 *
 * @return {{jobs: Set<number>, runs: Set<number>}} Job and run IDs.
 */
export const announcedHere = () =>
	( window.openOptimizerAnnounced ??= { jobs: new Set(), runs: new Set() } );

/** @return {Object} A run with nothing in it yet. */
export const emptyRun = () => ( {
	images: new Set(),
	jobs: new Map(), // Job ID → its bulk run, or 0.
	bytesSaved: 0,
} );

/**
 * Adds a finished file to the run.
 *
 * @param {Object} run
 * @param {Object} item   Lease payload ({ jobId, runId, attachmentId }).
 * @param {Object} result Server's final item result.
 * @return {Object} The run.
 */
export function addFile( run, item, result ) {
	run.images.add( Number( item.attachmentId ) );
	run.jobs.set( Number( item.jobId ), Number( item.runId ) || 0 );
	if ( result?.status === 'done' ) {
		run.bytesSaved += Math.max(
			0,
			( result.source_bytes || 0 ) - ( result.optimized_bytes || 0 )
		);
	}
	return run;
}

/**
 * @param {Object}                                 run
 * @param {{jobs: Set<number>, runs: Set<number>}} announced What this page announces.
 * @return {string} The message, or '' when there is nothing to say (no
 *                  files, or only work this page announces).
 */
export function runMessage( run, announced ) {
	const elsewhere = [ ...run.jobs ].some(
		( [ jobId, runId ] ) =>
			! announced.jobs.has( jobId ) && ! announced.runs.has( runId )
	);
	if ( ! elsewhere ) {
		return '';
	}
	return sprintf(
		/* translators: 1: number of images, 2: bytes saved, e.g. "1.2 MB". */
		_n(
			'Image optimization finished: %1$d image, %2$s saved.',
			'Image optimization finished: %1$d images, %2$s saved.',
			run.images.size,
			'open-image-optimizer'
		),
		run.images.size,
		formatBytes( run.bytesSaved )
	);
}
