<?php
/**
 * Boot: needs WooCommerce; wires the modules.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin.
 */
final class Plugin {

	/**
	 * Start.
	 */
	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'mb_strtolower' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice_no_wc' ) );
			return;
		}
		Install::init();
		if ( ! Install::maybe_upgrade() ) {
			return; // Tables missing: the notice explains; nothing is tracked or queued until they exist.
		}
		Events\Queue::init();
		Events\Purchase::init();
		Events\Tracker::init();
		Events\Rest::init();
		Feed\Builder::init();
		Feed\Endpoint::init();
		Feed\Product_Fields::init();
		if ( is_admin() ) {
			Admin\Admin::init();
		}
		// We read consent through the WP Consent API.
		add_filter( 'wp_consent_api_registered_' . plugin_basename( CARTNORM_CP_FILE ), '__return_true' );
		/**
		 * Fires when Cartnorm Catalog & Pixel is loaded (add-ons hook in here).
		 */
		do_action( 'cartnorm_cp_loaded' );
	}

	/**
	 * WooCommerce missing (shown on the Plugins screen only).
	 */
	public static function notice_no_wc() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$text = class_exists( 'WooCommerce' )
			? __( 'Cartnorm Catalog & Pixel needs the PHP extension mbstring. Ask your host to enable it.', 'cartnorm-catalog-pixel' )
			: __( 'Cartnorm Catalog & Pixel needs WooCommerce to be installed and active.', 'cartnorm-catalog-pixel' );
		echo '<div class="notice notice-warning"><p>' . esc_html( $text ) . '</p></div>';
	}
}
