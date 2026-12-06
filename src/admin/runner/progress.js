/**
 * The queue in images, as the server reports it ({ batch, bulk }; see
 * Queue\Progress): what the widget and the Media pages show of it.
 */

/**
 * The batch with the files this page is still uploading: each one is an
 * image to come, with as many files as the batch's images have on average.
 *
 * @param {Object} [batch]     progress.batch.
 * @param {number} [uploading] Files still uploading here.
 * @return {Object|undefined} The batch.
 */
export function withUploads( batch, uploading = 0 ) {
	if ( ! uploading ) {
		return batch;
	}
	const base = batch ?? {
		id: 0,
		total: 0,
		finished: 0,
		paused: 0,
		uploads: 0,
		filesTotal: 0,
		filesFinished: 0,
		bytesSaved: 0,
	};
	const perImage = base.total ? base.filesTotal / base.total : 1;
	return {
		...base,
		total: base.total + uploading,
		uploads: base.uploads + uploading,
		filesTotal: base.filesTotal + Math.round( uploading * perImage ),
	};
}

/**
 * Whether images of the batch are still to be optimized (paused ones too).
 *
 * @param {Object} [batch] progress.batch.
 * @return {boolean} Unfinished.
 */
export const batchLeft = ( batch ) => !! batch && batch.total > batch.finished;

/**
 * How far the batch is, by files, so a large image moves it too.
 *
 * @param {Object} [batch] progress.batch.
 * @return {number} 0 to 1.
 */
export const batchFraction = ( batch ) =>
	batch?.filesTotal ? batch.filesFinished / batch.filesTotal : 0;

/**
 * How far the bulk run is, by images.
 *
 * @param {Object} [bulk] progress.bulk.
 * @return {number} 0 to 1.
 */
export const bulkFraction = ( bulk ) =>
	bulk?.total ? bulk.finished / bulk.total : 0;

/**
 * The fraction a single meter shows: the batch while it has images left
 * (uploads go ahead of a bulk run), then the bulk run.
 *
 * @param {Object} [progress]  { batch, bulk }.
 * @param {number} [uploading] Files still uploading here.
 * @return {number|null} 0 to 1, or null with nothing in progress.
 */
export function overallFraction( progress, uploading = 0 ) {
	const batch = withUploads( progress?.batch, uploading );
	if ( batchLeft( batch ) ) {
		return batchFraction( batch );
	}
	return progress?.bulk ? bulkFraction( progress.bulk ) : null;
}

/**
 * The batch the Media pages show after the server reported `batch`, given
 * the one shown so far. A batch gets on screen with two or more images, or
 * any upload, and a finished one stays there.
 *
 * @param {Object|null} shown       The batch on screen, if any.
 * @param {Object}      [batch]     progress.batch (with local uploads folded in).
 * @param {number}      [uploading] Files still uploading in this tab.
 * @return {Object|null} The batch to show.
 */
export function nextShown( shown, batch, uploading = 0 ) {
	// Uploads known before their first job (id 0) become that job's batch.
	const same =
		!! shown &&
		!! batch &&
		batch.total > 0 &&
		( shown.id === batch.id || shown.id === 0 );
	if (
		batchLeft( batch ) &&
		( same || batch.total > 1 || batch.uploads > 0 )
	) {
		// Unfinished only because of local uploads (no server jobs left yet).
		// Cleared as soon as the server has real work or finishes another image.
		const serverLeft = batch.total - uploading > batch.finished;
		const hadWork =
			same &&
			batchLeft( shown ) &&
			( ! shown.pendingOnly || batch.finished > shown.finished );
		return ! serverLeft && ! hadWork
			? { ...batch, pendingOnly: true }
			: batch;
	}
	if ( same && ( ! shown.pendingOnly || batch.finished > shown.finished ) ) {
		return batch; // It finished while on screen.
	}
	// Another batch, or none: a finished one stays, an unfinished one is
	// no longer known to be right.
	return shown && ! batchLeft( shown ) ? shown : null;
}
