<?php
/**
 * Uninstall: removes settings, the event log and feed files — only when the shop chose that in Tools.
 * Order notes about sent purchases and per-product catalog choices stay with the orders and products.
 *
 * @package Cartnorm\CatalogPixel
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Clean one site.
 */
function cartnorm_cp_uninstall_site() {
	global $wpdb;
	$settings = get_option( 'cartnorm_cp_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['remove_data'] ) || 'yes' !== $settings['remove_data'] ) {
		return;
	}
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'cartnorm-catalog-pixel' );
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing our own data on uninstall.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'cartnorm_cp_queue' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'cartnorm_cp_' ) . '%' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE meta_key = %s", 'cartnorm_cp_gpc' ) );
	// phpcs:enable
	$up  = wp_upload_dir( null, false );
	$dir = trailingslashit( $up['basedir'] ) . 'cartnorm-catalog-pixel';
	if ( is_dir( $dir ) ) {
		foreach ( (array) scandir( $dir ) as $f ) {
			if ( '.' !== $f && '..' !== $f && is_file( $dir . '/' . $f ) ) {
				wp_delete_file( $dir . '/' . $f );
			}
		}
		if ( 2 === count( (array) scandir( $dir ) ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own, now empty folder.
			rmdir( $dir );
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $cartnorm_cp_blog ) {
		switch_to_blog( $cartnorm_cp_blog );
		cartnorm_cp_uninstall_site();
		restore_current_blog();
	}
} else {
	cartnorm_cp_uninstall_site();
}
