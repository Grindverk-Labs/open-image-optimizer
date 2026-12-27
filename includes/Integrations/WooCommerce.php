<?php
/**
 * Working with WooCommerce.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce builds its order emails wherever the order is placed, often in
 * a front-end request. An email can't load the JPEG or PNG when WebP fails,
 * so its images keep their own files.
 */
final class WooCommerce implements Integration {

	/**
	 * Hooks the plugin's own filter, last, so nothing turns WebP back on.
	 */
	public static function register(): void {
		add_filter( 'open_optimizer_deliver_versions', array( self::class, 'leave_out_emails' ), PHP_INT_MAX );
	}

	/**
	 * Sends no WebP versions inside an order email.
	 *
	 * @param mixed $deliver Whether to send the versions.
	 * @return mixed
	 */
	public static function leave_out_emails( $deliver ) {
		return doing_action( 'woocommerce_email_order_details' ) ? false : $deliver;
	}
}
