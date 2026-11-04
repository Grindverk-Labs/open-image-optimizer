/**
 * Previews open on this page. The runner works across pages, so leaving
 * is only worth a warning while a preview waits for Replace or Cancel.
 */
const open = new Set();

/**
 * @param {number}  attachmentId
 * @param {boolean} isOpen
 */
export function setPreviewOpen( attachmentId, isOpen ) {
	if ( isOpen ) {
		open.add( attachmentId );
	} else {
		open.delete( attachmentId );
	}
}

/** @return {boolean} Whether a preview is open. */
export const isPreviewing = () => open.size > 0;
