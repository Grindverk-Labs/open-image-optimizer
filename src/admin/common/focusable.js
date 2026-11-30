/**
 * Props for a Button that stays focusable while disabled (it gets
 * aria-disabled instead of disabled, so focus stays on it): WordPress 6.7
 * and later read accessibleWhenDisabled, 6.6 (the oldest supported) reads
 * __experimentalIsFocusable, which later versions map to the first. Drop
 * the second once 6.7 is the oldest supported version.
 */
export const FOCUSABLE_WHEN_DISABLED = {
	accessibleWhenDisabled: true,
	__experimentalIsFocusable: true,
};
