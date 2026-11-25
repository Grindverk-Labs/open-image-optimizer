/**
 * The compare view: images on one shared zoom and position.
 *
 * The position lives in a ref and is written as CSS custom properties on the
 * view, which every image reads in its transform, so every pane moves in the
 * same frame. React state holds only what the controls show.
 */
import { Button, Spinner } from '@wordpress/components';
import {
	useCallback,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { refocusIfLost } from '../../common/confirm-focus';
import { formatPercent } from '../format';
import ImageLayer, { useDecodedImage } from './image-layer';
import {
	MAX_SCALE,
	center,
	clampView,
	fitScale,
	fitView,
	isFitted,
	panBy,
	resizeView,
	stepScale,
	wheelScale,
	zoomAt,
} from './view-math';

const PANE = 'open-optimizer-compare__pane';
const HELP = 'open-optimizer-compare-help';

/**
 * @param {Object}   props
 * @param {Object[]} props.sides One or two { key, src: Blob, label, detail }.
 */
export default function CompareView( { sides } ) {
	const decoded = [
		useDecodedImage( sides[ 0 ]?.src ),
		useDecodedImage( sides[ 1 ]?.src ),
	];
	const [ shown, setShown ] = useState( sides[ sides.length - 1 ].key );
	const shownIndex = Math.max(
		0,
		sides.findIndex( ( side ) => side.key === shown )
	);
	const ready = sides.every( ( side, i ) => decoded[ i ].image );
	const failed = decoded.some( ( d ) => d.failed );
	const image = decoded[ shownIndex ].image;

	const [ scale, setScale ] = useState( 1 );
	const [ fitted, setFitted ] = useState( true );
	const [ dragging, setDragging ] = useState( false );
	const [ paneEl, setPaneEl ] = useState( null );
	const viewEl = useRef( null );
	// The view, the pane and image sizes it was made for.
	const current = useRef( { view: null, pane: null, image: null } );
	const drag = useRef( null );

	const apply = useCallback( ( view ) => {
		const now = current.current;
		now.view = view;
		const style = viewEl.current?.style;
		style?.setProperty( '--oo-x', `${ view.x }px` );
		style?.setProperty( '--oo-y', `${ view.y }px` );
		style?.setProperty( '--oo-scale', view.scale );
		setScale( view.scale );
		setFitted( isFitted( view, now.image, now.pane ) );
	}, [] );

	// Fit on first show; afterwards keep the view as the pane resizes.
	const width = image?.width;
	const height = image?.height;
	useLayoutEffect( () => {
		if ( ! paneEl || ! width ) {
			return;
		}
		const now = current.current;
		const size = () => ( {
			width: paneEl.clientWidth,
			height: paneEl.clientHeight,
		} );
		const sameImage =
			now.image?.width === width && now.image?.height === height;
		const pane = size();
		const view =
			sameImage && now.view
				? resizeView( now.view, now.image, now.pane, pane )
				: fitView( { width, height }, pane );
		now.image = { width, height };
		now.pane = pane;
		apply( view );

		const observer = new window.ResizeObserver( () => {
			const next = size();
			if (
				next.width === now.pane.width &&
				next.height === now.pane.height
			) {
				return;
			}
			const resized = resizeView( now.view, now.image, now.pane, next );
			now.pane = next;
			apply( resized );
		} );
		observer.observe( paneEl );
		return () => observer.disconnect();
	}, [ paneEl, width, height, apply ] );

	// Any wheel zooms at the cursor; the modal doesn't scroll. React's
	// wheel listener is passive, so this one is added by hand.
	useEffect( () => {
		const el = viewEl.current;
		const onWheel = ( event ) => {
			const pane = event.target.closest?.( `.${ PANE }` );
			const now = current.current;
			if ( ! pane || ! now.view ) {
				return;
			}
			event.preventDefault();
			const rect = pane.getBoundingClientRect();
			apply(
				zoomAt(
					now.view,
					wheelScale( now.view.scale, event ),
					{
						x: event.clientX - rect.left - pane.clientLeft,
						y: event.clientY - rect.top - pane.clientTop,
					},
					now.image,
					now.pane
				)
			);
		};
		el.addEventListener( 'wheel', onWheel, { passive: false } );
		return () => el.removeEventListener( 'wheel', onWheel );
	}, [ apply ] );

	/**
	 * @param {string} how 'in', 'out', 'fit' or 'actual' (100%).
	 */
	const zoom = ( how ) => {
		const now = current.current;
		if ( ! now.view ) {
			return;
		}
		if ( how === 'fit' ) {
			apply( fitView( now.image, now.pane ) );
			return;
		}
		const fit = fitScale( now.image, now.pane );
		const target = {
			in: stepScale( now.view.scale, 1, fit ),
			out: stepScale( now.view.scale, -1, fit ),
			actual: 1,
		}[ how ];
		apply(
			zoomAt( now.view, target, center( now.pane ), now.image, now.pane )
		);
	};

	// A zoom button disabled at its limit keeps focus where WordPress
	// supports accessibleWhenDisabled; elsewhere focus goes to the image.
	const zoomButton = ( how ) => () => {
		zoom( how );
		refocusIfLost( paneEl );
	};

	const onKeyDown = ( event ) => {
		const now = current.current;
		if ( event.altKey || event.ctrlKey || event.metaKey || ! now.view ) {
			return;
		}
		const dx = now.pane.width / 10;
		const dy = now.pane.height / 10;
		const pans = {
			ArrowLeft: [ dx, 0 ],
			ArrowRight: [ -dx, 0 ],
			ArrowUp: [ 0, dy ],
			ArrowDown: [ 0, -dy ],
		};
		const zooms = {
			'+': 'in',
			'=': 'in',
			'-': 'out',
			0: 'fit',
			1: 'actual',
		};
		if ( event.key in pans ) {
			apply(
				panBy( now.view, ...pans[ event.key ], now.image, now.pane )
			);
		} else if ( event.key in zooms ) {
			zoom( zooms[ event.key ] );
		} else {
			return;
		}
		event.preventDefault();
	};

	const onPointerDown = ( event ) => {
		if ( event.button !== 0 || ! current.current.view ) {
			return;
		}
		event.currentTarget.setPointerCapture( event.pointerId );
		drag.current = {
			id: event.pointerId,
			x: event.clientX,
			y: event.clientY,
			view: current.current.view,
		};
		setDragging( true );
	};

	const onPointerMove = ( event ) => {
		const from = drag.current;
		if ( ! from || from.id !== event.pointerId ) {
			return;
		}
		const now = current.current;
		apply(
			clampView(
				{
					...from.view,
					x: from.view.x + event.clientX - from.x,
					y: from.view.y + event.clientY - from.y,
				},
				now.image,
				now.pane
			)
		);
	};

	const endDrag = ( event ) => {
		if ( drag.current?.id === event.pointerId ) {
			drag.current = null;
			setDragging( false );
		}
	};

	const label = ( side ) => (
		<span className="open-optimizer-compare__label" aria-hidden="true">
			<strong>{ side.label }</strong> { side.detail }
		</span>
	);

	const pane = ( index ) => {
		const side = sides[ index ];
		return (
			// A labelled region, like the scrollable one it replaces: focusable,
			// and its keys move and zoom the image as scrolling keys would.
			// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions
			<div
				key={ side.key }
				ref={ setPaneEl }
				className={ `${ PANE }${ dragging ? ' is-dragging' : '' }` }
				tabIndex={ 0 }
				role="region"
				aria-label={ side.label }
				aria-describedby={ HELP }
				onKeyDown={ onKeyDown }
				onPointerDown={ onPointerDown }
				onPointerMove={ onPointerMove }
				onPointerUp={ endDrag }
				onPointerCancel={ endDrag }
			>
				<ImageLayer
					image={ decoded[ index ].image }
					alt={ side.label }
					className="open-optimizer-compare__image"
				/>
				{ label( side ) }
			</div>
		);
	};

	let content = <Spinner />;
	if ( failed ) {
		content = (
			<p className="open-optimizer-compare__failed">
				{ __( 'The image could not be shown.', 'open-optimizer' ) }
			</p>
		);
	} else if ( ready ) {
		content = pane( shownIndex );
	}

	return (
		<>
			<div className="open-optimizer-compare__controls">
				{ sides.length > 1 && (
					<div
						role="group"
						aria-label={ __( 'Image shown', 'open-optimizer' ) }
						className="open-optimizer-compare__switch"
					>
						{ sides.map( ( side ) => (
							<Button
								key={ side.key }
								variant={
									shown === side.key ? 'primary' : 'secondary'
								}
								aria-pressed={ shown === side.key }
								onClick={ () => setShown( side.key ) }
							>
								{ side.label }
							</Button>
						) ) }
					</div>
				) }
				<div
					role="group"
					aria-label={ __( 'Zoom', 'open-optimizer' ) }
					className="open-optimizer-compare__zoom"
				>
					<Button variant="secondary" onClick={ zoomButton( 'fit' ) }>
						{ __( 'Fit', 'open-optimizer' ) }
					</Button>
					<Button
						variant="secondary"
						onClick={ zoomButton( 'actual' ) }
					>
						{ formatPercent( 1, 1 ) }
					</Button>
					<Button
						icon="minus"
						label={ __( 'Zoom out', 'open-optimizer' ) }
						onClick={ zoomButton( 'out' ) }
						disabled={ fitted }
						accessibleWhenDisabled
					/>
					<span className="open-optimizer-compare__level">
						{ formatPercent( scale, 1 ) }
					</span>
					<Button
						icon="plus"
						label={ __( 'Zoom in', 'open-optimizer' ) }
						onClick={ zoomButton( 'in' ) }
						disabled={ scale >= MAX_SCALE }
						accessibleWhenDisabled
					/>
				</div>
			</div>
			<p id={ HELP } className="open-optimizer-compare__help">
				{ __(
					'Scroll to zoom, drag to move. With the image focused, arrow keys move it, + and - zoom, 0 fits it and 1 shows it at 100%.',
					'open-optimizer'
				) }
			</p>
			<div
				ref={ viewEl }
				className={ `open-optimizer-compare__view${
					scale > 1.001 ? ' is-pixelated' : ''
				}` }
			>
				{ content }
			</div>
		</>
	);
}
