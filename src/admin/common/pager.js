/**
 * Previous and next page buttons for a paged table.
 */
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * @param {Object}                 props
 * @param {number}                 props.page      Current page.
 * @param {number}                 props.pages     Pages.
 * @param {string}                 props.label     Accessible name of the navigation.
 * @param {string}                 props.className
 * @param {(page: number) => void} props.onChange
 */
export default function Pager( { page, pages, label, className, onChange } ) {
	return (
		<nav className={ className } aria-label={ label }>
			<Button
				variant="secondary"
				size="compact"
				disabled={ page <= 1 }
				onClick={ () => onChange( page - 1 ) }
			>
				{ __( 'Previous page', 'open-image-optimizer' ) }
			</Button>
			<span>
				{ sprintf(
					/* translators: 1: current page, 2: number of pages. */
					__( 'Page %1$d of %2$d', 'open-image-optimizer' ),
					page,
					pages
				) }
			</span>
			<Button
				variant="secondary"
				size="compact"
				disabled={ page >= pages }
				onClick={ () => onChange( page + 1 ) }
			>
				{ __( 'Next page', 'open-image-optimizer' ) }
			</Button>
		</nav>
	);
}
