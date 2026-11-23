/**
 * A group of radio buttons, each with a description and optional content
 * under it. WordPress 6.6's RadioControl has no per-option description.
 */

/**
 * @typedef {Object} Choice
 * @property {string}                    value         Value.
 * @property {string}                    label         Label.
 * @property {string}                    [description] Description under the label.
 * @property {import('react').ReactNode} [children]    Content under the description.
 */

/**
 * @param {Object}                  props
 * @param {string}                  props.name         Group name, unique on the page.
 * @param {string}                  props.legend       Group label.
 * @param {boolean}                 [props.hideLegend] Whether the legend is for screen readers only.
 * @param {string}                  props.selected     Selected value.
 * @param {(value: string) => void} props.onChange     Called with the chosen value.
 * @param {Choice[]}                props.options      Options.
 */
export default function ChoiceRadios( {
	name,
	legend,
	hideLegend = false,
	selected,
	onChange,
	options,
} ) {
	return (
		<fieldset>
			<legend
				className={ hideLegend ? 'screen-reader-text' : undefined }
				style={ { fontWeight: 600, marginBlockEnd: '0.5rem' } }
			>
				{ legend }
			</legend>
			{ options.map( ( option ) => {
				const id = `${ name }-${ option.value }`;
				return (
					<div
						key={ option.value }
						style={ { marginBlock: '0.75rem' } }
					>
						<input
							type="radio"
							id={ id }
							name={ name }
							value={ option.value }
							checked={ selected === option.value }
							onChange={ () => onChange( option.value ) }
							aria-describedby={
								option.description
									? `${ id }-description`
									: undefined
							}
						/>
						<label htmlFor={ id }>{ option.label }</label>
						{ option.description && (
							<p
								id={ `${ id }-description` }
								className="description"
								style={ {
									marginBlock: '0.25rem 0',
									marginInlineStart: '1.75rem',
								} }
							>
								{ option.description }
							</p>
						) }
						{ option.children && (
							<div
								style={ {
									marginBlockStart: '0.5rem',
									marginInlineStart: '1.75rem',
								} }
							>
								{ option.children }
							</div>
						) }
					</div>
				);
			} ) }
		</fieldset>
	);
}
