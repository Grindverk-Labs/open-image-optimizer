<?php
/**
 * Setup screen shown after activation.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the setup page, the post-activation redirect, and the reminder
 * notice. No automatic optimization happens until setup is confirmed.
 */
final class Setup {

	public const PAGE = 'open-optimizer-setup';

	/**
	 * Query arg on the page after the first confirmation.
	 */
	public const CONFIRMED_ARG = 'open-optimizer-confirmed';

	/**
	 * Hooks admin screens.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_init', array( self::class, 'maybe_redirect' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_filter( 'removable_query_args', array( self::class, 'removable_query_args' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( OPEN_OPTIMIZER_FILE ), array( self::class, 'action_links' ) );
	}

	/**
	 * Puts a Settings link first in the plugin's row on the Plugins screen,
	 * for users who can open the page.
	 *
	 * @param array<string, string> $actions Action links, by name.
	 * @return array<string, string> Action links.
	 */
	public static function action_links( array $actions ): array {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return $actions;
		}
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( self::url() ),
			esc_html__( 'Settings', 'open-optimizer' )
		);
		return array( 'settings' => $settings ) + $actions;
	}

	/**
	 * Adds the page under Settings.
	 */
	public static function add_page(): void {
		$hook = add_options_page(
			__( 'Open Image Optimizer Settings', 'open-optimizer' ),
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
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	/**
	 * The settings page's URL.
	 */
	public static function url(): string {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/**
	 * Reminds administrators that automatic optimization and bulk runs are
	 * waiting on setup, and confirms it on the settings page after the first
	 * confirmation. Later saves get core's "Settings saved." (options-head.php,
	 * from `updated`).
	 */
	public static function notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$screen  = get_current_screen();
		$on_page = $screen && 'settings_page_' . self::PAGE === $screen->id;
		if ( Settings::is_setup_complete() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a message to show.
			if ( $on_page && isset( $_GET[ self::CONFIRMED_ARG ] ) ) {
				wp_admin_notice(
					sprintf(
						'%s <a href="%s">%s</a>',
						esc_html__( 'Settings confirmed. New uploads will be optimized as configured.', 'open-optimizer' ),
						esc_url( admin_url( 'upload.php' ) ),
						esc_html__( 'Go to the Media Library', 'open-optimizer' )
					),
					array(
						'type'        => 'success',
						'dismissible' => true,
					)
				);
			}
			return;
		}
		if ( $on_page ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'Open Image Optimizer will not optimize new uploads or start a bulk optimization until its settings are confirmed.', 'open-optimizer' ),
			esc_url( self::url() ),
			esc_html__( 'Review settings', 'open-optimizer' )
		);
	}

	/**
	 * Takes the confirmed arg out of the address bar once the page has loaded,
	 * as core does with `updated`, so a reload doesn't confirm again.
	 *
	 * @param string[] $args Query args core removes.
	 * @return string[]
	 */
	public static function removable_query_args( array $args ): array {
		$args[] = self::CONFIRMED_ARG;
		return $args;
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
					'settings'       => Settings::stored(),
					'defaults'       => array(
						'embedded'        => Settings::defaults()['metadata']['embedded'],
						'attachment_meta' => Settings::defaults()['metadata']['attachment_meta'],
					),
					'capabilities'   => self::capability_choices(),
					// Performance Lab's Modern Image Formats makes its own WebP files.
					'formatsBlocked' => Versions::blocked(),
					// Where to go after a save, like core's options.php redirect.
					'savedUrl'       => add_query_arg( 'updated', '1', self::url() ),
					'confirmedUrl'   => add_query_arg( self::CONFIRMED_ARG, '1', self::url() ),
					'toolsUrl'       => ToolsPage::url(),
				),
				JSON_HEX_TAG | JSON_HEX_AMP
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
