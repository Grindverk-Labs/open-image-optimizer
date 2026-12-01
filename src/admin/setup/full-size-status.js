/**
 * The full-size uploads WordPress keeps beside scaled images, and "Delete
 * full-size uploads now": after a confirmation, deletes them in batches with
 * a progress bar, as "Put the original images back now" restores.
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useEffect, useId, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import useConfirmFocus from '../common/confirm-focus';
import { formatBytes } from '../media/format';

const FULL_SIZE = '/open-optimizer/v1/full-size';

/**
 * The end of a run, in words.
 *
 * @param {{deleted: number, kept: number, failed: number, bytes: number}} result Images and bytes freed.
 * @return {string} Sentences.
 */
export function resultText( { deleted, kept, failed, bytes } ) {
	const parts = [
		sprintf(
			/* translators: 1: number of images, 2: storage size, e.g. "12 MB". */
			_n(
				'Deleted the full-size upload of %1$d image, freeing %2$s.',
				'Deleted the full-size uploads of %1$d images, freeing %2$s.',
				deleted,
				'open-optimizer'
			),
			deleted,
			formatBytes( bytes )
		),
	];
	if ( kept ) {
		parts.push(
			sprintf(
				/* translators: %d: number of images. */
				_n(
					'%d image kept its full-size upload: another image uses the same files, or it is stored elsewhere.',
					'%d images kept their full-size uploads: another image uses the same files, or they are stored elsewhere.',
					kept,
					'open-optimizer'
				),
				kept
			)
		);
	}
	if ( failed ) {
		parts.push(
			sprintf(
				/* translators: %d: number of images. */
				_n(
					"%d full-size upload couldn't be deleted. Try again.",
					"%d full-size uploads couldn't be deleted. Try again.",
					failed,
					'open-optimizer'
				),
				failed
			)
		);
	}
	return parts.join( ' ' );
}

export default function FullSizeStatus() {
	const [ usage, setUsage ] = useState( null );
	const [ confirming, setConfirming ] = useState( false );
	const [ progress, setProgress ] = useState( null ); // { done, total } while running.
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const focus = useConfirmFocus( confirming );
	const question = useId();

	useEffect( () => {
		apiFetch( { path: FULL_SIZE } )
			.then( setUsage )
			.catch( ( e ) => setError( e.message ) );
	}, [] );

	const run = async () => {
		const total = usage.count;
		const totals = { deleted: 0, kept: 0, failed: 0, bytes: 0 };
		setResult( null );
		setError( null );
		setProgress( { done: 0, total } );
		speak( __( 'Deleting the full-size uploads.', 'open-optimizer' ) );
		try {
			let after = 0;
			let done = false;
			while ( ! done ) {
				const batch = await apiFetch( {
					path: `${ FULL_SIZE }/delete`,
					method: 'POST',
					data: { after },
				} );
				Object.keys( totals ).forEach( ( name ) => {
					totals[ name ] += batch[ name ];
				} );
				after = batch.after;
				done = batch.done;
				setProgress( {
					done: Math.min(
						total,
						totals.deleted + totals.kept + totals.failed
					),
					total,
				} );
			}
			setResult( totals );
			setUsage( await apiFetch( { path: FULL_SIZE } ) );
			speak( resultText( totals ) );
		} catch ( e ) {
			// The notice is announced.
			setError( e.message );
		} finally {
			setProgress( null );
			setConfirming( false );
		}
	};

	if ( ! usage ) {
		return error ? (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		) : null;
	}

	const running = progress !== null;
	return (
		<div className="open-optimizer-full-size-status">
			<div ref={ focus.fallback } tabIndex={ -1 }>
				{ result && <p>{ resultText( result ) }</p> }
				<p className="description">
					{ usage.count > 0
						? sprintf(
								/* translators: 1: number of images, 2: storage size, e.g. "12 MB". */
								_n(
									'%1$d image keeps its full-size upload, using %2$s.',
									'%1$d images keep their full-size uploads, using %2$s.',
									usage.count,
									'open-optimizer'
								),
								usage.count,
								formatBytes( usage.bytes )
							)
						: __(
								'No image keeps a full-size upload.',
								'open-optimizer'
							) }
				</p>
			</div>
			{ running && (
				<p>
					<progress
						max={ progress.total }
						value={ progress.done }
						aria-label={ __(
							'Deleting the full-size uploads',
							'open-optimizer'
						) }
					/>{ ' ' }
					{ sprintf(
						/* translators: 1: images finished, 2: images in all. */
						_n(
							'%1$d of %2$d image',
							'%1$d of %2$d images',
							progress.total,
							'open-optimizer'
						),
						progress.done,
						progress.total
					) }
				</p>
			) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ usage.count > 0 && ! confirming && (
				<Button
					ref={ focus.trigger }
					variant="secondary"
					isDestructive
					onClick={ () => setConfirming( true ) }
				>
					{ __( 'Delete full-size uploads…', 'open-optimizer' ) }
				</Button>
			) }
			{ confirming && (
				<div
					role="group"
					aria-label={ __(
						'Confirm deleting the full-size uploads',
						'open-optimizer'
					) }
					aria-describedby={ question }
				>
					<p id={ question }>
						{ __(
							"Delete the full-size uploads? Visitors keep seeing the same images, but the full resolution is gone for good: Restore can't bring it back.",
							'open-optimizer'
						) }
					</p>
					<Button
						variant="primary"
						isDestructive
						onClick={ run }
						isBusy={ running }
						disabled={ running }
					>
						{ __( 'Delete full-size uploads', 'open-optimizer' ) }
					</Button>{ ' ' }
					<Button
						ref={ focus.safe }
						variant="tertiary"
						onClick={ () => setConfirming( false ) }
						disabled={ running }
					>
						{ __( 'Keep them', 'open-optimizer' ) }
					</Button>
				</div>
			) }
		</div>
	);
}
