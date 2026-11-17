/**
 * Storage used by original copies, the exposure check (S11), and "delete
 * all original copies".
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useEffect, useId, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import useConfirmFocus from '../common/confirm-focus';
import { formatBytes } from '../media/format';

const USAGE = '/open-optimizer/v1/originals/usage';

/**
 * Where the copies are, by where the folder is set.
 *
 * @param {string} location default, constant or filter.
 * @return {string} Text.
 */
const locationText = ( location ) =>
	( {
		constant: __(
			'Stored in the folder set by OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php.',
			'open-optimizer'
		),
		filter: __(
			'Stored in the folder set by the open_optimizer_originals_dir filter.',
			'open-optimizer'
		),
	} )[ location ] ??
	__(
		'Stored in a folder with a random name in the uploads folder.',
		'open-optimizer'
	);

/**
 * How to keep the copies outside the web root: changing the folder alone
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
				'To keep them outside the web root, move everything in %s to a folder outside it, then change the open_optimizer_originals_dir filter to return that folder. Copies left in the old folder are no longer found.',
				'open-optimizer'
			),
			folder
		);
	}
	return subfolder
		? sprintf(
				/* translators: 1: folder path, 2: subfolder name. */
				__(
					'To keep them outside the web root, move everything in %1$s to a folder named %2$s inside a folder outside it, then set OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php to that outer folder (each site of the network has its own subfolder there). Copies left in the old folder are no longer found.',
					'open-optimizer'
				),
				folder,
				subfolder
			)
		: sprintf(
				/* translators: %s: folder path. */
				__(
					'To keep them outside the web root, move everything in %s to a folder outside it, then set OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php to that folder. Copies left in the old folder are no longer found.',
					'open-optimizer'
				),
				folder
			);
};

export default function OriginalsStatus() {
	const [ usage, setUsage ] = useState( null );
	const [ confirming, setConfirming ] = useState( false );
	const [ deleting, setDeleting ] = useState( false );
	const [ error, setError ] = useState( null );
	const focus = useConfirmFocus( confirming );
	const question = useId();

	useEffect( () => {
		apiFetch( { path: `${ USAGE }?check=1` } )
			.then( setUsage )
			.catch( ( e ) => setError( e.message ) );
	}, [] );

	const purgeAll = async () => {
		setDeleting( true );
		setError( null );
		try {
			const result = await apiFetch( {
				path: '/open-optimizer/v1/originals',
				method: 'DELETE',
			} );
			setUsage( ( current ) => ( { ...current, bytes: result.bytes } ) );
			setConfirming( false );
		} catch ( e ) {
			setError( e.message );
		} finally {
			setDeleting( false );
		}
	};

	if ( ! usage ) {
		return error ? <p>{ error }</p> : null;
	}

	return (
		<div className="open-optimizer-originals-status">
			{ usage.exposure === 'exposed' && (
				<Notice status="error" isDismissible={ false }>
					<p>
						{ __(
							'Original copies can be downloaded from the web. This server ignores the .htaccess file that protects them (nginx does). Add this rule to the nginx configuration, or keep them outside the web root as described below:',
							'open-optimizer'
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
								"Original copies made before the folder was changed are still in %1$s, where they are no longer found: those images can't be restored. Move everything in it to %2$s.",
								'open-optimizer'
							),
							usage.leftover,
							usage.folder
						) }
					</p>
				</Notice>
			) }
			<p ref={ focus.fallback } tabIndex={ -1 }>
				{ sprintf(
					/* translators: %s: storage size, e.g. "12 MB". */
					__( 'Original copies use %s.', 'open-optimizer' ),
					formatBytes( usage.bytes )
				) }
			</p>
			<p className="description">
				{ locationText( usage.location ) }{ ' ' }
				{ ( usage.location === 'default' ||
					usage.exposure === 'exposed' ) &&
					moveText( usage ) }
			</p>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ usage.bytes > 0 && ! confirming && (
				<Button
					ref={ focus.trigger }
					variant="secondary"
					isDestructive
					onClick={ () => setConfirming( true ) }
				>
					{ __( 'Delete all original copies…', 'open-optimizer' ) }
				</Button>
			) }
			{ confirming && (
				<div
					role="group"
					aria-label={ __(
						'Confirm deleting all original copies',
						'open-optimizer'
					) }
					aria-describedby={ question }
				>
					<p id={ question }>
						{ __(
							'Delete every original copy? Optimized images stay, but their originals can no longer be restored or optimized again.',
							'open-optimizer'
						) }
					</p>
					<Button
						variant="primary"
						isDestructive
						onClick={ purgeAll }
						isBusy={ deleting }
						disabled={ deleting }
					>
						{ __( 'Delete all original copies', 'open-optimizer' ) }
					</Button>{ ' ' }
					<Button
						ref={ focus.safe }
						variant="tertiary"
						onClick={ () => setConfirming( false ) }
						disabled={ deleting }
					>
						{ __( 'Keep original copies', 'open-optimizer' ) }
					</Button>
				</div>
			) }
		</div>
	);
}
