/**
 * What "Put the original images back now" says when it ends.
 */
import { _n, sprintf } from '@wordpress/i18n';

/**
 * The end of a run, in words.
 *
 * @param {{restored: number, partly: number, unchanged: number, failed: number, version_failed: number}} result Images.
 * @return {string} Sentences.
 */
export default function resultText( {
	restored,
	partly,
	unchanged,
	failed,
	version_failed: versionFailed,
} ) {
	const parts = [
		sprintf(
			/* translators: %d: number of images. */
			_n(
				'Original images put back: %d image.',
				'Original images put back: %d images.',
				restored,
				'open-optimizer'
			),
			restored
		),
	];
	if ( partly ) {
		parts.push(
			sprintf(
				/* translators: %d: number of images. */
				_n(
					'%d image was put back in part: files changed since it was optimized were left as they are.',
					'%d images were put back in part: files changed since they were optimized were left as they are.',
					partly,
					'open-optimizer'
				),
				partly
			)
		);
	}
	if ( unchanged ) {
		parts.push(
			sprintf(
				/* translators: %d: number of images. */
				_n(
					'%d image was changed since it was optimized and was left as it is.',
					'%d images were changed since they were optimized and were left as they are.',
					unchanged,
					'open-optimizer'
				),
				unchanged
			)
		);
	}
	if ( failed ) {
		parts.push(
			sprintf(
				/* translators: %d: number of images. */
				_n(
					"%d image couldn't be put back. Try again.",
					"%d images couldn't be put back. Try again.",
					failed,
					'open-optimizer'
				),
				failed
			)
		);
	}
	if ( versionFailed ) {
		parts.push(
			sprintf(
				/* translators: %d: number of images. */
				_n(
					'%d image has WebP versions that could not be removed. Check the files before trying Delete WebP versions.',
					'%d images have WebP versions that could not be removed. Check the files before trying Delete WebP versions.',
					versionFailed,
					'open-optimizer'
				),
				versionFailed
			)
		);
	}
	return parts.join( ' ' );
}
