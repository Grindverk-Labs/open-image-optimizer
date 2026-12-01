/**
 * What the settings screen saves.
 */

/**
 * The body of `POST /setup` for the settings on screen. Blank keep-list
 * lines are dropped, as saving always did.
 *
 * @param {Object} settings Settings, as the screen edits them.
 * @return {Object} Request body.
 */
export default function settingsPayload( settings ) {
	return {
		automatic: settings.automatic,
		keep_originals: settings.keep_originals,
		quality: settings.quality,
		formats: settings.formats,
		delivery: settings.delivery,
		max_size: settings.max_size,
		metadata: {
			mode: settings.metadata.mode,
			keep_icc: settings.metadata.keep_icc,
			embedded: settings.metadata.embedded.filter( Boolean ),
			attachment_meta:
				settings.metadata.attachment_meta.filter( Boolean ),
		},
		capabilities: settings.capabilities,
		log_retention: settings.log_retention,
		uninstall: settings.uninstall,
	};
}
