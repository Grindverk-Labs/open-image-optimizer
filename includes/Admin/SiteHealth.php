<?php
/**
 * Site Health checks.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Backup\BackupStore;

defined( 'ABSPATH' ) || exit;

/**
 * Reports whether backups can be downloaded over HTTP (S11).
 */
final class SiteHealth {

	public const TEST = 'open_optimizer_backups';

	/** Rule for servers that ignore .htaccess. */
	public const NGINX_RULE = "location ~ /open-optimizer-backups- {\n\tdeny all;\n}";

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
			'label' => __( 'Image optimizer backups are private', 'open-optimizer' ),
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
		$exposure = BackupStore::exposure();
		$result   = array(
			'label'       => __( 'Image optimizer backups are private', 'open-optimizer' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'open-optimizer' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Original images kept as backups cannot be downloaded from the web.', 'open-optimizer' ) . '</p>',
			'actions'     => '',
			'test'        => self::TEST,
		);

		if ( 'exposed' === $exposure['status'] ) {
			$result['status']         = 'critical';
			$result['badge']['color'] = 'red';
			$result['label']          = __( 'Image optimizer backups can be downloaded from the web', 'open-optimizer' );
			$result['description']    = self::exposed_description();
		} elseif ( 'unknown' === $exposure['status'] ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Could not check whether image optimizer backups are private', 'open-optimizer' );
			$result['description'] = '<p>' . esc_html__( 'The site could not request a test file from its own backup directory. Make sure the directory is not reachable from the web.', 'open-optimizer' ) . '</p>';
		}
		return $result;
	}

	/**
	 * Explains how to protect an exposed backup directory.
	 */
	public static function exposed_description(): string {
		return '<p>' . esc_html__( 'This server ignores the .htaccess and web.config files that protect the backup directory (nginx does). Anyone who knows a backup\'s address can download the original image, including any location data it contains.', 'open-optimizer' ) . '</p>'
			. '<p>' . esc_html__( 'Add this rule to the site\'s nginx configuration:', 'open-optimizer' ) . '</p>'
			. '<pre><code>' . esc_html( self::NGINX_RULE ) . '</code></pre>'
			. '<p>' . sprintf(
				/* translators: %s: PHP constant name. */
				esc_html__( 'Or move backups outside the web root by defining %s in wp-config.php.', 'open-optimizer' ),
				'<code>OPEN_OPTIMIZER_BACKUP_DIR</code>'
			) . '</p>';
	}
}
