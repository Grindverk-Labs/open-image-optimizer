/**
 * Before/after comparison of the main file (S2, S3).
 */
import { Button, Modal } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

import {
	encodingText,
	formatBytes,
	formatPercent,
	reasonText,
} from '../format';
import CompareView from './compare-view';
import './compare.scss';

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

	// The view only knows each side's image and what to label it with.
	const sides = [
		{
			key: 'original',
			src: original,
			label: __( 'Original', 'open-optimizer' ),
			detail: formatBytes( original.size ),
		},
	];
	if ( optimized ) {
		sides.push( {
			key: 'optimized',
			src: optimized,
			label: __( 'Optimized', 'open-optimizer' ),
			detail: sprintf(
				/* translators: 1: optimized size, 2: percentage saved. */
				__( '%1$s, −%2$s', 'open-optimizer' ),
				formatBytes( optimized.size ),
				formatPercent( saved, original.size )
			),
		} );
	}

	return (
		<Modal
			title={ __( 'Compare before and after', 'open-optimizer' ) }
			onRequestClose={ busy ? () => {} : onCancel }
			size="fill"
			className="open-optimizer-compare"
			overlayClassName="open-optimizer-compare-overlay"
		>
			<p className="open-optimizer-compare__sizes">{ sizesText() }</p>

			<CompareView sides={ sides } />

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
