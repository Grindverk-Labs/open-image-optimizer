/**
 * The divider of the slider mode: a WAI-ARIA slider for the split position,
 * dragged with the pointer or moved with the keys.
 */
import { useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { formatPercent } from '../../common/format';
import { ZOOM_KEYS, splitForKey } from './view-math';

/**
 * @param {Object}                  props
 * @param {number}                  props.value    Split position, 0 to 100.
 * @param {(value: number) => void} props.onChange
 */
export default function SplitHandle( { value, onChange } ) {
	const dragging = useRef( null );

	// The position under the pointer, as a percentage of the pane's width.
	const moveTo = ( event ) => {
		const rect = event.currentTarget.parentElement.getBoundingClientRect();
		const percent = ( ( event.clientX - rect.left ) / rect.width ) * 100;
		onChange( Math.min( 100, Math.max( 0, percent ) ) );
	};

	const onPointerDown = ( event ) => {
		if ( event.button !== 0 ) {
			return;
		}
		// The pane pans on drag; the divider doesn't.
		event.stopPropagation();
		event.currentTarget.setPointerCapture( event.pointerId );
		dragging.current = event.pointerId;
		moveTo( event );
	};

	const onPointerMove = ( event ) => {
		if ( dragging.current === event.pointerId ) {
			moveTo( event );
		}
	};

	const endDrag = ( event ) => {
		if ( dragging.current === event.pointerId ) {
			dragging.current = null;
		}
	};

	const onKeyDown = ( event ) => {
		const next = splitForKey( Math.round( value ), event.key );
		if ( next === null ) {
			// The image's zoom keys work with the image focused, not here.
			// Other keys (Tab, Escape) go on as usual.
			if ( event.key in ZOOM_KEYS ) {
				event.stopPropagation();
			}
			return;
		}
		// The pane's own arrow keys would pan the image.
		event.preventDefault();
		event.stopPropagation();
		onChange( next );
	};

	return (
		<div
			className="open-optimizer-compare__split"
			role="slider"
			tabIndex={ 0 }
			aria-label={ __( 'Split position', 'open-image-optimizer' ) }
			aria-orientation="horizontal"
			aria-valuemin={ 0 }
			aria-valuemax={ 100 }
			aria-valuenow={ Math.round( value ) }
			aria-valuetext={ formatPercent( Math.round( value ), 100 ) }
			onPointerDown={ onPointerDown }
			onPointerMove={ onPointerMove }
			onPointerUp={ endDrag }
			onPointerCancel={ endDrag }
			onKeyDown={ onKeyDown }
		>
			<span className="open-optimizer-compare__grip" aria-hidden="true">
				<span className="dashicons dashicons-leftright" />
			</span>
		</div>
	);
}
