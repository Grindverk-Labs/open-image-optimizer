/**
 * What the toolbar widget says when a run of work drains: that run only,
 * counted in images. A run made only of jobs that a media panel on this page
 * announces itself is not announced again.
 */
import { _n, sprintf } from '@wordpress/i18n';

import { formatBytes } from '../media/format';

/**
 * Jobs whose end a media panel on this page announces. On `window`, because
 * the panel and the widget are separate scripts.
 *
 * @return {Set<number>} Job IDs.
 */
export const announcedJobs = () =>
	( window.openOptimizerAnnounced ??= new Set() );

/** @return {Object} A run with nothing in it yet. */
export const emptyRun = () => ( {
	images: new Set(),
	jobs: new Set(),
	bytesSaved: 0,
} );

/**
 * Adds a finished file to the run.
 *
 * @param {Object} run
 * @param {Object} item   Lease payload ({ jobId, attachmentId }).
 * @param {Object} result Server's final item result.
 * @return {Object} The run.
 */
export function addFile( run, item, result ) {
	run.images.add( Number( item.attachmentId ) );
	run.jobs.add( Number( item.jobId ) );
	if ( result?.status === 'done' ) {
		run.bytesSaved += Math.max(
			0,
			( result.source_bytes || 0 ) - ( result.optimized_bytes || 0 )
		);
	}
	return run;
}

/**
 * @param {Object}      run
 * @param {Set<number>} announced Jobs a panel on this page announces.
 * @return {string} The message, or '' when there is nothing to say (no
 *                  files, or only jobs a panel announces).
 */
export function runMessage( run, announced ) {
	const jobs = [ ...run.jobs ];
	if ( jobs.every( ( id ) => announced.has( id ) ) ) {
		return '';
	}
	return sprintf(
		/* translators: 1: number of images, 2: bytes saved, e.g. "1.2 MB". */
		_n(
			'Image optimization finished: %1$d image, %2$s saved.',
			'Image optimization finished: %1$d images, %2$s saved.',
			run.images.size,
			'open-optimizer'
		),
		run.images.size,
		formatBytes( run.bytesSaved )
	);
}
