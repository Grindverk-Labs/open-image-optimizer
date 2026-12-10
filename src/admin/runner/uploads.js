/**
 * Upload detection helpers for the admin queue runner: REST route matching
 * and in-flight upload counting across classic plupload, wp.Uploader.queue,
 * and WordPress 7.2+'s client-side media pipeline (`wp.uploadMedia.store`).
 */

/**
 * REST routes whose POST requests finish an upload or create an edited image
 * attachment (`/wp/v2/media`, `/finalize`, and `/edit`).
 */
export const UPLOAD_ROUTE = /\/wp\/v2\/media(\/\d+\/(?:finalize|edit))?(\?|$)/;

/**
 * Counts files still uploading on the current page without double-counting
 * items present in both `wp.Uploader.queue` and `wp.uploadMedia.store`
 * (WordPress 7.2+ Media Library grid and media modals).
 *
 * @param {Object}                     [sources]
 * @param {Object|null}                [sources.classic]  Classic `window.uploader` (plupload).
 * @param {Object|null}                [sources.queue]    `window.wp.Uploader.queue` Backbone collection.
 * @param {(() => Array<Object>)|null} [sources.pipeline] Returns items from `wp.uploadMedia.store`.
 * @param {Object}                     [sources.plupload] Global `plupload` status constants.
 * @return {number} Files still uploading.
 */
export function countUploading( {
	classic = null,
	queue = null,
	pipeline = null,
	plupload = globalThis.plupload,
} = {} ) {
	const classicCount = ( classic?.files ?? [] ).filter( ( file ) =>
		[ plupload?.QUEUED, plupload?.UPLOADING ].includes( file.status )
	).length;
	// WordPress 7.2's media-frame-upload sets `id` non-silently and clears
	// `uploading` silently on completion; exclude models that already have an ID.
	const queueCount =
		queue?.filter?.(
			( attachment ) =>
				Boolean( attachment.get?.( 'uploading' ) ) &&
				! attachment.id &&
				! attachment.get?.( 'id' )
		).length ?? 0;
	const pipelineCount = ( pipeline?.() ?? [] ).filter(
		( item ) => ! item?.parentId
	).length;
	return classicCount + Math.max( queueCount, pipelineCount );
}
