/**
 * What "Put the original images back now" says when it ends.
 */
import { _n, sprintf } from '@wordpress/i18n';

/**
 * The end of a run, in words.
 *
 * @param {{restored: number, partly: number, unchanged: number, failed: number}} result Images.
 * @return {string} Sentences.
 */
export default function resultText( { restored, partly, unchanged, failed } ) {
	const parts = [
		sprintf(
			/* translators: %d: number of images. */
			_n(
				'Original images put back: %d image.',
				'Original images put back: %d images.',
				restored,
				'open-image-optimizer'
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
					'open-image-optimizer'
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
					'open-image-optimizer'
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
					'open-image-optimizer'
				),
				failed
			)
		);
	}
	return parts.join( ' ' );
}
