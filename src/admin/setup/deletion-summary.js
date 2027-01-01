/**
 * What deleting the plugin does, from the choices on the settings page:
 * whether it puts the original images back first, and what it removes and
 * keeps.
 */
import { __, sprintf } from '@wordpress/i18n';

import { formatBytes } from '../common/format';

/**
 * The data a deletion can remove, as it reads in a list, in the order shown;
 * the originals go with any images choice but "keep". WebP versions are only
 * named when there are some.
 *
 * @param {boolean} [withVersions] Name the WebP versions.
 * @return {Array<[string, string]>} Names and their data.
 */
const data = ( withVersions = false ) => [
	/* translators: Part of a list of what deleting the plugin removes or keeps. */
	[ 'settings', __( 'the settings', 'open-image-optimizer' ) ],
	/* translators: Part of a list of what deleting the plugin removes or keeps. */
	[ 'logs', __( 'the log', 'open-image-optimizer' ) ],
	/* translators: Part of a list of what deleting the plugin removes or keeps. */
	[ 'queue', __( 'the queue history', 'open-image-optimizer' ) ],
	/* translators: Part of a list of what deleting the plugin removes or keeps. */
	[ 'records', __( 'the per-image records', 'open-image-optimizer' ) ],
	/* translators: Part of a list of what deleting the plugin removes or keeps. */
	[ 'originals', __( 'the originals', 'open-image-optimizer' ) ],
	...( withVersions
		? [
				/* translators: Part of a list of what deleting the plugin removes or keeps. */
				[
					'versions',
					__( 'the WebP versions', 'open-image-optimizer' ),
				],
			]
		: [] ),
];

/**
 * The choices as flags: each data name, `originals` when they are deleted,
 * `versions` when the WebP versions are (with the originals or the records:
 * only the plugin serves them), and `restore` when the images are put back
 * first.
 *
 * @param {Object} choices Choices: `images` and the data booleans.
 * @return {Object<string, boolean>} Flags.
 */
const flags = ( choices ) => ( {
	...choices,
	originals: choices.images !== 'keep',
	versions: choices.images !== 'keep' || !! choices.records,
	restore: choices.images === 'restore',
} );

/**
 * Items joined with the site language's "and".
 *
 * @param {string[]} items Items.
 * @return {string} List.
 */
const list = ( items ) =>
	new Intl.ListFormat(
		globalThis.document?.documentElement.lang || undefined,
		{
			type: 'conjunction',
		}
	).format( items );

/**
 * What happens to the data.
 *
 * @param {Object<string, boolean>} uninstall    Flags, by name.
 * @param {boolean}                 withVersions Name the WebP versions.
 * @return {string} Sentence.
 */
function removal( uninstall, withVersions ) {
	const kept = data( withVersions ).filter(
		( [ name ] ) => ! uninstall[ name ]
	);
	const restore = uninstall.restore;
	if ( ! kept.length ) {
		return restore
			? __(
					'Deleting the plugin puts the original images back, then removes all its data.',
					'open-image-optimizer'
				)
			: __(
					'Deleting the plugin removes all its data. Optimized images stay in the Media Library.',
					'open-image-optimizer'
				);
	}
	const removed = data( withVersions ).filter(
		( [ name ] ) => uninstall[ name ]
	);
	if ( ! removed.length ) {
		return __(
			'Deleting the plugin keeps all its data, and reinstalling carries on where it left off.',
			'open-image-optimizer'
		);
	}
	const removedList = list( removed.map( ( [ , text ] ) => text ) );
	const keptList = list( kept.map( ( [ , text ] ) => text ) );
	return restore
		? sprintf(
				/* translators: 1: list of data removed, e.g. "the log and the originals", 2: list of data kept. */
				__(
					'Deleting the plugin puts the original images back, removes %1$s, and keeps %2$s.',
					'open-image-optimizer'
				),
				removedList,
				keptList
			)
		: sprintf(
				/* translators: 1: list of data removed, e.g. "the log and the originals", 2: list of data kept. */
				__(
					'Deleting the plugin removes %1$s, and keeps %2$s.',
					'open-image-optimizer'
				),
				removedList,
				keptList
			);
}

/**
 * @param {Object}  choices         Choices: `images` and the data booleans.
 * @param {?number} originalsBytes  Space the originals use, null while unknown.
 * @param {?number} [versionsBytes] Space the WebP versions use, null while unknown.
 * @return {string} What deleting the plugin does with these choices.
 */
export default function deletionSummary(
	choices,
	originalsBytes,
	versionsBytes = null
) {
	const uninstall = flags( choices );
	const withVersions = versionsBytes > 0;
	const nothing = ! data( withVersions ).some(
		( [ name ] ) => uninstall[ name ]
	);
	const size = originalsBytes > 0 ? formatBytes( originalsBytes ) : null;
	if ( nothing && size ) {
		return sprintf(
			/* translators: %s: storage size, e.g. "12 MB". */
			__(
				'Deleting the plugin keeps all its data. Reinstalling carries on where it left off, but the originals keep using %s on the server.',
				'open-image-optimizer'
			),
			size
		);
	}
	const parts = [ removal( uninstall, withVersions ) ];
	if ( ! nothing && ! uninstall.originals ) {
		if ( size ) {
			parts.push(
				sprintf(
					/* translators: %s: storage size, e.g. "12 MB". */
					__(
						'The originals keep using %s on the server.',
						'open-image-optimizer'
					),
					size
				)
			);
		}
		// Restore only overwrites files a record says the plugin wrote.
		if ( uninstall.records ) {
			parts.push(
				__(
					"Without the records, a reinstalled plugin can't put the originals back.",
					'open-image-optimizer'
				)
			);
		}
	}
	return parts.join( ' ' );
}
