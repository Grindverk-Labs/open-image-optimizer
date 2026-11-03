/**
 * Jobs running on this page, by attachment. A run outlives the panel that
 * started it: the media modal re-renders its panel often, and a new panel
 * re-attaches to the run instead of offering to resume it.
 */
import { createWorkerClient } from '../../runner/worker-client';
import { runJob } from '../../runner/single-job';

const runs = new Map();

/**
 * @param {number} attachmentId
 * @return {Object|undefined} The run: { progress, promise, listeners }.
 */
export const getRun = ( attachmentId ) => runs.get( attachmentId );

/** @return {boolean} Whether any job is running on this page. */
export const isRunning = () => runs.size > 0;

/**
 * Starts running a job's queued items.
 *
 * @param {number} attachmentId
 * @param {Object} job          Job payload with items and options.
 * @param {Object} config       { workerUrl, codecBase }.
 * @param {Map}    [prepared]   Item ID → { report, file } from a preview.
 * @return {Object} The run.
 */
export function startRun( attachmentId, job, config, prepared ) {
	const worker = createWorkerClient( config );
	const done = job.items.filter( ( i ) => i.status !== 'queued' ).length;
	const run = {
		progress: { done, total: job.items.length },
		listeners: new Set(),
	};
	run.promise = runJob( job, {
		worker,
		prepared,
		onProgress: ( progress ) => {
			run.progress = progress;
			run.listeners.forEach( ( listener ) => listener( progress ) );
		},
	} ).finally( () => {
		worker.terminate();
		runs.delete( attachmentId );
	} );
	runs.set( attachmentId, run );
	return run;
}

/**
 * @param {Object}                     run
 * @param {(progress: Object) => void} listener
 * @return {() => void} Unsubscribe.
 */
export function subscribe( run, listener ) {
	run.listeners.add( listener );
	return () => run.listeners.delete( listener );
}
