/**
 * Storage used by WebP copies, and "Delete WebP copies".
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useEffect, useId, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import useConfirmFocus from '../common/confirm-focus';
import { formatBytes } from '../media/format';

const COPIES = '/open-optimizer/v1/copies';

/**
 * @param {Object}                  props
 * @param {(bytes: number) => void} props.onUsage Called when the usage is known or changes.
 */
export default function CopiesStatus( { onUsage } ) {
	const [ usage, setUsage ] = useState( null );
	const [ confirming, setConfirming ] = useState( false );
	const [ deleting, setDeleting ] = useState( false );
	const [ error, setError ] = useState( null );
	const focus = useConfirmFocus( confirming );
	const question = useId();

	const bytes = usage?.bytes;
	useEffect( () => {
		if ( bytes !== undefined ) {
			onUsage?.( bytes );
		}
	}, [ bytes, onUsage ] );

	useEffect( () => {
		apiFetch( { path: COPIES } )
			.then( setUsage )
			.catch( ( e ) => setError( e.message ) );
	}, [] );

	const deleteAll = async () => {
		setDeleting( true );
		setError( null );
		speak( __( 'Deleting the WebP copies.', 'open-optimizer' ) );
		try {
			const result = await apiFetch( { path: COPIES, method: 'DELETE' } );
			setUsage( result );
			setConfirming( false );
			speak(
				sprintf(
					/* translators: %d: number of images. */
					_n(
						'Deleted the WebP copies of %d image.',
						'Deleted the WebP copies of %d images.',
						result.deleted,
						'open-optimizer'
					),
					result.deleted
				)
			);
		} catch ( e ) {
			// The notice is announced.
			setError( e.message );
		} finally {
			setDeleting( false );
		}
	};

	if ( ! usage ) {
		return error ? (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		) : null;
	}

	return (
		<div className="open-optimizer-copies-status">
			<p ref={ focus.fallback } tabIndex={ -1 }>
				{ sprintf(
					/* translators: %s: storage size, e.g. "12 MB". */
					__( 'WebP copies currently use %s.', 'open-optimizer' ),
					formatBytes( usage.bytes )
				) }
			</p>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ usage.files > 0 && ! confirming && (
				<Button
					ref={ focus.trigger }
					variant="secondary"
					isDestructive
					onClick={ () => setConfirming( true ) }
				>
					{ __( 'Delete WebP copies…', 'open-optimizer' ) }
				</Button>
			) }
			{ confirming && (
				<div
					role="group"
					aria-label={ __(
						'Confirm deleting the WebP copies',
						'open-optimizer'
					) }
					aria-describedby={ question }
				>
					<p id={ question }>
						{ __(
							'Delete every WebP copy? The JPEG and PNG files stay as they are, and browsers are sent those instead.',
							'open-optimizer'
						) }
					</p>
					<Button
						variant="primary"
						isDestructive
						onClick={ deleteAll }
						isBusy={ deleting }
						disabled={ deleting }
					>
						{ __( 'Delete WebP copies', 'open-optimizer' ) }
					</Button>{ ' ' }
					<Button
						ref={ focus.safe }
						variant="tertiary"
						onClick={ () => setConfirming( false ) }
						disabled={ deleting }
					>
						{ __( 'Keep WebP copies', 'open-optimizer' ) }
					</Button>
				</div>
			) }
		</div>
	);
}
