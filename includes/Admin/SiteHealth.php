<?php
/**
 * Site Health checks.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Media\RescaleGuard;
use OpenOptimizer\Originals\OriginalStore;

defined( 'ABSPATH' ) || exit;

/**
 * Reports whether original copies can be downloaded over HTTP (S11),
 * copies left in the default folder after the folder was changed, and
 * LiteSpeed Cache's "Auto Rescale Original Images" while it is on.
 */
final class SiteHealth {

	public const TEST = 'open_optimizer_originals';

	public const RESCALE_TEST = 'open_optimizer_rescale';

	public const LEFTOVER_TEST = 'open_optimizer_leftover_originals';

	/**
	 * Registers the test.
	 */
	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'add_test' ) );
	}

	/**
	 * Filter callback for site_status_tests.
	 *
	 * @param array<string, mixed> $tests Tests.
	 * @return array<string, mixed>
	 */
	public static function add_test( array $tests ): array {
		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'The image optimizer\'s original copies are private', 'open-optimizer' ),
			'test'  => array( self::class, 'run' ),
		);
		if ( '' !== OriginalStore::leftover_dir() ) {
			$tests['direct'][ self::LEFTOVER_TEST ] = array(
				'label' => __( 'Some of the image optimizer\'s original copies are in a folder it no longer uses', 'open-optimizer' ),
				'test'  => array( self::class, 'run_leftover' ),
			);
		}
		if ( RescaleGuard::active() ) {
			$tests['direct'][ self::RESCALE_TEST ] = array(
				'label' => __( 'Another plugin replaces original images when image data is saved', 'open-optimizer' ),
				'test'  => array( self::class, 'run_rescale' ),
			);
		}
		return $tests;
	}

	/**
	 * Runs the test.
	 *
	 * @return array<string, mixed> Site Health result.
	 */
	public static function run(): array {
		$exposure = OriginalStore::exposure();
		$result   = array(
			'label'       => __( 'The image optimizer\'s original copies are private', 'open-optimizer' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'open-optimizer' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Copies of original images kept by the optimizer can\'t be downloaded from the web.', 'open-optimizer' ) . '</p>',
			'actions'     => '',
			'test'        => self::TEST,
		);

		if ( 'exposed' === $exposure['status'] ) {
			$result['status']         = 'critical';
			$result['badge']['color'] = 'red';
			$result['label']          = __( 'The image optimizer\'s original copies can be downloaded from the web', 'open-optimizer' );
			$result['description']    = self::exposed_description();
		} elseif ( 'unknown' === $exposure['status'] ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Could not check whether the image optimizer\'s original copies are private', 'open-optimizer' );
			$result['description'] = '<p>' . esc_html__( 'The site could not request a test file from the folder of original copies. Make sure that folder isn\'t reachable from the web.', 'open-optimizer' ) . '</p>';
		}
		return $result;
	}

	/**
	 * Copies made before the folder was changed. Only registered while the
	 * default folder still holds some.
	 *
	 * @return array<string, mixed> Site Health result.
	 */
	public static function run_leftover(): array {
		return array(
			'label'       => __( 'Some of the image optimizer\'s original copies are in a folder it no longer uses', 'open-optimizer' ),
			'status'      => 'recommended',
			'badge'       => array(
				'label' => __( 'Media', 'open-optimizer' ),
				'color' => 'orange',
			),
			'description' => '<p>' . self::leftover_text() . '</p>',
			'actions'     => '',
			'test'        => self::LEFTOVER_TEST,
		);
	}

	/**
	 * Where the copies made before the folder was changed are, and where
	 * they go.
	 */
	private static function leftover_text(): string {
		return sprintf(
			/* translators: 1: old folder path, 2: current folder path. */
			esc_html__( 'Original copies made before the folder was changed are still in %1$s, where they are no longer found: those images can\'t be restored. Move everything in it to %2$s.', 'open-optimizer' ),
			'<code>' . esc_html( OriginalStore::leftover_dir() ) . '</code>',
			'<code>' . esc_html( OriginalStore::display_dir() ) . '</code>'
		);
	}

	/**
	 * Warns about LiteSpeed Cache's "Auto Rescale Original Images". Only
	 * registered while it is on.
	 *
	 * @return array<string, mixed> Site Health result.
	 */
	public static function run_rescale(): array {
		return array(
			'label'       => __( 'Another plugin replaces original images when image data is saved', 'open-optimizer' ),
			'status'      => 'recommended',
			'badge'       => array(
				'label' => __( 'Media', 'open-optimizer' ),
				'color' => 'orange',
			),
			'description' => '<p>' . esc_html__( 'LiteSpeed Cache\'s "Auto Rescale Original Images" replaces an image\'s original with its scaled version whenever the image\'s data is saved, not only on upload. For an image uploaded in an earlier month it uses the current month\'s folder, so the image can end up pointing to the wrong file, and another image with the same file name can lose its original.', 'open-optimizer' ) . '</p>'
				. '<p>' . esc_html__( 'The image optimizer keeps this option out of its own changes, but editing an image or another plugin\'s changes still trigger it. Turn it off under LiteSpeed Cache › Page Optimization › Media Settings.', 'open-optimizer' ) . '</p>',
			'actions'     => '',
			'test'        => self::RESCALE_TEST,
		);
	}

	/**
	 * Explains how to protect an exposed originals folder.
	 */
	public static function exposed_description(): string {
		return '<p>' . esc_html__( 'This server ignores the .htaccess and web.config files that protect the folder of original copies (nginx does). Anyone who knows a copy\'s address can download the original image, including any location data it contains.', 'open-optimizer' ) . '</p>'
			. '<p>' . esc_html__( 'Add this rule to the site\'s nginx configuration:', 'open-optimizer' ) . '</p>'
			. '<pre><code>' . esc_html( OriginalStore::nginx_rule() ) . '</code></pre>'
			. '<p>' . self::move_text() . '</p>';
	}

	/**
	 * How to keep the copies outside the web root: changing the folder
	 * alone leaves them behind, where they are no longer found. A filter
	 * overrides the constant, so then the filter has to change.
	 */
	private static function move_text(): string {
		$from = '<code>' . esc_html( OriginalStore::display_dir() ) . '</code>';
		if ( 'filter' === OriginalStore::location() ) {
			return sprintf(
				/* translators: 1: folder path, 2: filter name. */
				esc_html__( 'Or keep them outside the web root: move everything in %1$s to a folder outside it, then change the %2$s filter to return that folder. Copies left in the old folder are no longer found.', 'open-optimizer' ),
				$from,
				'<code>open_optimizer_originals_dir</code>'
			);
		}
		$name = '<code>OPEN_OPTIMIZER_ORIGINALS_DIR</code>';
		$sub  = OriginalStore::site_subfolder();
		if ( '' === $sub ) {
			return sprintf(
				/* translators: 1: folder path, 2: PHP constant name. */
				esc_html__( 'Or keep them outside the web root: move everything in %1$s to a folder outside it, then set %2$s in wp-config.php to that folder. Copies left in the old folder are no longer found.', 'open-optimizer' ),
				$from,
				$name
			);
		}
		return sprintf(
			/* translators: 1: folder path, 2: subfolder name, 3: PHP constant name. */
			esc_html__( 'Or keep them outside the web root: move everything in %1$s to a folder named %2$s inside a folder outside it, then set %3$s in wp-config.php to that outer folder (each site of the network has its own subfolder there). Copies left in the old folder are no longer found.', 'open-optimizer' ),
			$from,
			'<code>' . esc_html( $sub ) . '</code>',
			$name
		);
	}
}
