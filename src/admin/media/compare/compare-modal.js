/**
 * Before/after comparison of the main file. The output shown (the
 * file or its WebP version) and its quality can be changed; the qualities
 * chosen apply to this run only. Comparing an optimized image starts on the
 * files on disk (the file and its WebP version), which can't be posted: only
 * a new encode can.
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

import { FOCUSABLE_WHEN_DISABLED } from '../../common/focusable';
import { formatBytes, formatPercent } from '../../common/format';
import { versionReasonText, encodingText, reasonText } from '../messages';
import CompareView from './compare-view';
import {
	outputName,
	outputOf,
	outputsOf,
	qualityKey,
	resultText,
	sideName,
	useEncodes,
} from './encodes';
import './compare.scss';

/**
 * @param {Object}                        props
 * @param {Blob}                          props.original   Source bytes.
 * @param {Blob|null}                     props.optimized  Optimized bytes, or null when not smaller.
 * @param {Object}                        props.report     Worker report, or { encoding } of the file on disk.
 * @param {Object<string, Blob>}          [props.versions] Versions the preview made, by format.
 * @param {Object}                        [props.quality]  The qualities the preview used: { jpeg, webp, png_lossy }.
 * @param {?(quality: Object) => Promise} [props.encode]   Encodes the main file at other qualities, or
 *                                                         null when only comparing.
 * @param {boolean}                       [props.onDisk]   The first result is the file on disk.
 * @param {boolean}                       props.busy       Replacing is in progress.
 * @param {?(choice: Object) => void}     props.onReplace  Replaces the files with the result chosen
 *                                                         ({ quality, report, file, versions }), or null
 *                                                         while there is nothing to replace with.
 * @param {() => void}                    props.onCancel   Cancels, or closes when only comparing.
 */
export default function CompareModal( {
	original,
	optimized,
	report,
	versions = {},
	quality = {},
	encode = null,
	onDisk = false,
	busy,
	onReplace,
	onCancel,
} ) {
	const [ chosen, setOutput ] = useState( 'file' );
	// A result may not have the output chosen (a file on disk with no WebP
	// version, or one that wasn't smaller): it shows its file, and the
	// choice stays for the results that have it.
	const outputFor = ( result ) =>
		outputsOf( result.report ).includes( chosen ) ? chosen : 'file';
	const encodes = useEncodes( {
		initial: { report, file: optimized, versions },
		quality,
		encode,
		onShown: ( result ) =>
			speak( resultText( result, outputFor( result ), original.size ) ),
	} );
	const { current, pending } = encodes;
	const output = outputFor( current );
	const shown = outputOf( current, output );
	const name = outputName( current.report, output );
	const side = sideName( current.report, output );
	const key = encode ? qualityKey( current.report, output ) : null;
	const outputs = encode ? outputsOf( current.report ) : [ 'file' ];

	// The side labels show each output's size; this says why one is missing.
	const missingText = () =>
		output === 'file'
			? sprintf(
					/* translators: %s: reason. */
					__(
						'The main file was not made smaller: %s. The other sizes may still be.',
						'open-image-optimizer'
					),
					reasonText( shown.report.reason )
				)
			: sprintf(
					/* translators: 1: output name, e.g. "WebP version", 2: reason. */
					__( 'No %1$s: %2$s.', 'open-image-optimizer' ),
					name,
					versionReasonText( shown.report.reason )
				);

	/**
	 * A side's size, its saving and how it was encoded.
	 *
	 * @param {Blob}    blob     The output.
	 * @param {Object=} encoding { lossy, quality } from its report.
	 * @return {string} E.g. "700 kB, −42%, lossy, quality 82".
	 */
	const detailText = ( blob, encoding ) => {
		const size = sprintf(
			/* translators: 1: size, 2: percentage saved. */
			__( '%1$s, −%2$s', 'open-image-optimizer' ),
			formatBytes( blob.size ),
			formatPercent( original.size - blob.size, original.size )
		);
		const how = encodingText( encoding );
		return how
			? sprintf(
					/* translators: 1: a size and its saving, or an output name, e.g. "700 kB, −42%" or "WebP version", 2: how it was encoded, e.g. "lossy, quality 82". */
					__( '%1$s, %2$s', 'open-image-optimizer' ),
					size,
					how
				)
			: size;
	};

	// The view only knows each side's image and what to label it with.
	const sides = [
		{
			key: 'original',
			src: original,
			label: __( 'Original', 'open-image-optimizer' ),
			detail: formatBytes( original.size ),
		},
	];
	if ( shown.blob ) {
		sides.push( {
			// One key for every output, so the view keeps its state.
			key: 'optimized',
			src: shown.blob,
			label: side,
			detail: pending
				? __( 'Encoding…', 'open-image-optimizer' )
				: detailText( shown.blob, shown.report.encoding ),
		} );
	}

	const resultLabel = ( result ) =>
		outputsOf( result.report )
			.map( ( each ) => {
				const { blob, report: made } = outputOf( result, each );
				const encoding = encodingText( made.encoding );
				return sprintf(
					/* translators: 1: output name, 2: encoding, 3: size or "none". */
					__( '%1$s %2$s: %3$s', 'open-image-optimizer' ),
					outputName( result.report, each ),
					encoding,
					blob
						? formatBytes( blob.size )
						: __( 'none', 'open-image-optimizer' )
				);
			} )
			.join( '; ' );

	return (
		<Modal
			title={ __( 'Compare before and after', 'open-image-optimizer' ) }
			onRequestClose={ busy ? () => {} : onCancel }
			size="fill"
			className="open-optimizer-compare"
			overlayClassName="open-optimizer-compare-overlay"
		>
			{ ! shown.blob && (
				<p className="open-optimizer-compare__missing">
					{ missingText() }
				</p>
			) }

			{ encode && (
				<div className="open-optimizer-compare__encode">
					{ outputs.length > 1 && (
						<div
							role="group"
							aria-label={ __(
								'Output',
								'open-image-optimizer'
							) }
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
					{ key && (
						<RangeControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							className="open-optimizer-compare__quality"
							label={ sprintf(
								/* translators: %s: output name, e.g. "JPEG" or "WebP version". */
								__( '%s quality', 'open-image-optimizer' ),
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
					) }
					{ /* Nothing to say of an output made in an unknown way. */ }
					{ ! key && ( shown.report.encoding || ! shown.blob ) && (
						<p className="open-optimizer-compare__lossless">
							{ shown.report.encoding
								? __(
										'Lossless: no quality to choose.',
										'open-image-optimizer'
									)
								: __(
										'Not encoded: no quality to choose.',
										'open-image-optimizer'
									) }
						</p>
					) }
					{ encodes.results.length > 1 && (
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							className="open-optimizer-compare__results"
							label={ __(
								'Results so far',
								'open-image-optimizer'
							) }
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

			{ onReplace && (
				// Until there is a result to optimize with, the header's Close and
				// Escape are enough.
				<div className="open-optimizer-compare__actions">
					<Button
						variant="primary"
						onClick={ () =>
							onReplace( {
								quality: current.quality,
								report: current.report,
								file: current.file,
								versions: current.versions,
							} )
						}
						isBusy={ busy }
						disabled={
							busy ||
							pending ||
							( onDisk && current === encodes.results[ 0 ] )
						}
						{ ...FOCUSABLE_WHEN_DISABLED }
					>
						{ __( 'Optimize this image', 'open-image-optimizer' ) }
					</Button>
					<Button
						variant="tertiary"
						onClick={ onCancel }
						disabled={ busy }
					>
						{ __( 'Cancel', 'open-image-optimizer' ) }
					</Button>
				</div>
			) }
		</Modal>
	);
}
