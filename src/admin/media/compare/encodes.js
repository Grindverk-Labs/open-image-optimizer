/**
 * Re-encoding the previewed file at other qualities. Each result is the
 * whole encode of the main file: the file in its own format and its versions,
 * so the one chosen can be posted as it is.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { formatBytes, formatPercent } from '../../common/format';
import { versionReasonText, encodingText, reasonText } from '../messages';

/** How long the quality must stay put before it is encoded. */
const ENCODE_DELAY = 400;

const FORMAT_NAMES = {
	'image/jpeg': 'JPEG',
	'image/png': 'PNG',
	'image/webp': 'WebP',
};

/**
 * The outputs of a preview the view can show: the file, and each version the
 * run makes for it.
 *
 * @param {Object} report Worker report of the main file.
 * @return {string[]} 'file', then version formats ('webp').
 */
export const outputsOf = ( report ) => [
	'file',
	...Object.keys( report.versions ?? {} ),
];

/**
 * The quality setting an output is encoded with, or null when it has none
 * to choose: lossless, or not encoded at all (skipped before encoding).
 *
 * @param {Object} report Worker report of the main file.
 * @param {string} output 'file' or a version format.
 * @return {?string} 'jpeg', 'webp', 'png_lossy' or null.
 */
export function qualityKey( report, output ) {
	if ( output !== 'file' ) {
		return report.versions?.[ output ]?.encoding?.lossy ? output : null;
	}
	if ( ! report.encoding?.lossy ) {
		return null;
	}
	return (
		{
			'image/jpeg': 'jpeg',
			'image/png': 'png_lossy',
			'image/webp': 'webp',
		}[ report.mime ] ?? null
	);
}

/**
 * The name of an output, as its side and controls are labelled.
 *
 * @param {Object} report Worker report of the main file.
 * @param {string} output 'file' or a version format.
 * @return {string} "JPEG", "WebP version", …
 */
export function outputName( report, output ) {
	if ( output === 'webp' ) {
		return __( 'WebP version', 'open-image-optimizer' );
	}
	return (
		FORMAT_NAMES[ report.mime ] ?? __( 'Optimized', 'open-image-optimizer' )
	);
}

/**
 * The name of an output's side in the view: the file is "Optimized JPEG",
 * a version keeps its own name ("WebP version").
 *
 * @param {Object} report Worker report of the main file, or { mime, encoding }
 *                        of the file on disk.
 * @param {string} output 'file' or a version format.
 * @return {string} Side name.
 */
export function sideName( report, output ) {
	if ( output !== 'file' ) {
		return outputName( report, output );
	}
	const format = FORMAT_NAMES[ report.mime ];
	return format
		? sprintf(
				/* translators: %s: image format, e.g. "JPEG". */
				__( 'Optimized %s', 'open-image-optimizer' ),
				format
			)
		: __( 'Optimized', 'open-image-optimizer' );
}

/**
 * One output of a result: its bytes, report and encoding.
 *
 * @param {Object} result { report, file, versions }.
 * @param {string} output 'file' or a version format.
 * @return {{ blob: ?Blob, report: Object }} The output.
 */
export const outputOf = ( result, output ) =>
	output === 'file'
		? { blob: result.file, report: result.report }
		: {
				blob: result.versions?.[ output ] ?? null,
				report: result.report.versions?.[ output ] ?? {},
			};

/**
 * What a result gave for one output, in a sentence: its size and saving, or
 * why there is none. Spoken when a requested encode settles.
 *
 * @param {Object} result   { report, file, versions }.
 * @param {string} output   'file' or a version format.
 * @param {number} original Size of the original file.
 * @return {string} "WebP version, lossy, quality 75: 324 kB (−60%)."
 */
export function resultText( result, output, original ) {
	const { blob, report } = outputOf( result, output );
	const name = outputName( result.report, output );
	const encoding = encodingText( report.encoding );
	const label = encoding
		? sprintf(
				/* translators: 1: a size and its saving, or an output name, e.g. "700 kB, −42%" or "WebP version", 2: how it was encoded, e.g. "lossy, quality 82". */
				__( '%1$s, %2$s', 'open-image-optimizer' ),
				name,
				encoding
			)
		: name;
	if ( blob ) {
		return sprintf(
			/* translators: 1: output and encoding, 2: size, 3: percentage saved. */
			__( '%1$s: %2$s (−%3$s).', 'open-image-optimizer' ),
			label,
			formatBytes( blob.size ),
			formatPercent( original - blob.size, original )
		);
	}
	return sprintf(
		/* translators: 1: output and encoding, 2: why there is no output. */
		__( '%1$s: %2$s.', 'open-image-optimizer' ),
		label,
		output === 'file'
			? reasonText( report.reason )
			: versionReasonText( report.reason )
	);
}

/**
 * @param {Object} quality { jpeg, webp, png_lossy }.
 * @return {string} A key for the qualities.
 */
const keyOf = ( quality ) =>
	[ quality.jpeg, quality.webp, quality.png_lossy ].join( '/' );

/**
 * The results computed so far and the one shown, with a way to ask for
 * other qualities. A quality that stays put for ENCODE_DELAY is encoded,
 * unless it already was; a later request drops an earlier one's result.
 *
 * @param {Object}                                props
 * @param {Object}                                props.initial The preview: { report, file, versions }.
 * @param {Object}                                props.quality The qualities it was encoded with.
 * @param {?(quality: Object) => Promise<Object>} props.encode  Encodes at other qualities, or null.
 * @param {(result: Object) => void}              props.onShown Called when a requested result is shown.
 * @return {{ results: Object[], current: Object, quality: Object, pending: boolean, error: ?string, request: (quality: Object, now?: boolean) => void }} State.
 */
export function useEncodes( { initial, quality: first, encode, onShown } ) {
	const [ results, setResults ] = useState( () => [
		{ ...initial, quality: first, key: keyOf( first ) },
	] );
	const [ currentKey, setCurrentKey ] = useState( keyOf( first ) );
	const [ quality, setQuality ] = useState( first );
	const [ pending, setPending ] = useState( false );
	const [ error, setError ] = useState( null );
	const latest = useRef( 0 );
	const timer = useRef();
	const known = useRef( results );
	known.current = results;
	const shown = useRef( onShown );
	shown.current = onShown;

	// Closing drops whatever is still encoding.
	useEffect(
		() => () => {
			latest.current++;
			window.clearTimeout( timer.current );
		},
		[]
	);

	const show = ( result ) => {
		setCurrentKey( result.key );
		setPending( false );
		shown.current?.( result );
	};

	/**
	 * Asks for a result at these qualities.
	 *
	 * @param {Object}  next  { jpeg, webp, png_lossy }.
	 * @param {boolean} [now] Show it without waiting (a result chosen from the list).
	 */
	const request = ( next, now = false ) => {
		const id = ++latest.current;
		window.clearTimeout( timer.current );
		setQuality( next );
		setError( null );
		const key = keyOf( next );
		const run = async () => {
			const found = known.current.find( ( r ) => r.key === key );
			if ( found ) {
				show( found );
				return;
			}
			try {
				const made = await encode( next );
				if ( id !== latest.current ) {
					return; // Asked for something else meanwhile.
				}
				const result = { ...made, quality: next, key };
				setResults( ( list ) => [ ...list, result ] );
				show( result );
			} catch ( e ) {
				if ( id === latest.current ) {
					setPending( false );
					setError( e.message );
				}
			}
		};
		setPending( true );
		if ( now ) {
			run();
		} else {
			timer.current = window.setTimeout( run, ENCODE_DELAY );
		}
	};

	return {
		results,
		current: results.find( ( r ) => r.key === currentKey ) ?? results[ 0 ],
		quality,
		pending,
		error,
		request,
	};
}
