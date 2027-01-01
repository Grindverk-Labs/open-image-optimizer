<?php
/**
 * Working with LiteSpeed Cache.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Integrations;

use OpenOptimizer\Media\RescaleGuard;

defined( 'ABSPATH' ) || exit;

/**
 * LiteSpeed Cache's "Auto Rescale Original Images" (`media-auto_rescale_ori`)
 * filters every `wp_update_attachment_metadata` call: for an image with a
 * `-scaled` file it moves that file over the original and drops
 * `original_image`, so any metadata save loses the full-size original.
 *
 * Before 7.9.4 it built both paths in the current month's folder: for an
 * image uploaded in an earlier month the metadata pointed to the wrong
 * folder, and when the current month had files with the same names, another
 * image's `-scaled` file replaced that image's original and this image was
 * pointed at it.
 *
 * The filter is meant for new uploads, which it has already handled by the
 * time this plugin saves metadata, so it is left out of those saves
 * (RescaleGuard). Hooked when the plugin file loads: uninstalling can put
 * originals back, which saves metadata too.
 */
final class LiteSpeedCache implements Integration {

	public const RESCALE_TEST = 'open_optimizer_rescale';

	/** Class and method of LiteSpeed's filter, which it adds only while the option is on. */
	private const RESCALE_FILTER = array( 'LiteSpeed\Media', 'rescale_ori' );

	/**
	 * Hooks the plugin's list of filters to leave out, and Site Health.
	 */
	public static function register(): void {
		add_filter( 'open_optimizer_rescale_filters', array( self::class, 'leave_out_rescale' ) );
		add_filter( 'site_status_tests', array( self::class, 'add_test' ) );
	}

	/**
	 * Names LiteSpeed's filter to RescaleGuard.
	 *
	 * @param mixed $filters Class and method of each filter.
	 * @return mixed
	 */
	public static function leave_out_rescale( $filters ) {
		if ( is_array( $filters ) ) {
			$filters[] = self::RESCALE_FILTER;
		}
		return $filters;
	}

	/**
	 * Adds the Site Health warning while the option is on.
	 *
	 * @param array<string, mixed> $tests Tests.
	 * @return array<string, mixed>
	 */
	public static function add_test( array $tests ): array {
		if ( RescaleGuard::hooked( array( self::RESCALE_FILTER ) ) ) {
			$tests['direct'][ self::RESCALE_TEST ] = array(
				'label' => __( 'Another plugin replaces original images when image data is saved', 'open-image-optimizer' ),
				'test'  => array( self::class, 'run_test' ),
			);
		}
		return $tests;
	}

	/**
	 * Warns about "Auto Rescale Original Images".
	 *
	 * @return array<string, mixed> Site Health result.
	 */
	public static function run_test(): array {
		return array(
			'label'       => __( 'Another plugin replaces original images when image data is saved', 'open-image-optimizer' ),
			'status'      => 'recommended',
			'badge'       => array(
				'label' => __( 'Media', 'open-image-optimizer' ),
				'color' => 'orange',
			),
			'description' => '<p>' . esc_html__( 'LiteSpeed Cache\'s "Auto Rescale Original Images" replaces an image\'s original with its scaled version whenever the image\'s data is saved, not only on upload. The full-size original is lost. Before LiteSpeed Cache 7.9.4, an image from an earlier month could also end up pointing to the wrong file, and another image with the same file name could lose its original.', 'open-image-optimizer' ) . '</p>'
				. '<p>' . esc_html__( 'The image optimizer keeps this option out of its own changes, but editing an image or another plugin\'s changes still trigger it. Turn it off under LiteSpeed Cache › Page Optimization › Media Settings.', 'open-image-optimizer' ) . '</p>',
			'actions'     => '',
			'test'        => self::RESCALE_TEST,
		);
	}
}
