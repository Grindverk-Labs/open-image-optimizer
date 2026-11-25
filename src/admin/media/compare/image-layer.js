/**
 * One side of the compare view.
 *
 * `useDecodedImage` turns a blob into something ready to draw, and keeps the
 * previous image until a new blob has decoded, so a side can change its
 * image without a blank frame. `ImageLayer` draws it. Only these two know
 * how an image is shown, so a format the browser can't show could be drawn
 * on a canvas here instead.
 */
import { useEffect, useState } from '@wordpress/element';

/**
 * @param {?Blob} blob Encoded image, or null for none.
 * @return {Object} { image: ?{ url, width, height }, failed: boolean }.
 */
export function useDecodedImage( blob ) {
	const [ state, setState ] = useState( { image: null, failed: false } );

	useEffect( () => {
		if ( ! blob ) {
			setState( { image: null, failed: false } );
			return;
		}
		let current = true;
		const url = URL.createObjectURL( blob );
		const img = new window.Image();
		img.src = url;
		img.decode().then(
			() => {
				if ( ! current ) {
					URL.revokeObjectURL( url );
					return;
				}
				setState( {
					image: {
						url,
						width: img.naturalWidth,
						height: img.naturalHeight,
					},
					failed: false,
				} );
			},
			() => {
				URL.revokeObjectURL( url );
				if ( current ) {
					setState( { image: null, failed: true } );
				}
			}
		);
		return () => {
			// A blob replaced before it decoded is dropped when it does.
			current = false;
		};
	}, [ blob ] );

	// Each image's URL is revoked once another replaces it, or on unmount.
	const url = state.image?.url;
	useEffect( () => () => url && URL.revokeObjectURL( url ), [ url ] );

	return state;
}

/**
 * @param {Object} props
 * @param {Object} props.image     { url, width, height } from useDecodedImage.
 * @param {string} props.alt
 * @param {string} props.className
 */
export default function ImageLayer( { image, alt, className } ) {
	return (
		<img
			className={ className }
			src={ image.url }
			alt={ alt }
			width={ image.width }
			height={ image.height }
			draggable={ false }
		/>
	);
}
