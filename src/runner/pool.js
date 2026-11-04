/**
 * A pool of codec workers. Workers are created as the controller allows
 * more and kept between items. A pixel budget keeps several huge images
 * from being decoded at once; an item larger than the budget runs alone.
 */

/**
 * @param {Object}       config
 * @param {() => Object} config.createWorker Returns a worker client (createWorkerClient()).
 * @param {number}       config.pixelBudget  Pixels in flight across all workers.
 * @return {Object} Pool.
 */
export function createPool( { createWorker, pixelBudget } ) {
	const idle = [];
	const busy = new Set();
	let pixels = 0;

	return {
		/** @return {number} Workers running an item. */
		get busy() {
			return busy.size;
		},

		/** @return {number} Workers alive. */
		get size() {
			return idle.length + busy.size;
		},

		/**
		 * @param {number} itemPixels  Width × height of the next item.
		 * @param {number} concurrency Workers allowed now.
		 * @return {boolean} Whether it may start now.
		 */
		canStart( itemPixels, concurrency ) {
			if ( busy.size >= concurrency ) {
				return false;
			}
			return busy.size === 0 || pixels + itemPixels <= pixelBudget;
		},

		/**
		 * Runs a task on a free worker.
		 *
		 * @template T
		 * @param {number}                         itemPixels
		 * @param {(worker: Object) => Promise<T>} task
		 * @return {Promise<T>} The task's result.
		 */
		async run( itemPixels, task ) {
			const worker = idle.pop() ?? createWorker();
			busy.add( worker );
			pixels += itemPixels;
			try {
				return await task( worker );
			} finally {
				// After terminate() the worker and its pixels are already gone.
				if ( busy.delete( worker ) ) {
					pixels -= itemPixels;
					idle.push( worker );
				}
			}
		},

		/**
		 * Ends idle workers above the allowed count.
		 *
		 * @param {number} concurrency
		 */
		trim( concurrency ) {
			while ( idle.length && idle.length + busy.size > concurrency ) {
				idle.pop().terminate();
			}
		},

		/** Ends every worker. */
		terminate() {
			for ( const worker of [ ...idle, ...busy ] ) {
				worker.terminate();
			}
			idle.length = 0;
			busy.clear();
			pixels = 0;
		},
	};
}
