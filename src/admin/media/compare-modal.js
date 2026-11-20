/**
 * Before/after comparison of the main file (S2, S3), at 100% zoom.
 */
import { Button, CheckboxControl, Modal } from '@wordpress/components';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { encodingText, formatBytes, formatPercent, reasonText } from './format';

/**
 * @param {Object}      props
 * @param {Blob}        props.original  Source bytes.
 * @param {Blob|null}   props.optimized Optimized bytes, or null when not smaller.
 * @param {Object}      props.report    Worker report, or { encoding } of the file on disk.
 * @param {boolean}     props.busy      Replacing is in progress.
 * @param {?() => void} props.onReplace Replaces the files, or null to only
 *                                      compare (an optimized image).
 * @param {() => void}  props.onCancel  Cancels, or closes when only comparing.
 */
export default function CompareModal( {
	original,
	optimized,
	report,
	busy,
	onReplace,
	onCancel,
} ) {
	const [ showing, setShowing ] = useState(
		optimized ? 'optimized' : 'original'
	);
	const [ sideBySide, setSideBySide ] = useState( false );
	const urls = useMemo(
		() => ( {
			original: URL.createObjectURL( original ),
			optimized: optimized ? URL.createObjectURL( optimized ) : null,
		} ),
		[ original, optimized ]
	);
	useEffect(
		() => () => {
			URL.revokeObjectURL( urls.original );
			if ( urls.optimized ) {
				URL.revokeObjectURL( urls.optimized );
			}
		},
		[ urls ]
	);

	// Side by side, both panes scroll together.
	const panes = useRef( [] );
	const syncScroll = ( from ) => {
		for ( const pane of panes.current ) {
			if ( pane && pane !== from ) {
				pane.scrollTop = from.scrollTop;
				pane.scrollLeft = from.scrollLeft;
			}
		}
	};

	const labels = {
		original: __( 'Original', 'open-optimizer' ),
		optimized: __( 'Optimized', 'open-optimizer' ),
	};
	const pane = ( which, index ) => (
		<figure className="open-optimizer-compare__pane" key={ which }>
			<div
				className="open-optimizer-compare__scroll"
				ref={ ( el ) => ( panes.current[ index ] = el ) }
				onScroll={ ( event ) => syncScroll( event.currentTarget ) }
				// Scrollable regions must be reachable by keyboard.

				tabIndex={ 0 }
				role="region"
				aria-label={ labels[ which ] }
			>
				<img src={ urls[ which ] } alt={ labels[ which ] } />
			</div>
			{ sideBySide && <figcaption>{ labels[ which ] }</figcaption> }
		</figure>
	);

	const saved = optimized ? original.size - optimized.size : 0;
	const encoding = encodingText( report.encoding );

	const sizesText = () => {
		if ( ! optimized ) {
			return sprintf(
				/* translators: %s: reason. */
				__(
					'The main file was not made smaller: %s. The other sizes may still be.',
					'open-optimizer'
				),
				reasonText( report.reason )
			);
		}
		const sizes = [
			formatBytes( original.size ),
			formatBytes( optimized.size ),
			formatPercent( saved, original.size ),
		];
		return encoding
			? sprintf(
					/* translators: 1: original size, 2: optimized size, 3: percentage saved, 4: encoding, e.g. "lossless". */
					__(
						'Original: %1$s. Optimized: %2$s (−%3$s, %4$s).',
						'open-optimizer'
					),
					...sizes,
					encoding
				)
			: sprintf(
					/* translators: 1: original size, 2: optimized size, 3: percentage saved. */
					__(
						'Original: %1$s. Optimized: %2$s (−%3$s).',
						'open-optimizer'
					),
					...sizes
				);
	};

	return (
		<Modal
			title={ __( 'Compare before and after', 'open-optimizer' ) }
			onRequestClose={ busy ? () => {} : onCancel }
			size="large"
			className="open-optimizer-compare"
			overlayClassName="open-optimizer-compare-overlay"
		>
			<p className="open-optimizer-compare__sizes">{ sizesText() }</p>

			{ optimized && (
				<div className="open-optimizer-compare__controls">
					<div
						role="group"
						aria-label={ __( 'Image shown', 'open-optimizer' ) }
						className="open-optimizer-compare__switch"
					>
						{ [ 'original', 'optimized' ].map( ( which ) => (
							<Button
								key={ which }
								variant={
									showing === which ? 'primary' : 'secondary'
								}
								aria-pressed={ showing === which }
								onClick={ () => setShowing( which ) }
								disabled={ sideBySide }
							>
								{ labels[ which ] }
							</Button>
						) ) }
					</div>
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ __( 'Side by side', 'open-optimizer' ) }
						checked={ sideBySide }
						onChange={ setSideBySide }
					/>
				</div>
			) }

			<div
				className={ `open-optimizer-compare__view${
					sideBySide ? ' is-side-by-side' : ''
				}` }
			>
				{ sideBySide
					? [ 'original', 'optimized' ].map( pane )
					: pane( showing, 0 ) }
			</div>

			<div className="open-optimizer-compare__actions">
				{ onReplace ? (
					<>
						<Button
							variant="primary"
							onClick={ onReplace }
							isBusy={ busy }
							disabled={ busy }
						>
							{ __( 'Optimize this image', 'open-optimizer' ) }
						</Button>
						<Button
							variant="tertiary"
							onClick={ onCancel }
							disabled={ busy }
						>
							{ __( 'Cancel', 'open-optimizer' ) }
						</Button>
					</>
				) : (
					<Button variant="secondary" onClick={ onCancel }>
						{ __( 'Close', 'open-optimizer' ) }
					</Button>
				) }
			</div>
		</Modal>
	);
}
