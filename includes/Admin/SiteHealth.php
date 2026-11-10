<?php
/**
 * Site Health checks.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Originals\OriginalStore;

defined( 'ABSPATH' ) || exit;

/**
 * Reports whether original copies can be downloaded over HTTP (S11).
 */
final class SiteHealth {

	public const TEST = 'open_optimizer_originals';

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
	 * Explains how to protect an exposed originals folder.
	 */
	public static function exposed_description(): string {
		return '<p>' . esc_html__( 'This server ignores the .htaccess and web.config files that protect the folder of original copies (nginx does). Anyone who knows a copy\'s address can download the original image, including any location data it contains.', 'open-optimizer' ) . '</p>'
			. '<p>' . esc_html__( 'Add this rule to the site\'s nginx configuration:', 'open-optimizer' ) . '</p>'
			. '<pre><code>' . esc_html( OriginalStore::nginx_rule() ) . '</code></pre>'
			. '<p>' . sprintf(
				/* translators: %s: PHP constant name. */
				esc_html__( 'Or move the original copies outside the web root by defining %s in wp-config.php.', 'open-optimizer' ),
				'<code>OPEN_OPTIMIZER_ORIGINALS_DIR</code>'
			) . '</p>';
	}
}
