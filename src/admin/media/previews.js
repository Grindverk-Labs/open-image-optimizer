/**
 * Previews open on this page. The runner works across pages, so leaving
 * is only worth a warning while a preview waits for Replace or Cancel, and
 * a preview left that way is cancelled as the page goes.
 */
const open = new Map(); // Attachment ID → held job ID.

/**
 * @param {number}       attachmentId
 * @param {number|false} jobId        The held job, or false once closed.
 */
export function setPreviewOpen( attachmentId, jobId ) {
	if ( jobId ) {
		open.set( attachmentId, jobId );
	} else {
		open.delete( attachmentId );
	}
}

/** @return {boolean} Whether a preview is open. */
export const isPreviewing = () => open.size > 0;

/** @return {number[]} Held jobs of the open previews. */
export const previewJobs = () => [ ...open.values() ];
