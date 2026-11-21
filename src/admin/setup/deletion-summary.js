/**
 * What deleting the plugin removes and keeps, from the choices on the
 * settings page.
 */
import { __, sprintf } from '@wordpress/i18n';

import { formatBytes } from '../media/format';

/**
 * The data each choice removes, as it reads in a list, in the order shown.
 *
 * @return {Array<[string, string]>} Choice names and their data.
 */
const data = () => [
	/* translators: Part of a list of what deleting the plugin removes or keeps. */
	[ 'settings', __( 'the settings', 'open-optimizer' ) ],
	/* translators: Part of a list of what deleting the plugin removes or keeps. */
	[ 'logs', __( 'the log', 'open-optimizer' ) ],
	/* translators: Part of a list of what deleting the plugin removes or keeps. */
	[ 'queue', __( 'the queue history', 'open-optimizer' ) ],
	/* translators: Part of a list of what deleting the plugin removes or keeps. */
	[ 'originals', __( 'the originals', 'open-optimizer' ) ],
];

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
 * @param {Object<string, boolean>} uninstall      Choices, by name.
 * @param {?number}                 originalsBytes Space the originals use, null while unknown.
 * @return {string} What deleting the plugin does with these choices.
 */
export default function deletionSummary( uninstall, originalsBytes ) {
	const kept = data().filter( ( [ name ] ) => ! uninstall[ name ] );
	if ( ! kept.length ) {
		return __(
			'Deleting the plugin removes all its data. Optimized images stay in the Media Library.',
			'open-optimizer'
		);
	}

	const removed = data().filter( ( [ name ] ) => uninstall[ name ] );
	const size = originalsBytes > 0 ? formatBytes( originalsBytes ) : null;
	if ( ! removed.length ) {
		return size
			? sprintf(
					/* translators: %s: storage size, e.g. "12 MB". */
					__(
						'Nothing is checked, so deleting the plugin keeps all its data. Reinstalling carries on where it left off, but the originals keep using %s on the server.',
						'open-optimizer'
					),
					size
				)
			: __(
					'Nothing is checked, so deleting the plugin keeps all its data, and reinstalling carries on where it left off.',
					'open-optimizer'
				);
	}
	const summary = sprintf(
		/* translators: 1: list of data removed, e.g. "the log and the originals", 2: list of data kept. */
		__(
			'Deleting the plugin removes %1$s, and keeps %2$s.',
			'open-optimizer'
		),
		list( removed.map( ( [ , text ] ) => text ) ),
		list( kept.map( ( [ , text ] ) => text ) )
	);
	return size && ! uninstall.originals
		? `${ summary } ${ sprintf(
				/* translators: %s: storage size, e.g. "12 MB". */
				__(
					'The originals keep using %s on the server.',
					'open-optimizer'
				),
				size
			) }`
		: summary;
}
