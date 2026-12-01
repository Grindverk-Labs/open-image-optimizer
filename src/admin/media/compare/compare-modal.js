/**
 * Before/after comparison of the main file (S2, S3). In a preview, the
 * output shown (the file or its WebP copy) and its quality can be changed;
 * the qualities chosen apply to this run only.
 */
import { speak } from '@wordpress/a11y';
import {
	Button,
	Modal,
	Notice,
	RangeControl,
	SelectControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	copyReasonText,
	encodingText,
	formatBytes,
	formatPercent,
	reasonText,
} from '../format';
import { FOCUSABLE_WHEN_DISABLED } from '../../common/focusable';
import CompareView from './compare-view';
import {
	outputName,
	outputOf,
	outputsOf,
	qualityKey,
	resultText,
	useEncodes,
} from './encodes';
import './compare.scss';

/**
 * @param {Object}                        props
 * @param {Blob}                          props.original  Source bytes.
 * @param {Blob|null}                     props.optimized Optimized bytes, or null when not smaller.
 * @param {Object}                        props.report    Worker report, or { encoding } of the file on disk.
 * @param {Object<string, Blob>}          [props.copies]  Copies the preview made, by format.
 * @param {Object}                        [props.quality] The qualities the preview used: { jpeg, webp, png_lossy }.
 * @param {?(quality: Object) => Promise} [props.encode]  Encodes the main file at other qualities, or
 *                                                        null when only comparing.
 * @param {boolean}                       props.busy      Replacing is in progress.
 * @param {?(choice: Object) => void}     props.onReplace Replaces the files with the result chosen
 *                                                        ({ quality, report, file, copies }), or null
 *                                                        to only compare (an optimized image).
 * @param {() => void}                    props.onCancel  Cancels, or closes when only comparing.
 */
export default function CompareModal( {
	original,
	optimized,
	report,
	copies = {},
	quality = {},
	encode = null,
	busy,
	onReplace,
	onCancel,
} ) {
	const [ output, setOutput ] = useState( 'file' );
	const encodes = useEncodes( {
		initial: { report, file: optimized, copies },
		quality,
		encode,
		onShown: ( result ) =>
			speak( resultText( result, output, original.size ) ),
	} );
	const { current, pending } = encodes;
	const shown = outputOf( current, output );
	const name = outputName( current.report, output );
	// The file keeps the words it had before there were copies.
	const sideName =
		output === 'file' ? __( 'Optimized', 'open-optimizer' ) : name;
	const key = encode ? qualityKey( current.report, output ) : null;
	const outputs = encode ? outputsOf( current.report ) : [ 'file' ];

	const sizesText = () => {
		const { blob } = shown;
		if ( ! blob ) {
			return output === 'file'
				? sprintf(
						/* translators: %s: reason. */
						__(
							'The main file was not made smaller: %s. The other sizes may still be.',
							'open-optimizer'
						),
						reasonText( shown.report.reason )
					)
				: sprintf(
						/* translators: 1: output name, e.g. "WebP version", 2: reason. */
						__( 'No %1$s: %2$s.', 'open-optimizer' ),
						name,
						copyReasonText( shown.report.reason )
					);
		}
		const sizes = [
			formatBytes( original.size ),
			sideName,
			formatBytes( blob.size ),
			formatPercent( original.size - blob.size, original.size ),
		];
		const encoding = encodingText( shown.report.encoding );
		return encoding
			? sprintf(
					/* translators: 1: original size, 2: output name, e.g. "Optimized" or "WebP version", 3: its size, 4: percentage saved, 5: encoding, e.g. "lossless". */
					__(
						'Original: %1$s. %2$s: %3$s (−%4$s, %5$s).',
						'open-optimizer'
					),
					...sizes,
					encoding
				)
			: sprintf(
					/* translators: 1: original size, 2: output name, e.g. "Optimized" or "WebP version", 3: its size, 4: percentage saved. */
					__(
						'Original: %1$s. %2$s: %3$s (−%4$s).',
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
	if ( shown.blob ) {
		sides.push( {
			// One key for every output, so the view keeps its state.
			key: 'optimized',
			src: shown.blob,
			label: sideName,
			detail: pending
				? __( 'Encoding…', 'open-optimizer' )
				: sprintf(
						/* translators: 1: size, 2: percentage saved. */
						__( '%1$s, −%2$s', 'open-optimizer' ),
						formatBytes( shown.blob.size ),
						formatPercent(
							original.size - shown.blob.size,
							original.size
						)
					),
		} );
	}

	const resultLabel = ( result ) =>
		outputsOf( result.report )
			.map( ( each ) => {
				const { blob, report: made } = outputOf( result, each );
				const encoding = encodingText( made.encoding );
				return sprintf(
					/* translators: 1: output name, 2: encoding, 3: size or "none". */
					__( '%1$s %2$s: %3$s', 'open-optimizer' ),
					outputName( result.report, each ),
					encoding,
					blob
						? formatBytes( blob.size )
						: __( 'none', 'open-optimizer' )
				);
			} )
			.join( '; ' );

	return (
		<Modal
			title={ __( 'Compare before and after', 'open-optimizer' ) }
			onRequestClose={ busy ? () => {} : onCancel }
			size="fill"
			className="open-optimizer-compare"
			overlayClassName="open-optimizer-compare-overlay"
		>
			<p className="open-optimizer-compare__sizes">{ sizesText() }</p>

			{ encode && (
				<div className="open-optimizer-compare__encode">
					{ outputs.length > 1 && (
						<div
							role="group"
							aria-label={ __( 'Output', 'open-optimizer' ) }
							className="open-optimizer-compare__outputs"
						>
							{ outputs.map( ( each ) => (
								<Button
									key={ each }
									variant={
										output === each
											? 'primary'
											: 'secondary'
									}
									aria-pressed={ output === each }
									onClick={ () => setOutput( each ) }
								>
									{ outputName( current.report, each ) }
								</Button>
							) ) }
						</div>
					) }
					{ key ? (
						<RangeControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							className="open-optimizer-compare__quality"
							label={ sprintf(
								/* translators: %s: output name, e.g. "JPEG" or "WebP version". */
								__( '%s quality', 'open-optimizer' ),
								name
							) }
							min={ 1 }
							max={ 100 }
							value={ encodes.quality[ key ] }
							onChange={ ( value ) =>
								value &&
								encodes.request( {
									...encodes.quality,
									[ key ]: value,
								} )
							}
						/>
					) : (
						<p className="open-optimizer-compare__lossless">
							{ shown.report.encoding
								? __(
										'Lossless: no quality to choose.',
										'open-optimizer'
									)
								: __(
										'Not encoded: no quality to choose.',
										'open-optimizer'
									) }
						</p>
					) }
					{ encodes.results.length > 1 && (
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							className="open-optimizer-compare__results"
							label={ __( 'Results so far', 'open-optimizer' ) }
							value={ current.key }
							options={ encodes.results.map( ( result ) => ( {
								value: result.key,
								label: resultLabel( result ),
							} ) ) }
							onChange={ ( value ) =>
								encodes.request(
									encodes.results.find(
										( r ) => r.key === value
									).quality,
									true
								)
							}
						/>
					) }
				</div>
			) }
			{ encodes.error && (
				<Notice status="error" isDismissible={ false }>
					{ encodes.error }
				</Notice>
			) }

			<CompareView sides={ sides } />

			<div className="open-optimizer-compare__actions">
				{ onReplace ? (
					<>
						<Button
							variant="primary"
							onClick={ () =>
								onReplace( {
									quality: current.quality,
									report: current.report,
									file: current.file,
									copies: current.copies,
								} )
							}
							isBusy={ busy }
							disabled={ busy || pending }
							{ ...FOCUSABLE_WHEN_DISABLED }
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
