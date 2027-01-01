<?php
/**
 * Media Library integration.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Install\Migrations;
use OpenOptimizer\Media\PanelStatus;
use OpenOptimizer\Media\Support;
use OpenOptimizer\Queue\JobService;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the optimization panel in three places: an "Optimization"
 * column in the list view, the Attachment details modal, and a meta box on
 * the attachment edit screen. Each is a container the `media` bundle mounts
 * the same React panel into. Unsupported files get no container.
 */
final class MediaIntegration {

	public const COLUMN = 'open_optimizer';

	private const NOTICE_KEY = 'open_optimizer_cache_notice_';

	/**
	 * Hooks admin screens.
	 */
	public static function register(): void {
		add_filter( 'manage_media_columns', array( self::class, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( self::class, 'render_column' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( self::class, 'add_modal_field' ), 10, 2 );
		add_filter( 'wp_prepare_attachment_for_js', array( self::class, 'add_grid_support_flag' ), 10, 2 );
		add_action( 'add_meta_boxes_attachment', array( self::class, 'add_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'maybe_enqueue' ) );
		add_action( 'wp_enqueue_media', array( self::class, 'enqueue' ) );
		add_action( 'admin_notices', array( self::class, 'cache_notice' ) );
	}

	/**
	 * Adds the list-table column.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function add_column( array $columns ): array {
		if ( current_user_can( Capabilities::OPTIMIZE ) ) {
			$columns[ self::COLUMN ] = __( 'Optimization', 'open-image-optimizer' );
		}
		return $columns;
	}

	/**
	 * Renders a list-table cell.
	 *
	 * @param string $column        Column name.
	 * @param int    $attachment_id Attachment ID.
	 */
	public static function render_column( string $column, int $attachment_id ): void {
		if ( self::COLUMN === $column ) {
			echo self::container( $attachment_id, 'column' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in container().
		}
	}

	/**
	 * Adds the panel to the Attachment details modal. The edit screen has
	 * the meta box instead.
	 *
	 * @param array<string, mixed> $fields Form fields.
	 * @param \WP_Post             $post   Attachment.
	 * @return array<string, mixed>
	 */
	public static function add_modal_field( array $fields, $post ): array {
		global $pagenow;
		if ( 'post.php' === $pagenow ) {
			return $fields;
		}
		$html = self::container( $post->ID, 'modal' );
		if ( '' !== $html ) {
			$fields['open_optimizer'] = array(
				'label' => __( 'Optimization', 'open-image-optimizer' ),
				'input' => 'html',
				'html'  => $html,
			);
		}
		return $fields;
	}

	/**
	 * Adds server-validated eligibility to attachment JS payloads for managers
	 * so the Grid Bulk Select "Optimize" button matches Support::is_supported()
	 * (including rejecting attachments stored in the originals folder).
	 *
	 * @param array<string, mixed> $response   Attachment JS data.
	 * @param \WP_Post             $attachment Attachment post.
	 * @return array<string, mixed>
	 */
	public static function add_grid_support_flag( array $response, \WP_Post $attachment ): array {
		if ( BulkPage::allowed() ) {
			$response['openOptimizerSupported'] = Support::is_supported( $attachment->ID );
		}
		return $response;
	}

	/**
	 * Adds the edit-screen meta box.
	 *
	 * @param \WP_Post $post Attachment.
	 */
	public static function add_meta_box( $post ): void {
		if ( ! Support::is_supported( $post->ID ) || ! current_user_can( Capabilities::OPTIMIZE, $post->ID ) ) {
			return;
		}
		add_meta_box(
			'open-optimizer',
			__( 'Optimization', 'open-image-optimizer' ),
			static function ( $post ): void {
				echo self::container( $post->ID, 'metabox' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in container().
			},
			'attachment',
			'side'
		);
	}

	/**
	 * The panel container, or '' when the user can't optimize this item or it
	 * isn't supported.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $context       column, modal or metabox.
	 */
	public static function container( int $attachment_id, string $context ): string {
		if ( ! Support::is_supported( $attachment_id ) || ! current_user_can( Capabilities::OPTIMIZE, $attachment_id ) ) {
			return '';
		}
		// While an update is pending the panel asks, and the REST gate answers
		// why it can't: the status reads the image's record.
		$status = 'modal' === $context || Migrations::paused() ? null : PanelStatus::for_attachment( $attachment_id );
		return sprintf(
			'<div class="open-optimizer-panel" data-attachment-id="%d" data-context="%s"%s><span class="spinner is-active" style="float:none;margin:0"></span></div>',
			$attachment_id,
			esc_attr( $context ),
			$status ? ' data-status="' . esc_attr( (string) wp_json_encode( $status ) ) . '"' : ''
		);
	}

	/**
	 * Enqueues on the Media Library list and the attachment edit screen. Grid
	 * view and every media modal are covered by wp_enqueue_media.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function maybe_enqueue( string $hook ): void {
		$screen = get_current_screen();
		if ( 'upload.php' === $hook || ( $screen && 'attachment' === $screen->id ) ) {
			self::enqueue();
		}
	}

	/**
	 * Enqueues the media bundle once.
	 */
	public static function enqueue(): void {
		if ( ! current_user_can( Capabilities::OPTIMIZE ) || wp_script_is( 'open-optimizer-media' ) ) {
			return;
		}
		$handle = Assets::enqueue( 'media' );
		wp_enqueue_script( 'wp-a11y' );
		$config = Assets::worker_config() + array(
			'logsUrl' => LogsPage::url(),
			'limits'  => Assets::limits(),
			// The qualities "Compare with original" starts from.
			'quality' => JobService::worker_options()['quality'],
		);
		if ( BulkPage::allowed() ) {
			$config['bulkUrl']        = BulkPage::url();
			$config['supportedMimes'] = Support::mime_types();
		}
		wp_add_inline_script( $handle, 'window.openOptimizerMedia = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Remembers to show the cache notice on the user's next admin page.
	 */
	public static function remember_cache_notice(): void {
		$user = get_current_user_id();
		if ( $user ) {
			set_transient( self::NOTICE_KEY . $user, 1, DAY_IN_SECONDS );
		}
	}

	/**
	 * Shows the cache notice once after files were replaced at the same URLs.
	 * Block editor screens hide notices, so there it waits for the next page.
	 */
	public static function cache_notice(): void {
		$screen = get_current_screen();
		if ( $screen && $screen->is_block_editor() ) {
			return;
		}
		$key = self::NOTICE_KEY . get_current_user_id();
		if ( ! get_transient( $key ) ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-info is-dismissible open-optimizer-cache-notice"><p>%s</p></div>',
			esc_html__( 'Optimized files keep their URLs. If this site uses a page cache or CDN, purge it to serve the smaller files.', 'open-image-optimizer' )
		);
	}
}
