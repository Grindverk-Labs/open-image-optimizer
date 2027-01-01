/**
 * "Put the original images back now": restores every image that is still
 * optimized and has originals, in batches, with a progress bar. Also the way
 * to prepare deleting the plugin, so a large library isn't restored in the
 * one request that deletes it.
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { API_BASE } from '../../runner/api';
import { refocusIfLost } from '../common/confirm-focus';
import { FOCUSABLE_WHEN_DISABLED } from '../common/focusable';
import { cleanupText } from '../media/messages';
import CacheWarning from './cache-warning';
import resultText from './restore-result';

const RESTORE = `${ API_BASE }/originals/restore`;

/**
 * @param {Object}                      props
 * @param {?number}                     props.restorable Images still optimized with originals, null while unknown.
 * @param {boolean}                     props.busy       Another tool, or this one, is running.
 * @param {(busy: boolean) => void}     props.onBusy     Called when a run starts and ends.
 * @param {(remaining: number) => void} props.onDone     Called with the images still optimized after a run.
 */
export default function RestoreOriginals( {
	restorable,
	busy,
	onBusy,
	onDone,
} ) {
	const [ progress, setProgress ] = useState( null ); // { done, total } while running.
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ settled, setSettled ] = useState( 0 );
	const resultRef = useRef( null );

	useEffect( () => {
		if ( settled ) {
			refocusIfLost( resultRef.current );
		}
	}, [ settled ] );

	const run = async () => {
		const total = restorable;
		const totals = { restored: 0, partly: 0, unchanged: 0, failed: 0 };
		const problems = {};
		setResult( null );
		setError( null );
		setProgress( { done: 0, total } );
		onBusy( true );
		speak(
			__( 'Putting the original images back.', 'open-image-optimizer' )
		);
		try {
			let after = 0;
			let done = false;
			while ( ! done ) {
				const batch = await apiFetch( {
					path: RESTORE,
					method: 'POST',
					data: { after },
				} );
				Object.keys( totals ).forEach( ( name ) => {
					totals[ name ] += batch[ name ];
				} );
				Object.assign( problems, batch.problems );
				after = batch.after;
				done = batch.done;
				setProgress( {
					done: Math.min(
						total,
						Object.values( totals ).reduce( ( a, b ) => a + b )
					),
					total,
				} );
			}
			setResult( totals );
			const warning = cleanupText( problems );
			if ( warning ) {
				setError( `${ resultText( totals ) } ${ warning }` );
			} else {
				speak( resultText( totals ) );
			}
			// Still optimized, as the server counts them.
			onDone( totals.partly + totals.unchanged + totals.failed );
		} catch ( e ) {
			// The notice is announced.
			setError( `${ e.message } ${ cleanupText( problems ) }`.trim() );
		} finally {
			setProgress( null );
			onBusy( false );
			setSettled( ( count ) => count + 1 );
		}
	};

	const running = progress !== null;
	return (
		<div className="open-optimizer-restore-originals">
			{ running && (
				<p>
					<progress
						max={ progress.total }
						value={ progress.done }
						aria-label={ __(
							'Putting the original images back',
							'open-image-optimizer'
						) }
					/>{ ' ' }
					{ sprintf(
						/* translators: 1: images finished, 2: images in all. */
						_n(
							'%1$d of %2$d image',
							'%1$d of %2$d images',
							progress.total,
							'open-image-optimizer'
						),
						progress.done,
						progress.total
					) }
				</p>
			) }
			<div ref={ resultRef } tabIndex={ -1 }>
				{ result && <p>{ resultText( result ) }</p> }
				{ ! running && ! result && restorable === 0 && (
					<p>
						{ __(
							'No optimized image has originals to put back.',
							'open-image-optimizer'
						) }
					</p>
				) }
				{ ! running && ! result && restorable > 0 && (
					<p className="description">
						{ sprintf(
							/* translators: %d: number of images. */
							_n(
								'%d image is optimized and has its originals.',
								'%d images are optimized and have their originals.',
								restorable,
								'open-image-optimizer'
							),
							restorable
						) }
					</p>
				) }
			</div>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ ( running || result || restorable > 0 ) && <CacheWarning /> }
			{ ( running || restorable > 0 ) && (
				<Button
					variant="secondary"
					onClick={ run }
					isBusy={ running }
					disabled={ busy }
					{ ...FOCUSABLE_WHEN_DISABLED }
					__next40pxDefaultSize
				>
					{ __(
						'Put the original images back now',
						'open-image-optimizer'
					) }
				</Button>
			) }
		</div>
	);
}
