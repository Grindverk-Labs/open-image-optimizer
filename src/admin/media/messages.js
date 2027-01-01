/**
 * Text about files and how they fared, for the optimization panel, the
 * compare view and the log.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

import { formatBytes, formatPercent } from '../common/format';

/** The site's size limits, as the page's config gives them. */
let limits = null;

/**
 * Sets the size limits the reasons name. Each page calls it with its config.
 *
 * @param {?{maxBytes: number, maxMegapixels: number}} value Limits, or null.
 */
export function setLimits( value ) {
	limits = value ?? null;
}

/**
 * Why a file is over a limit, naming the limit when the page gave it. The
 * full-size upload WordPress keeps beside a scaled image is the file that
 * usually is, and it is never shown on the site: that is said too.
 *
 * @param {string}   reason      'too-large-bytes' or 'too-many-pixels'.
 * @param {string[]} [sizeNames] The file's size names.
 * @return {?string} Explanation, or null for another reason.
 */
function limitText( reason, sizeNames = [] ) {
	const fullSize =
		sizeNames.length === 1 && sizeNames[ 0 ] === 'original_image';
	if ( reason === 'too-large-bytes' && limits?.maxBytes ) {
		const limit = formatBytes( limits.maxBytes );
		return fullSize
			? sprintf(
					/* translators: %s: the size limit, e.g. "25 MB". */
					__(
						'the full-size upload, not shown on the site, is over the %s limit',
						'open-image-optimizer'
					),
					limit
				)
			: sprintf(
					/* translators: %s: the size limit, e.g. "25 MB". */
					__( 'file is over the %s limit', 'open-image-optimizer' ),
					limit
				);
	}
	if ( reason === 'too-many-pixels' && limits?.maxMegapixels ) {
		const limit = new Intl.NumberFormat().format( limits.maxMegapixels );
		return fullSize
			? sprintf(
					/* translators: %s: the pixel limit in megapixels, e.g. "24". */
					__(
						'the full-size upload, not shown on the site, is over the %s-megapixel limit',
						'open-image-optimizer'
					),
					limit
				)
			: sprintf(
					/* translators: %s: the pixel limit in megapixels, e.g. "24". */
					__(
						'image is over the %s-megapixel limit',
						'open-image-optimizer'
					),
					limit
				);
	}
	return null;
}

/**
 * @param {string|null} reason      Reason code from the server or worker.
 * @param {string[]}    [sizeNames] Size names of the file it is about.
 * @return {string} Explanation.
 */
export function reasonText( reason, sizeNames = [] ) {
	const limit = limitText( reason, sizeNames );
	if ( limit ) {
		return limit;
	}
	const texts = {
		'unsupported-format': __(
			'format not supported',
			'open-image-optimizer'
		),
		animated: __(
			'animated images are not optimized',
			'open-image-optimizer'
		),
		cmyk: __( 'CMYK images are not optimized', 'open-image-optimizer' ),
		'too-large-bytes': __(
			'file is over the size limit',
			'open-image-optimizer'
		),
		'too-many-pixels': __(
			'image is over the pixel limit',
			'open-image-optimizer'
		),
		'no-original': __(
			'already optimized, and its original was not kept',
			'open-image-optimizer'
		),
		missing: __( 'file is missing', 'open-image-optimizer' ),
		'original-missing': __(
			'the original of this file is missing',
			'open-image-optimizer'
		),
		'upload-too-large': __(
			'the optimized file is larger than this server accepts as an upload',
			'open-image-optimizer'
		),
		stale: __(
			'file changed while it was being optimized',
			'open-image-optimizer'
		),
		'not-smaller': __(
			'already as small as it gets',
			'open-image-optimizer'
		),
		'versions-only': __(
			'already optimized; only its missing WebP versions were made',
			'open-image-optimizer'
		),
		'mime-mismatch': __(
			'result had the wrong format',
			'open-image-optimizer'
		),
		'dimensions-changed': __(
			'result had the wrong size',
			'open-image-optimizer'
		),
		'original-failed': __(
			'the original could not be saved',
			'open-image-optimizer'
		),
		'write-failed': __(
			'the file could not be written',
			'open-image-optimizer'
		),
		vetoed: __( 'blocked by a site customization', 'open-image-optimizer' ),
		'browser-unsupported': __(
			'this browser cannot run the optimizer',
			'open-image-optimizer'
		),
		'worker-error': __(
			'the optimizer stopped unexpectedly',
			'open-image-optimizer'
		),
		corrupt: __( 'file is damaged', 'open-image-optimizer' ),
		'decode-failed': __( 'file could not be read', 'open-image-optimizer' ),
		'encode-failed': __(
			'file could not be compressed',
			'open-image-optimizer'
		),
		'metadata-failed': __(
			'metadata could not be kept',
			'open-image-optimizer'
		),
		'verify-failed': __(
			'the result did not check out',
			'open-image-optimizer'
		),
		'missing-file': __(
			'no optimized file was received',
			'open-image-optimizer'
		),
		deleted: __( 'the image was deleted', 'open-image-optimizer' ),
		busy: __(
			'another optimization of this image was under way',
			'open-image-optimizer'
		),
		'nothing-to-do': __(
			'nothing left to optimize',
			'open-image-optimizer'
		),
		'rename-conflict': __(
			'a renamed file could not be matched safely to its original',
			'open-image-optimizer'
		),
		'original-conflict': __(
			'the file does not match its record. The saved original was left untouched. Check both copies',
			'open-image-optimizer'
		),
		'original-kept': __(
			'the image was replaced, or was renamed after it changed. The original of the old file was kept in the originals folder',
			'open-image-optimizer'
		),
		'not-queued': __(
			'it could not be queued. Optimize it from its Optimization panel',
			'open-image-optimizer'
		),
		'version-record-failed': __(
			'the WebP record could not be updated. Check the database',
			'open-image-optimizer'
		),
		shared: __(
			'its files are shared with another image, which optimizes them',
			'open-image-optimizer'
		),
		'size-not-generated': __(
			'WordPress could not generate this size',
			'open-image-optimizer'
		),
		'generation-failed': __(
			'generating missing sizes stopped unexpectedly',
			'open-image-optimizer'
		),
		partial: __(
			'some files could not be optimized',
			'open-image-optimizer'
		),
	};
	return texts[ reason ] || reason || '';
}

/**
 * Why a file has no version in another format.
 *
 * @param {string} reason Reason code from the server or worker.
 * @return {string} Explanation.
 */
export function versionReasonText( reason ) {
	const texts = {
		'not-smaller': __(
			'not smaller than the file',
			'open-image-optimizer'
		),
		'gain-map': __(
			'HDR images with a gain map get no WebP versions',
			'open-image-optimizer'
		),
		orientation: __(
			'the file is stored rotated, with a rotation tag',
			'open-image-optimizer'
		),
		'too-large-for-webp': sprintf(
			/* translators: %s: the largest width or height WebP allows, e.g. "16,383". */
			__(
				'over %s pixels wide or high, the most WebP allows',
				'open-image-optimizer'
			),
			new Intl.NumberFormat().format( 16383 )
		),
		offloaded: __(
			'the image is served from cloud storage',
			'open-image-optimizer'
		),
		'missing-version': __(
			'no WebP version was received',
			'open-image-optimizer'
		),
		'version-conflict': __(
			'an existing WebP file could not be verified and was left alone',
			'open-image-optimizer'
		),
		'version-delete-failed': __(
			'the WebP file could not be deleted. Remove it manually from uploads',
			'open-image-optimizer'
		),
		'outside-uploads': __(
			'the WebP version would be outside the uploads folder',
			'open-image-optimizer'
		),
		'upload-too-large': __(
			'the file and its WebP version are larger than this server accepts as an upload',
			'open-image-optimizer'
		),
	};
	return texts[ reason ] || reasonText( reason );
}

/**
 * @param {Object} problems Cleanup results keyed by uploads-relative path.
 * @return {string} WebP problems to show with the action's result.
 */
export function cleanupText( problems = {} ) {
	return Object.entries( problems )
		.map(
			( [ path, status ] ) =>
				`${ path }: ${ versionReasonText( `version-${ status }` ) }`
		)
		.join( '; ' );
}

/**
 * A version's size and what it saves against the file before optimization,
 * e.g. "400 kB (−60%)", the same base as the file's own percentage.
 *
 * @param {number} bytes Version size.
 * @param {number} base  The file's size before optimization.
 * @return {string} Size and saving.
 */
export const versionSize = ( bytes, base ) =>
	base > bytes
		? sprintf(
				/* translators: 1: a size, e.g. "46.5 MB", 2: the percentage saved. */
				__( '%1$s (−%2$s)', 'open-image-optimizer' ),
				formatBytes( bytes ),
				formatPercent( base - bytes, base )
			)
		: formatBytes( bytes );

/**
 * The WebP version of a file, for the details list: its size and saving, or
 * why the last run made none. Empty when there is nothing to say.
 *
 * @param {Object} file   From GET /media/{id}.
 * @param {Object} [last] This file's result from the last run, or its state
 *                        in the active job.
 * @return {string} Version text.
 */
export function versionText( file, last ) {
	if ( last?.status === 'waiting' || last?.status === 'working' ) {
		return '';
	}
	const outcome = last?.versions?.webp;
	if ( outcome && outcome.status !== 'done' ) {
		return sprintf(
			/* translators: %s: reason, e.g. "not smaller than the file". */
			__( 'No WebP version: %s', 'open-image-optimizer' ),
			versionReasonText( outcome.reason )
		);
	}
	const version = file.versions?.webp;
	if ( ! version ) {
		return '';
	}
	const size = versionSize(
		version.bytes,
		file.optimized?.source_bytes ?? file.bytes
	);
	const encoding = encodingText(
		typeof version.lossy === 'boolean' ? version : undefined
	);
	return encoding
		? sprintf(
				/* translators: 1: size, e.g. "400 kB (−60%)", 2: encoding, e.g. "lossless". */
				__( 'WebP version: %1$s, %2$s', 'open-image-optimizer' ),
				size,
				encoding
			)
		: sprintf(
				/* translators: %s: size, e.g. "400 kB (−60%)". */
				__( 'WebP version: %s', 'open-image-optimizer' ),
				size
			);
}

/**
 * How a file was encoded, for the file details and the compare view.
 *
 * @param {Object|undefined} encoding { mime, lossy, quality } from the file's record.
 * @return {string} E.g. "lossy, quality 80", "lossless", or '' when unknown.
 */
export function encodingText( encoding ) {
	if ( ! encoding ) {
		return '';
	}
	return encoding.lossy
		? sprintf(
				/* translators: %d: encoder quality, 0 to 100. */
				__( 'lossy, quality %d', 'open-image-optimizer' ),
				encoding.quality
			)
		: __( 'lossless', 'open-image-optimizer' );
}

/**
 * Whether any PNG of an attachment was optimized with lossy compression.
 *
 * @param {Object[]} files From GET /media/{id}.
 * @return {boolean} Lossy PNG.
 */
export const hasLossyPng = ( files ) =>
	files.some(
		( f ) =>
			f.optimized?.encoding?.mime === 'image/png' &&
			f.optimized.encoding.lossy
	);

/**
 * One-line status of an attachment.
 *
 * @param {Object} status From GET /media/{id}.
 * @return {string} Summary.
 */
export function summaryText( status ) {
	const { totals, files } = status;
	if ( ! totals.optimized ) {
		if ( ! totals.eligible ) {
			const reason = files.find( ( f ) => f.reason )?.reason;
			return sprintf(
				/* translators: %s: reason, e.g. "image is over the pixel limit". */
				__( 'Cannot be optimized: %s.', 'open-image-optimizer' ),
				reasonText( reason )
			);
		}
		// Only the files WordPress kept from before an edit are optimized:
		// Restore puts them back, not the image as it was.
		return totals.restorable
			? __(
					'Not optimized since it was edited. Restoring puts back the files from before the edit; the edited image stays.',
					'open-image-optimizer'
				)
			: __( 'Not optimized.', 'open-image-optimizer' );
	}
	const saved = totals.sourceBytes - totals.optimizedBytes;
	let text = sprintf(
		/* translators: 1: bytes saved, e.g. "120 kB", 2: percentage. */
		__( 'Optimized: %1$s smaller (−%2$s).', 'open-image-optimizer' ),
		formatBytes( saved ),
		formatPercent( saved, totals.sourceBytes )
	);
	if ( hasLossyPng( files ) ) {
		text += ' ' + __( 'Lossy PNG compression.', 'open-image-optimizer' );
	}
	if ( totals.optimized < totals.files ) {
		return (
			text +
			' ' +
			sprintf(
				/* translators: 1: optimized sizes, 2: all sizes of the image. */
				_n(
					'%1$d of %2$d size.',
					'%1$d of %2$d sizes.',
					totals.files,
					'open-image-optimizer'
				),
				totals.optimized,
				totals.files
			)
		);
	}
	return text;
}

/**
 * Status of one file for the details list.
 *
 * @param {Object} file   From GET /media/{id}.
 * @param {Object} [last] This file's result from the last run, or its state
 *                        in the active job (waiting, working).
 * @return {string} Status text.
 */
export function fileText( file, last ) {
	if ( last?.status === 'waiting' ) {
		return sprintf(
			/* translators: %s: file size, e.g. "1.2 MB". */
			__( '%s, waiting', 'open-image-optimizer' ),
			formatBytes( file.bytes )
		);
	}
	if ( last?.status === 'working' ) {
		return sprintf(
			/* translators: %s: file size, e.g. "1.2 MB". */
			__( '%s, optimizing…', 'open-image-optimizer' ),
			formatBytes( file.bytes )
		);
	}
	if ( last && last.status !== 'done' ) {
		return sprintf(
			/* translators: %s: reason. */
			__( 'Not replaced: %s', 'open-image-optimizer' ),
			reasonText( last.reason, file.sizeNames )
		);
	}
	if ( file.optimized ) {
		const { source_bytes: from, optimized_bytes: to } = file.optimized;
		const sizes = sprintf(
			/* translators: 1: original size, 2: optimized size, 3: percentage. */
			__( '%1$s → %2$s (−%3$s)', 'open-image-optimizer' ),
			formatBytes( from ),
			formatBytes( to ),
			formatPercent( from - to, from )
		);
		const encoding = encodingText( file.optimized.encoding );
		return encoding
			? sprintf(
					/* translators: 1: a size and its saving, or an output name, e.g. "700 kB, −42%" or "WebP version", 2: how it was encoded, e.g. "lossy, quality 82". */
					__( '%1$s, %2$s', 'open-image-optimizer' ),
					sizes,
					encoding
				)
			: sizes;
	}
	if ( ! file.eligible ) {
		return reasonText( file.reason, file.sizeNames );
	}
	return formatBytes( file.bytes );
}
