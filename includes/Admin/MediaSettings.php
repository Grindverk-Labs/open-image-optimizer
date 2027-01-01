<?php
/**
 * Settings › Media: a row under Image sizes.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Explains, next to the image size fields, that WordPress doesn't create
 * new sizes for existing images, and links to Bulk Optimize, which can, and
 * to the plugin's settings. Shown to users who can
 * open the Bulk page.
 */
final class MediaSettings {

	/**
	 * Hooks the row.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add_field' ) );
	}

	/**
	 * Adds the row to the section that holds the image size fields.
	 */
	public static function add_field(): void {
		if ( ! BulkPage::allowed() ) {
			return;
		}
		add_settings_field(
			'open-optimizer-image-sizes',
			__( 'Image optimization', 'open-image-optimizer' ),
			array( self::class, 'render' ),
			'media',
			'default',
			array( 'class' => 'open-optimizer-image-sizes' )
		);
	}

	/**
	 * The row's text.
	 */
	public static function render(): void {
		$bulk     = sprintf( '<a href="%s">%s</a>', esc_url( BulkPage::url() ), esc_html__( 'Bulk Optimize', 'open-image-optimizer' ) );
		$settings = sprintf( '<a href="%s">%s</a>', esc_url( Setup::url() ), esc_html__( 'Settings › Image Optimizer', 'open-image-optimizer' ) );
		echo '<p>' . esc_html__( 'WordPress doesn’t create image sizes for existing images when a new size is added, for example by a new theme or plugin. Changing the dimensions of a size above applies only to new uploads.', 'open-image-optimizer' ) . '</p>';
		echo '<p>' . sprintf(
			/* translators: 1: "Bulk Optimize" link, 2: "Settings › Image Optimizer" link. */
			esc_html__( 'To generate the missing sizes and optimize them, run %1$s with “Generate missing image sizes first”. Optimization settings are in %2$s.', 'open-image-optimizer' ),
			$bulk, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			$settings // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		) . '</p>';
	}
}
