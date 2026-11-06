/**
 * Keyboard focus for an inline confirmation that replaces the button asking
 * for it (WCAG 2.4.3): opening it focuses its safe choice, and closing it
 * returns focus to that button, or to a fallback when the button is gone
 * (the action removed it).
 */
import { useEffect, useRef } from '@wordpress/element';

/**
 * @param {boolean} open       Whether the confirmation is showing.
 * @param {Object}  [existing] An existing ref to use as the fallback.
 * @return {{trigger: Object, safe: Object, fallback: Object}} Refs for the
 *         asking button, the safe choice ("Keep …") and the fallback, which
 *         needs tabIndex -1 unless it is focusable.
 */
export default function useConfirmFocus( open, existing ) {
	const trigger = useRef( null );
	const safe = useRef( null );
	const own = useRef( null );
	const fallback = existing || own;
	const shown = useRef( false );

	useEffect( () => {
		if ( open ) {
			shown.current = true;
			safe.current?.focus();
		} else if ( shown.current ) {
			shown.current = false;
			( trigger.current || fallback.current )?.focus();
		}
	}, [ open, fallback ] );

	return { trigger, safe, fallback };
}

/**
 * After an action that may have removed the focused button (Pause becomes
 * Resume), focuses `element` if focus fell back to the page; focus the user
 * moved elsewhere is left alone.
 *
 * @param {?HTMLElement} element Element to focus, with tabIndex -1 unless focusable.
 */
export function refocusIfLost( element ) {
	window.setTimeout( () => {
		const active = element?.ownerDocument.activeElement;
		if (
			element?.isConnected &&
			( ! active || active === active.ownerDocument.body )
		) {
			element.focus();
		}
	}, 0 );
}
