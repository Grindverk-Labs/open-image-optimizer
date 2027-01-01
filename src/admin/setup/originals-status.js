/**
 * Where the originals are kept, and the exposure check. Deleting them is
 * on the tools page.
 */
import apiFetch from '@wordpress/api-fetch';
import { Notice } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { API_BASE } from '../../runner/api';

const USAGE = `${ API_BASE }/originals/usage`;

/**
 * Where the originals are, by where the folder is set: the default one is the
 * plugin's own, not something the admin has to set up.
 *
 * @param {Object} usage          Usage response.
 * @param {string} usage.location default, constant or filter.
 * @param {string} usage.folder   Current folder, relative to the WordPress root.
 * @return {string} Text.
 */
const locationText = ( { location, folder } ) =>
	( {
		constant: __(
			'They are kept in the folder set by OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php.',
			'open-image-optimizer'
		),
		filter: __(
			'They are kept in the folder set by the open_optimizer_originals_dir filter.',
			'open-image-optimizer'
		),
	} )[ location ] ??
	sprintf(
		/* translators: %s: folder path, e.g. wp-content/uploads/open-optimizer-originals-x1y2. */
		__(
			'The plugin made this folder for them in the uploads folder, with a random name: %s.',
			'open-image-optimizer'
		),
		folder
	);

/**
 * The last privacy check, in words. An exposed folder has its own notice.
 *
 * @param {string} exposure protected, exposed or unknown.
 * @return {string} Text, or '' when exposed.
 */
const privacyText = ( exposure ) =>
	( {
		protected: __(
			"It can't be downloaded from the web.",
			'open-image-optimizer'
		),
		unknown: __(
			'The plugin could not check whether it can be downloaded from the web.',
			'open-image-optimizer'
		),
	} )[ exposure ] ?? '';

/**
 * How to keep the originals outside the web root: changing the folder alone
 * leaves them behind, where they are no longer found. A filter overrides
 * the constant, so then the filter has to change.
 *
 * @param {Object} usage           Usage response.
 * @param {string} usage.location  default, constant or filter.
 * @param {string} usage.folder    Current folder, relative to the WordPress root.
 * @param {string} usage.subfolder The site's subfolder on multisite, or ''.
 * @return {string} Text.
 */
const moveText = ( { location, folder, subfolder } ) => {
	if ( location === 'filter' ) {
		return sprintf(
			/* translators: %s: folder path. */
			__(
				'To keep originals outside the web root, move everything in %s to a folder outside it, then change the open_optimizer_originals_dir filter to return that folder. Originals left in the old folder are no longer found.',
				'open-image-optimizer'
			),
			folder
		);
	}
	return subfolder
		? sprintf(
				/* translators: 1: folder path, 2: subfolder name. */
				__(
					'To keep originals outside the web root, move everything in %1$s to a folder named %2$s inside a folder outside it, then set OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php to that outer folder (each site of the network has its own subfolder there). Originals left in the old folder are no longer found.',
					'open-image-optimizer'
				),
				folder,
				subfolder
			)
		: sprintf(
				/* translators: %s: folder path. */
				__(
					'To keep originals outside the web root, move everything in %s to a folder outside it, then set OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php to that folder. Originals left in the old folder are no longer found.',
					'open-image-optimizer'
				),
				folder
			);
};

/**
 * @param {Object}                  props
 * @param {(bytes: number) => void} props.onUsage Called with the space the originals use.
 */
export default function OriginalsStatus( { onUsage } ) {
	const [ usage, setUsage ] = useState( null );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		apiFetch( { path: `${ USAGE }?check=1` } )
			.then( ( result ) => {
				setUsage( result );
				onUsage( result.bytes );
			} )
			.catch( ( e ) => setError( e.message ) );
	}, [ onUsage ] );

	if ( ! usage ) {
		return error ? (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		) : null;
	}
	const exposed = usage.exposure === 'exposed';
	const privacy = privacyText( usage.exposure );

	return (
		<div className="open-optimizer-originals-status">
			{ usage.exposure === 'exposed' && (
				<Notice status="error" isDismissible={ false }>
					<p>
						{ __(
							'Originals can be downloaded from the web. This server ignores the .htaccess file that protects them (nginx does). Add this rule to the nginx configuration, or keep them outside the web root as described below:',
							'open-image-optimizer'
						) }
					</p>
					<pre>
						<code>{ usage.nginxRule }</code>
					</pre>
				</Notice>
			) }
			{ usage.leftover && (
				<Notice status="warning" isDismissible={ false }>
					<p>
						{ sprintf(
							/* translators: 1: old folder path, 2: current folder path. */
							__(
								"Originals made before the folder was changed are still in %1$s, where they are no longer found: those images can't be restored. Move everything in it to %2$s.",
								'open-image-optimizer'
							),
							usage.leftover,
							usage.folder
						) }
					</p>
				</Notice>
			) }
			<p className="description">
				{ locationText( usage ) }
				{ privacy && ` ${ privacy }` }
			</p>
			{ /* The default folder may move; a downloadable one should. */ }
			{ ( usage.location === 'default' || exposed ) && (
				<p className="description">
					{ ! exposed &&
						`${ __( 'Optional:', 'open-image-optimizer' ) } ` }
					{ moveText( usage ) }
				</p>
			) }
		</div>
	);
}
