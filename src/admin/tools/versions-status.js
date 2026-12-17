/**
 * Storage used by WebP versions, and "Delete WebP versions".
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useEffect, useId, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { API_BASE } from '../../runner/api';
import useConfirmFocus from '../common/confirm-focus';
import { formatBytes } from '../common/format';
import CacheWarning from './cache-warning';

const VERSIONS = `${ API_BASE }/versions`;

/**
 * @param {Object}                  props
 * @param {number}                  props.refresh Changes when the usage should be loaded again.
 * @param {boolean}                 props.busy    Another tool, or this one, is running.
 * @param {(busy: boolean) => void} props.onBusy  Called when the deletion starts and ends.
 */
export default function VersionsStatus( { refresh, busy, onBusy } ) {
	const [ usage, setUsage ] = useState( null );
	const [ confirming, setConfirming ] = useState( false );
	const [ deleting, setDeleting ] = useState( false );
	const [ deleted, setDeleted ] = useState( false );
	const [ summary, setSummary ] = useState( null );
	const [ error, setError ] = useState( null );
	const focus = useConfirmFocus( confirming );
	const question = useId();
	const warning = useId();

	useEffect( () => {
		apiFetch( { path: VERSIONS } )
			.then( setUsage )
			.catch( ( e ) => setError( e.message ) );
	}, [ refresh ] );

	const deleteAll = async () => {
		setDeleting( true );
		onBusy( true );
		setError( null );
		setSummary( null );
		speak( __( 'Deleting the WebP versions.', 'open-optimizer' ) );
		try {
			const result = await apiFetch( {
				path: VERSIONS,
				method: 'DELETE',
			} );
			setUsage( result );
			setConfirming( false );
			setDeleted( true );
			const messages = [
				sprintf(
					/* translators: %d: number of images. */
					_n(
						'Deleted the WebP versions of %d image.',
						'Deleted the WebP versions of %d images.',
						result.deleted,
						'open-optimizer'
					),
					result.deleted
				),
			];
			if ( result.failed ) {
				messages.push(
					sprintf(
						/* translators: %d: number of images. */
						_n(
							'WebP versions of %d image could not all be deleted.',
							'WebP versions of %d images could not all be deleted.',
							result.failed,
							'open-optimizer'
						),
						result.failed
					)
				);
			}
			if ( result.conflicts ) {
				messages.push(
					__(
						'Some files differ from the recorded versions. Check them before trying again.',
						'open-optimizer'
					)
				);
			}
			const message = messages.join( ' ' );
			setSummary( message );
			speak( message );
		} catch ( e ) {
			// The notice is announced.
			setError( e.message );
		} finally {
			setDeleting( false );
			onBusy( false );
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
		<div className="open-optimizer-versions-status">
			<p ref={ focus.fallback } tabIndex={ -1 }>
				{ sprintf(
					/* translators: %s: storage size, e.g. "12 MB". */
					__( 'WebP versions currently use %s.', 'open-optimizer' ),
					formatBytes( usage.bytes )
				) }
			</p>
			{ summary && <p>{ summary }</p> }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ ( usage.files > 0 || usage.pending > 0 || deleted ) && (
				<CacheWarning id={ warning } />
			) }
			{ ( usage.files > 0 || usage.pending > 0 ) && ! confirming && (
				<Button
					ref={ focus.trigger }
					variant="secondary"
					isDestructive
					disabled={ busy }
					onClick={ () => setConfirming( true ) }
				>
					{ __( 'Delete WebP versions…', 'open-optimizer' ) }
				</Button>
			) }
			{ confirming && (
				<div
					role="group"
					aria-label={ __(
						'Confirm deleting the WebP versions',
						'open-optimizer'
					) }
					aria-describedby={ `${ question } ${ warning }` }
				>
					<p id={ question }>
						{ __(
							'Delete every WebP version? The JPEG and PNG files stay as they are, and browsers are sent those instead.',
							'open-optimizer'
						) }
					</p>
					<Button
						variant="primary"
						isDestructive
						onClick={ deleteAll }
						isBusy={ deleting }
						disabled={ busy }
					>
						{ __( 'Delete WebP versions', 'open-optimizer' ) }
					</Button>{ ' ' }
					<Button
						ref={ focus.safe }
						variant="tertiary"
						onClick={ () => setConfirming( false ) }
						disabled={ deleting }
					>
						{ __( 'Keep WebP versions', 'open-optimizer' ) }
					</Button>
				</div>
			) }
		</div>
	);
}
