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
							'Original copies can be downloaded from the web. This server ignores the .htaccess file that protects them (nginx does). Add this rule to the nginx configuration, or define OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php to keep them outside the web root:',
							'open-optimizer'
						) }
					</p>
					<pre>
						<code>{ usage.nginxRule }</code>
					</pre>
				</Notice>
			) }
			<p ref={ focus.fallback } tabIndex={ -1 }>
				{ sprintf(
					/* translators: %s: storage size, e.g. "12 MB". */
					__( 'Original copies use %s.', 'open-optimizer' ),
					formatBytes( usage.bytes )
				) }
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
