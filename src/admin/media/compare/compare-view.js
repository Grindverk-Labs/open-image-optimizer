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
import { __, sprintf } from '@wordpress/i18n';

import { refocusIfLost } from '../../common/confirm-focus';
import { FOCUSABLE_WHEN_DISABLED } from '../../common/focusable';
import { formatPercent } from '../../common/format';
import ImageLayer, { useDecodedImage } from './image-layer';
import SplitHandle from './split-handle';
import {
	MAX_SCALE,
	ZOOM_KEYS,
	center,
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
	// Both images share one view only when they have the same size, which
	// optimizing guarantees; otherwise they are shown one at a time.
	// A side that went away (an output with no image) may still be decoded.
	const first = decoded[ 0 ].image;
	const second = sides[ 1 ] ? decoded[ 1 ].image : null;
	const matched = Boolean(
		ready &&
		second &&
		first.width === second.width &&
		first.height === second.height
	);
	const [ chosenMode, setMode ] = useState( 'slider' );
	const mode = matched ? chosenMode : 'toggle';
	const image = decoded[ mode === 'toggle' ? shownIndex : 0 ].image;
	const [ split, setSplit ] = useState( 50 );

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
			// In pane pixels, also while the modal's opening animation
			// scales it.
			const k = rect.width / pane.offsetWidth || 1;
			apply(
				zoomAt(
					now.view,
					wheelScale( now.view.scale, event ),
					{
						x: ( event.clientX - rect.left ) / k - pane.clientLeft,
						y: ( event.clientY - rect.top ) / k - pane.clientTop,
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

	// A zoom button disabled at its limit keeps focus (FOCUSABLE_WHEN_DISABLED);
	// should focus be lost anyway, it goes to the image.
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
		if ( event.key in pans ) {
			apply(
				panBy( now.view, ...pans[ event.key ], now.image, now.pane )
			);
		} else if ( event.key in ZOOM_KEYS ) {
			zoom( ZOOM_KEYS[ event.key ] );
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
			panBy(
				from.view,
				event.clientX - from.x,
				event.clientY - from.y,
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

	// Hidden from browsing (the pane is named after them); each pane is
	// described by its labels, so its sizes are heard on focus.
	const labelId = ( side ) => `${ HELP }-${ side.key }`;
	const label = ( side, end ) => (
		<span
			id={ labelId( side ) }
			className={ `open-optimizer-compare__label${
				end ? ' is-end' : ''
			}` }
			aria-hidden="true"
		>
			<strong>{ side.label }</strong> { side.detail }
		</span>
	);

	const layer = ( index, position = '' ) => (
		<div
			className={ `open-optimizer-compare__layer${
				position ? ` is-${ position }` : ''
			}` }
		>
			<ImageLayer
				image={ decoded[ index ].image }
				alt={ sides[ index ].label }
				className="open-optimizer-compare__image"
			/>
		</div>
	);

	/**
	 * @param {string}   key        React key.
	 * @param {string}   name       Accessible name.
	 * @param {Element}  children   Layers, labels and handle.
	 * @param {Object[]} shownSides The sides whose labels the pane shows.
	 * @param {Object}   style      Inline style.
	 * @param {boolean}  measured   The pane the view is sized by; side by
	 *                              side, both are the same size.
	 */
	const pane = (
		key,
		name,
		children,
		shownSides,
		style,
		measured = true
	) => (
		// A labelled region, like the scrollable one it replaces: focusable,
		// and its keys move and zoom the image as scrolling keys would.
		// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions
		<div
			key={ key }
			ref={ measured ? setPaneEl : undefined }
			className={ `${ PANE }${ dragging ? ' is-dragging' : '' }` }
			style={ style }
			tabIndex={ 0 }
			role="region"
			aria-label={ name }
			aria-describedby={ [ ...shownSides.map( labelId ), HELP ].join(
				' '
			) }
			onKeyDown={ onKeyDown }
			onPointerDown={ onPointerDown }
			onPointerMove={ onPointerMove }
			onPointerUp={ endDrag }
			onPointerCancel={ endDrag }
		>
			{ children }
		</div>
	);

	const modes = {
		slider: () =>
			pane(
				'slider',
				sprintf(
					/* translators: 1: "Original", 2: "Optimized JPEG" or "WebP version". */
					__( '%1$s and %2$s', 'open-image-optimizer' ),
					sides[ 0 ].label,
					sides[ 1 ].label
				),
				<>
					{ layer( 0, 'first' ) }
					{ layer( 1, 'second' ) }
					{ label( sides[ 0 ] ) }
					{ label( sides[ 1 ], true ) }
					<SplitHandle value={ split } onChange={ setSplit } />
				</>,
				sides,
				{ '--oo-split': `${ split }%` }
			),
		sideBySide: () =>
			sides.map( ( side, index ) =>
				pane(
					side.key,
					side.label,
					<>
						{ layer( index ) }
						{ label( side ) }
					</>,
					[ side ],
					undefined,
					index === 0
				)
			),
		toggle: () =>
			pane(
				sides[ shownIndex ].key,
				sides[ shownIndex ].label,
				<>
					{ layer( shownIndex ) }
					{ label( sides[ shownIndex ] ) }
				</>,
				[ sides[ shownIndex ] ]
			),
	};

	let content = <Spinner />;
	if ( failed ) {
		content = (
			<p className="open-optimizer-compare__failed">
				{ __(
					'The image could not be shown.',
					'open-image-optimizer'
				) }
			</p>
		);
	} else if ( ready ) {
		content = modes[ mode ]();
	}

	const modeLabels = {
		slider: __( 'Slider', 'open-image-optimizer' ),
		sideBySide: __( 'Side by side', 'open-image-optimizer' ),
		toggle: __( 'Toggle', 'open-image-optimizer' ),
	};

	return (
		<>
			<div className="open-optimizer-compare__controls">
				{ matched && (
					<div
						role="group"
						aria-label={ __( 'View', 'open-image-optimizer' ) }
						className="open-optimizer-compare__modes"
					>
						{ Object.entries( modeLabels ).map(
							( [ key, text ] ) => (
								<Button
									key={ key }
									variant={
										mode === key ? 'primary' : 'secondary'
									}
									aria-pressed={ mode === key }
									onClick={ () => setMode( key ) }
								>
									{ text }
								</Button>
							)
						) }
					</div>
				) }
				{ sides.length > 1 && mode === 'toggle' && (
					<div
						role="group"
						aria-label={ __(
							'Image shown',
							'open-image-optimizer'
						) }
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
					aria-label={ __( 'Zoom', 'open-image-optimizer' ) }
					className="open-optimizer-compare__zoom"
				>
					<Button variant="secondary" onClick={ zoomButton( 'fit' ) }>
						{ __( 'Fit', 'open-image-optimizer' ) }
					</Button>
					<Button
						variant="secondary"
						onClick={ zoomButton( 'actual' ) }
					>
						{ formatPercent( 1, 1 ) }
					</Button>
					<Button
						icon="minus"
						label={ __( 'Zoom out', 'open-image-optimizer' ) }
						onClick={ zoomButton( 'out' ) }
						disabled={ fitted }
						{ ...FOCUSABLE_WHEN_DISABLED }
					/>
					<span className="open-optimizer-compare__level">
						{ formatPercent( scale, 1 ) }
					</span>
					<Button
						icon="plus"
						label={ __( 'Zoom in', 'open-image-optimizer' ) }
						onClick={ zoomButton( 'in' ) }
						disabled={ scale >= MAX_SCALE }
						{ ...FOCUSABLE_WHEN_DISABLED }
					/>
				</div>
			</div>
			<p id={ HELP } className="open-optimizer-compare__help">
				{ __(
					'Scroll or pinch to zoom, drag to move. With the image focused, arrow keys move it, + and - zoom, 0 fits it and 1 shows it at 100%.',
					'open-image-optimizer'
				) }
			</p>
			<div
				ref={ viewEl }
				className={ [
					'open-optimizer-compare__view',
					mode === 'sideBySide' && 'is-side-by-side',
					scale > 1.001 && 'is-pixelated',
				]
					.filter( Boolean )
					.join( ' ' ) }
			>
				{ content }
			</div>
		</>
	);
}
