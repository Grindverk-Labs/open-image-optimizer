<?php
/**
 * Setup screen shown after activation.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the setup page, the post-activation redirect, and the reminder
 * notice. No automatic optimization happens until setup is confirmed.
 */
final class Setup {

	public const PAGE = 'open-optimizer-setup';

	/**
	 * Hooks admin screens.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_init', array( self::class, 'maybe_redirect' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_notices', array( self::class, 'legacy_constant_notice' ) );
	}

	/**
	 * Adds the page under Settings.
	 */
	public static function add_page(): void {
		$hook = add_options_page(
			__( 'Open Image Optimizer Setup', 'open-optimizer' ),
			__( 'Image Optimizer', 'open-optimizer' ),
			Capabilities::MANAGE,
			self::PAGE,
			array( self::class, 'render' )
		);
		if ( $hook ) {
			add_action( "load-{$hook}", array( self::class, 'enqueue' ) );
		}
	}

	/**
	 * Sends the activating user to the setup screen once.
	 */
	public static function maybe_redirect(): void {
		$user_id = (int) get_option( Installer::REDIRECT_OPTION, 0 );
		if ( ! $user_id || get_current_user_id() !== $user_id ) {
			return;
		}
		delete_option( Installer::REDIRECT_OPTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check for bulk activation.
		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) || Settings::is_setup_complete() ) {
			return;
		}
		if ( current_user_can( Capabilities::MANAGE ) ) {
			wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
			exit;
		}
	}

	/**
	 * Reminds administrators that automatic optimization is waiting on setup.
	 */
	public static function notice(): void {
		if ( Settings::is_setup_complete() || ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && 'settings_page_' . self::PAGE === $screen->id ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'Open Image Optimizer will not optimize anything until its settings are confirmed.', 'open-optimizer' ),
			esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ),
			esc_html__( 'Review settings', 'open-optimizer' )
		);
	}

	/**
	 * Asks administrators to rename the old constant, which works until 1.0.
	 */
	public static function legacy_constant_notice(): void {
		if ( ! OriginalStore::uses_legacy_constant() || ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			sprintf(
				/* translators: 1: old PHP constant name, 2: new PHP constant name. */
				esc_html__( 'Open Image Optimizer: rename %1$s in wp-config.php to %2$s. The old name works until version 1.0.', 'open-optimizer' ),
				'<code>' . esc_html( OriginalStore::LEGACY_CONSTANT ) . '</code>',
				'<code>OPEN_OPTIMIZER_ORIGINALS_DIR</code>'
			)
		);
	}

	/**
	 * Enqueues the setup app.
	 */
	public static function enqueue(): void {
		$handle = Assets::enqueue( 'setup' );
		wp_add_inline_script(
			$handle,
			'window.openOptimizerSetup = ' . wp_json_encode(
				array(
					'settings'     => Settings::stored(),
					'defaults'     => array(
						'embedded'        => Settings::defaults()['metadata']['embedded'],
						'attachment_meta' => Settings::defaults()['metadata']['attachment_meta'],
					),
					'capabilities' => self::capability_choices(),
					'mediaUrl'     => admin_url( 'upload.php' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Native capabilities offered for the plugin's capabilities, with who has
	 * them by default.
	 *
	 * @return array<int, array{value: string, label: string}>
	 */
	private static function capability_choices(): array {
		$choices = array(
			/* translators: %s: capability name. */
			'manage_options'    => __( '%s (administrators)', 'open-optimizer' ),
			/* translators: %s: capability name. */
			'edit_others_posts' => __( '%s (editors and administrators)', 'open-optimizer' ),
			/* translators: %s: capability name. */
			'publish_posts'     => __( '%s (authors, editors and administrators)', 'open-optimizer' ),
			/* translators: %s: capability name. */
			'upload_files'      => __( '%s (authors, editors and administrators)', 'open-optimizer' ),
			/* translators: %s: capability name. */
			'edit_posts'        => __( '%s (contributors and above)', 'open-optimizer' ),
		);
		$list    = array();
		foreach ( $choices as $cap => $label ) {
			$list[] = array(
				'value' => $cap,
				'label' => sprintf( $label, $cap ),
			);
		}
		return $list;
	}

	/**
	 * Page container; the React app mounts into it.
	 */
	public static function render(): void {
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1><div id="open-optimizer-setup"></div></div>';
	}
}
