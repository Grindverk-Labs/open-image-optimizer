/**
 * Monochrome admin bar icon (see optimize-icon.svg), styled via currentColor
 * so it adapts to every WordPress admin color scheme (dark and light).
 *
 * @param {Object}  props
 * @param {boolean} [props.working] Pulses while work is running without a progress fraction.
 */
export default function OptimizeIcon( { working = false } ) {
	return (
		<svg
			className={ `open-optimizer-widget__icon${
				working ? ' is-working' : ''
			}` }
			viewBox="0 0 128 128"
			width="16"
			height="16"
			fill="none"
			aria-hidden="true"
			focusable="false"
		>
			<path
				d="M112.119 63.674V12.889C112.119 7.964 108.155 4 103.23 4H12.889C7.964 4 4 7.964 4 12.889v90.342c0 4.925 3.964 8.888 8.889 8.888h51.514"
				stroke="currentColor"
				strokeWidth="8"
				strokeLinejoin="round"
			/>
			<path
				d="M86.917 83h37.166A3.917 3.917 0 0 1 128 86.917v37.166A3.917 3.917 0 0 1 124.083 128H86.917A3.917 3.917 0 0 1 83 124.083V86.917A3.917 3.917 0 0 1 86.917 83Z"
				fill="currentColor"
			/>
			<path
				d="M39.352 11.997v26.812H11.379v8.677h36.2V11.997Z"
				fill="currentColor"
			/>
			<path
				d="M58.443 40.027v18.111H39.547V64H64V40.027Z"
				fill="currentColor"
			/>
			<path
				d="M73.075 64v8.698H64v2.815h11.744V64Z"
				fill="currentColor"
			/>
		</svg>
	);
}
