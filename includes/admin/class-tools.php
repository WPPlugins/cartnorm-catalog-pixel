<?php
/**
 * Tools: import settings from the official Meta plugin, check the shop's home page for other Pixels, send a
 * test event, support report.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Admin;

use Cartnorm\CatalogPixel\Consent\Consent;
use Cartnorm\CatalogPixel\Events\Graph;
use Cartnorm\CatalogPixel\Events\Queue;
use Cartnorm\CatalogPixel\Events\Server;
use Cartnorm\CatalogPixel\Events\User_Data;
use Cartnorm\CatalogPixel\Feed\Builder;
use Cartnorm\CatalogPixel\Install;
use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Tools.
 */
final class Tools {

	/**
	 * Settings found from the official Meta plugin.
	 *
	 * @return array { pixel_id, gpc, version, legacy_ids (bool), found (bool) }
	 */
	public static function official() {
		$pixel = (string) get_option( 'wc_facebook_pixel_id', '' );
		if ( '' === $pixel ) {
			$cfg   = get_option( 'facebook_config' );
			$pixel = is_array( $cfg ) && ! empty( $cfg['pixel_id'] ) ? (string) $cfg['pixel_id'] : '';
		}
		$version = (string) get_option( 'wc_facebook_for_woocommerce_version', '' );
		if ( '' === $version && defined( 'WC_FACEBOOKCOMMERCE_VERSION' ) ) {
			$version = (string) constant( 'WC_FACEBOOKCOMMERCE_VERSION' );
		}
		return array(
			'pixel_id'   => preg_replace( '/\D/', '', $pixel ),
			'gpc'        => preg_replace( '/\D/', '', (string) get_option( 'wc_facebook_google_product_category_id', '' ) ),
			'version'    => $version,
			'legacy_ids' => '' !== $version && version_compare( $version, '3.5.17', '<' ),
			'found'      => '' !== $pixel || '' !== $version,
		);
	}

	/**
	 * Import from the official plugin.
	 *
	 * @return array Imported keys.
	 */
	public static function migrate() {
		$o   = self::official();
		$set = array();
		if ( '' !== $o['pixel_id'] && '' === (string) Settings::get( 'pixel_id' ) ) {
			$set['pixel_id'] = $o['pixel_id'];
		}
		if ( '' !== $o['gpc'] && '' === (string) Settings::get( 'default_gpc' ) ) {
			$set['default_gpc'] = $o['gpc'];
		}
		if ( $o['legacy_ids'] ) {
			$set['id_format'] = 'legacy';
		}
		if ( $set ) {
			Settings::update( $set );
		}
		return array_keys( $set );
	}

	/**
	 * Look for other Pixels in the home page HTML (ours loads from a script file, so any Pixel code in the
	 * HTML comes from somewhere else).
	 *
	 * @return array { ok (bool), error, inits: list of pixel IDs, scripts (int) }
	 */
	public static function site_check() {
		$res = wp_remote_get(
			add_query_arg( 'cartnorm_cp_check', time(), home_url( '/' ) ),
			array(
				'timeout'   => 15,
				'sslverify' => false, // Loopback to the shop itself.
				'headers'   => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'error' => $res->get_error_message(), 'inits' => array(), 'scripts' => 0 );
		}
		$html = (string) wp_remote_retrieve_body( $res );
		preg_match_all( '/fbq\(\s*[\'"]init[\'"]\s*,\s*[\'"]?(\d{8,20})/', $html, $m );
		preg_match_all( '/(connect\.facebook\.net\/[a-z_A-Z]+\/fbevents\.js|facebook\.com\/tr\?id=)/', $html, $s );
		return array(
			'ok'      => true,
			'error'   => '',
			'inits'   => array_values( array_unique( $m[1] ) ),
			'scripts' => count( $s[0] ),
		);
	}

	/**
	 * Check the token and send one test event (needs a test event code, so nothing is counted as real).
	 *
	 * @return array { ok (bool), message }
	 */
	public static function test_event() {
		$pixel = (string) Settings::get( 'pixel_id' );
		$token = Settings::token();
		$code  = (string) Settings::get( 'test_event_code' );
		if ( ! Server::valid_pixel( $pixel ) || '' === $token ) {
			return array( 'ok' => false, 'message' => __( 'Add the Pixel ID and the access token first.', 'cartnorm-catalog-pixel' ) );
		}
		$check = Graph::check( $pixel, $token );
		if ( ! $check['ok'] ) {
			/* translators: %s: error from Meta */
			return array( 'ok' => false, 'message' => sprintf( __( 'Meta did not accept the Pixel ID and token: %s', 'cartnorm-catalog-pixel' ), $check['message'] ) );
		}
		if ( '' === $code ) {
			/* translators: %s: dataset name */
			return array( 'ok' => true, 'message' => sprintf( __( 'Connected to "%s". To see a test event, add the test event code from Events Manager → Test events and press the button again.', 'cartnorm-catalog-pixel' ), $check['message'] ) );
		}
		$user  = wp_get_current_user();
		$event = array(
			'event_name'       => 'PageView',
			'event_time'       => time(),
			'event_id'         => Server::new_id( 'test' ),
			'action_source'    => 'website',
			'event_source_url' => home_url( '/' ),
			'user_data'        => User_Data::build(
				array(
					'email' => $user->user_email,
					'ip'    => User_Data::ip(),
					'ua'    => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : 'WordPress',
				)
			),
		);
		$res   = Graph::send( $pixel, $token, array( $event ), $code );
		if ( $res['ok'] ) {
			/* translators: %s: dataset name */
			return array( 'ok' => true, 'message' => sprintf( __( 'Test event sent to "%s". It shows in Events Manager → Test events within a minute.', 'cartnorm-catalog-pixel' ), $check['message'] ) );
		}
		/* translators: %s: error from Meta */
		return array( 'ok' => false, 'message' => sprintf( __( 'Meta refused the test event: %s', 'cartnorm-catalog-pixel' ), $res['message'] ) );
	}

	/**
	 * Recent events for the log (no personal data is kept after sending).
	 *
	 * @param int $limit Rows.
	 * @return array
	 */
	public static function log( $limit = 50 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, admin screen.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT event_name, event_id, state, attempts, created_at, sent_at, error FROM %i ORDER BY id DESC LIMIT %d', Install::queue_table(), (int) $limit ) );
	}

	/**
	 * Text for support (no token, no customer data).
	 *
	 * @return string
	 */
	public static function report() {
		global $wp_version;
		$s = Settings::all();
		unset( $s['remove_data'] );
		$lines   = array();
		$lines[] = 'Cartnorm Catalog & Pixel ' . CARTNORM_CP_VERSION;
		$lines[] = 'WordPress ' . $wp_version . ( is_multisite() ? ' (multisite)' : '' ) . ', WooCommerce ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '?' ) . ', PHP ' . PHP_VERSION;
		$lines[] = 'Site: ' . home_url( '/' );
		$lines[] = 'Token: ' . ( '' === Settings::token() ? 'none' : 'set' ) . ( defined( 'CARTNORM_CP_CAPI_TOKEN' ) ? ' (wp-config)' : '' );
		$lines[] = 'Consent: always required, banner: ' . ( '' !== Consent::detected() ? Consent::detected() : 'none found' );
		$lines[] = 'Events 24h: ' . wp_json_encode( Queue::counts_24h() );
		$lines[] = 'Last CAPI status: ' . wp_json_encode( get_option( Queue::STATUS, array() ) );
		$lines[] = 'Overdue jobs: ' . Health::overdue_jobs() . ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? ' (WP-Cron disabled)' : '' );
		$lines[] = 'Feed: ' . wp_json_encode( Builder::info( 'main' ) ) . ' fetch: ' . wp_json_encode( get_option( 'cartnorm_cp_feed_fetch_main', array() ) );
		$err     = (string) get_option( 'cartnorm_cp_feed_error_main', '' );
		if ( '' !== $err ) {
			$lines[] = 'Feed error: ' . $err;
		}
		$lines[] = 'Other pixels: ' . implode( ', ', Health::conflicts() );
		$lines[] = 'Settings: ' . wp_json_encode( $s );
		/**
		 * Lines of the support report.
		 *
		 * @param string[] $lines Lines.
		 */
		return implode( "\n", (array) apply_filters( 'cartnorm_cp_support_report', $lines ) );
	}
}
