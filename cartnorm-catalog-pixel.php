<?php
/**
 * Plugin Name:       Cartnorm Catalog & Pixel
 * Plugin URI:        https://cartnorm.com/catalog-pixel/
 * Description:       Product catalog feed, Pixel and Conversions API for Meta ads on WooCommerce: Purchase sent once per paid order, consent-first for the EU, a feed that does not slow down your shop.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Cartnorm
 * Author URI:        https://cartnorm.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cartnorm-catalog-pixel
 * WC requires at least: 9.0
 * WC tested up to:   11.2
 *
 * @package Cartnorm\CatalogPixel
 */

defined( 'ABSPATH' ) || exit;

define( 'CARTNORM_CP_VERSION', '1.0.0' );
define( 'CARTNORM_CP_DB_VERSION', 2 );
define( 'CARTNORM_CP_FILE', __FILE__ );
define( 'CARTNORM_CP_DIR', plugin_dir_path( __FILE__ ) );
define( 'CARTNORM_CP_URL', plugin_dir_url( __FILE__ ) );

require_once CARTNORM_CP_DIR . 'includes/class-autoloader.php';
\Cartnorm\CatalogPixel\Autoloader::register();

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CARTNORM_CP_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CARTNORM_CP_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( '\Cartnorm\CatalogPixel\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\Cartnorm\CatalogPixel\Install', 'deactivate' ) );

add_action( 'plugins_loaded', array( '\Cartnorm\CatalogPixel\Plugin', 'boot' ), 20 );
