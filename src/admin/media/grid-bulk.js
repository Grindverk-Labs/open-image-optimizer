/**
 * Adds an "Optimize" button to the Media Library Grid view's Bulk Select
 * toolbar, matching the List view's bulk action. Clicking it opens
 * Media › Bulk Optimize prefilled with the selected supported images.
 */
import { __ } from '@wordpress/i18n';

/**
 * Supported, non-trashed attachment IDs from a Backbone selection collection.
 * Prefers the server-computed `openOptimizerSupported` flag when present (so
 * protected originals-folder attachments and filtered MIME types match
 * `Support::is_supported()`), falling back strictly to `supportedMimes`.
 *
 * @param {Object|null} selection      wp.media selection collection.
 * @param {string[]}    supportedMimes Allowed MIME types (empty allows none).
 * @return {number[]} Unique attachment IDs.
 */
export function selectedSupportedIds( selection, supportedMimes ) {
	if ( ! selection?.length ) {
		return [];
	}
	const allowed = new Set( supportedMimes ?? [] );
	const ids = [];
	selection.forEach( ( model ) => {
		const id = Number( model.get?.( 'id' ) );
		const status = model.get?.( 'status' ) ?? '';
		if ( id <= 0 || status === 'trash' ) {
			return;
		}
		const flag = model.get?.( 'openOptimizerSupported' );
		const supported =
			typeof flag === 'boolean'
				? flag
				: allowed.has( model.get?.( 'mime' ) ?? '' );
		if ( supported ) {
			ids.push( id );
		}
	} );
	return [ ...new Set( ids ) ];
}

/**
 * Builds the Bulk Optimize URL with the selected attachment IDs.
 *
 * @param {string}   bulkUrl Base Bulk Optimize URL.
 * @param {number[]} ids     Selected attachment IDs.
 * @return {string} URL with `ids` query parameter.
 */
export function bulkSelectionUrl( bulkUrl, ids ) {
	const url = new URL( bulkUrl, globalThis.location?.origin );
	url.searchParams.set( 'ids', ids.join( ',' ) );
	return url.toString();
}

/**
 * Hooks the Media Library Grid frame (`wp-media-grid-ready`) and registers an
 * "Optimize" button beside "Delete permanently" in Bulk Select mode.
 *
 * @param {Object} [config] `window.openOptimizerMedia` configuration.
 */
export function attachGridBulk( config ) {
	if ( ! config?.bulkUrl ) {
		return;
	}
	const $ = window.jQuery;
	if ( ! $ ) {
		return;
	}

	const mountButton = ( frame ) => {
		const Button = window.wp?.media?.view?.Button;
		const toolbar = frame?.content?.get?.()?.toolbar;
		if (
			! Button ||
			! toolbar?.get?.( 'selectModeToggleButton' ) ||
			toolbar.get( 'openOptimizerBulkButton' )
		) {
			return;
		}

		const OptimizeSelectedButton = Button.extend( {
			initialize() {
				Button.prototype.initialize.apply( this, arguments );
				this.listenTo( this.controller, 'selection:toggle', this.sync );
				this.listenTo(
					this.controller,
					'select:activate select:deactivate',
					this.render
				);
				const selection = this.controller.state()?.get( 'selection' );
				if ( selection ) {
					this.listenTo( selection, 'add remove reset', this.sync );
				}
			},

			selectedIds() {
				return selectedSupportedIds(
					this.controller.state()?.get( 'selection' ),
					config.supportedMimes
				);
			},

			sync() {
				this.model.set( 'disabled', this.selectedIds().length === 0 );
			},

			render() {
				const selecting = this.controller.isModeActive( 'select' );
				// Set size and disabled silently before Button.render() so we
				// don't recurse and so our visibility class isn't overwritten.
				this.model.set(
					{
						size: '',
						disabled:
							! selecting || this.selectedIds().length === 0,
					},
					{ silent: true }
				);
				Button.prototype.render.apply( this, arguments );
				this.$el.addClass( 'open-optimizer-grid-bulk' );
				this.$el.toggleClass( 'hidden', ! selecting );
				return this;
			},

			click() {
				const ids = this.selectedIds();
				if ( ! ids.length ) {
					return;
				}
				window.location.assign(
					bulkSelectionUrl( config.bulkUrl, ids )
				);
			},
		} );

		toolbar.set(
			'openOptimizerBulkButton',
			new OptimizeSelectedButton( {
				text: __( 'Optimize', 'open-image-optimizer' ),
				disabled: true,
				controller: frame,
				priority: -72,
			} ).render()
		);
	};

	const grid = $( '#wp-media-grid' );
	if ( ! grid.length ) {
		return;
	}
	grid.on( 'wp-media-grid-ready', ( event, frame ) => mountButton( frame ) );
	if ( window.wp?.media?.frame ) {
		mountButton( window.wp.media.frame );
	}
}
