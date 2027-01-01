/**
 * Storage used by originals, and "Delete all originals".
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useId, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { API_BASE } from '../../runner/api';
import useConfirmFocus from '../common/confirm-focus';
import { formatBytes } from '../common/format';

/**
 * @param {Object}                  props
 * @param {number}                  props.bytes     Space the originals use.
 * @param {boolean}                 props.busy      Another tool, or this one, is running.
 * @param {(busy: boolean) => void} props.onBusy    Called when the deletion starts and ends.
 * @param {(bytes: number) => void} props.onDeleted Called with the space left in use.
 */
export default function DeleteOriginals( { bytes, busy, onBusy, onDeleted } ) {
	const [ confirming, setConfirming ] = useState( false );
	const [ deleting, setDeleting ] = useState( false );
	const [ error, setError ] = useState( null );
	const focus = useConfirmFocus( confirming );
	const question = useId();

	const deleteAll = async () => {
		setDeleting( true );
		onBusy( true );
		setError( null );
		try {
			const result = await apiFetch( {
				path: `${ API_BASE }/originals`,
				method: 'DELETE',
			} );
			onDeleted( result.bytes );
			setConfirming( false );
		} catch ( e ) {
			setError( e.message );
		} finally {
			setDeleting( false );
			onBusy( false );
		}
	};

	return (
		<div className="open-optimizer-delete-originals">
			<p ref={ focus.fallback } tabIndex={ -1 }>
				{ sprintf(
					/* translators: %s: storage size, e.g. "12 MB". */
					__(
						'Original images currently use %s.',
						'open-image-optimizer'
					),
					formatBytes( bytes )
				) }
			</p>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ bytes > 0 && ! confirming && (
				<Button
					ref={ focus.trigger }
					variant="secondary"
					isDestructive
					disabled={ busy }
					onClick={ () => setConfirming( true ) }
				>
					{ __( 'Delete all originals…', 'open-image-optimizer' ) }
				</Button>
			) }
			{ confirming && (
				<div
					role="group"
					aria-label={ __(
						'Confirm deleting all originals',
						'open-image-optimizer'
					) }
					aria-describedby={ question }
				>
					<p id={ question }>
						{ __(
							'Delete every original? Optimized images stay, but they can no longer be restored or optimized again.',
							'open-image-optimizer'
						) }
					</p>
					<Button
						variant="primary"
						isDestructive
						onClick={ deleteAll }
						isBusy={ deleting }
						disabled={ busy }
					>
						{ __( 'Delete all originals', 'open-image-optimizer' ) }
					</Button>{ ' ' }
					<Button
						ref={ focus.safe }
						variant="tertiary"
						onClick={ () => setConfirming( false ) }
						disabled={ deleting }
					>
						{ __( 'Keep originals', 'open-image-optimizer' ) }
					</Button>
				</div>
			) }
		</div>
	);
}
