<?php
/**
 * Endpoint for page events from the browser (POST /wp-json/cartnorm-cp/v1/e). Pages may be cached, so the
 * browser creates the event ID and sends it here; the server copy uses the same ID. The endpoint is public by
 * nature (visitors are anonymous): it accepts only known page events, only from pages of this site that ran
 * our script (Origin/Referer and the _fbp cookie), at a limited rate per address and in total, takes product
 * IDs (never prices) from the browser and answers at once — sending happens in the background.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Events;

use Cartnorm\CatalogPixel\Consent\Consent;
use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Rest.
 */
final class Rest {

	const NS = 'cartnorm-cp/v1';

	/**
	 * Events the browser may report (others are created by the server itself).
	 */
	const EVENTS = array( 'PageView', 'ViewContent', 'ViewCategory', 'Search' );

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Routes.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/e',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Public: anonymous shop visitors; checked in handle().
			)
		);
	}

	/**
	 * Handle one event.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function handle( \WP_REST_Request $request ) {
		$result = self::process( $request );
		$res    = new \WP_REST_Response( null, 'ok' === $result ? 202 : ( 'limit' === $result ? 429 : 204 ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/**
	 * Validate and queue.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string ok | skip | limit
	 */
	public static function process( \WP_REST_Request $request ) {
		if ( ! Server::enabled() || ! self::same_site( $request ) ) {
			return 'skip';
		}
		$body = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $body ) ) {
			$body = $request->get_json_params();
		}
		if ( ! is_array( $body ) ) {
			return 'skip';
		}
		$name = isset( $body['e'] ) ? (string) $body['e'] : '';
		$id   = isset( $body['id'] ) ? (string) $body['id'] : '';
		if ( ! in_array( $name, self::EVENTS, true ) || ! Settings::event_on( $name ) || ! preg_match( '/^[A-Za-z0-9_.\-]{8,64}$/', $id ) ) {
			return 'skip';
		}
		if ( 'PageView' === $name && 'yes' !== Settings::get( 'capi_pageview' ) ) {
			return 'skip';
		}
		$user_id = (int) wp_validate_auth_cookie( '', 'logged_in' );
		if ( Tracker::excluded( $user_id ) || ! Consent::allowed() ) {
			return 'skip';
		}
		// Our script sets _fbp before it reports anything; requests without it are not from a shop page.
		if ( '' === User_Data::cookie( '_fbp' ) ) {
			return 'skip';
		}
		$src = substr( md5( self::remote_addr() . wp_salt( 'nonce' ) ), 0, 12 );
		if ( ! self::rate_ok( $src ) ) {
			return 'limit';
		}
		$data = self::custom_data( $name, $body );
		if ( null === $data ) {
			return 'skip';
		}
		$url = isset( $body['url'] ) ? self::own_url( (string) $body['url'] ) : '';
		Server::track( $name, $id, $data, User_Data::from_request( $user_id ), $url, 0, $src );
		return 'ok';
	}

	/**
	 * custom_data rebuilt from the shop's data.
	 *
	 * @param string $name Event.
	 * @param array  $body Body.
	 * @return array|null Null = invalid.
	 */
	private static function custom_data( $name, array $body ) {
		switch ( $name ) {
			case 'ViewContent':
				$product = isset( $body['pid'] ) ? wc_get_product( absint( $body['pid'] ) ) : null;
				if ( ! $product || 'publish' !== get_post_status( $product->get_id() ) ) {
					return null;
				}
				return Data::product( $product, 1, true );
			case 'ViewCategory':
				$term = isset( $body['cat'] ) ? get_term( absint( $body['cat'] ), 'product_cat' ) : null;
				if ( ! $term instanceof \WP_Term ) {
					return null;
				}
				return array(
					'content_category' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
					'content_ids'      => Tracker::catalog_ids( self::product_ids( $body ) ),
					'content_type'     => 'product',
				);
			case 'Search':
				$q = isset( $body['q'] ) ? mb_substr( sanitize_text_field( (string) $body['q'] ), 0, 100 ) : '';
				return array(
					'search_string' => $q,
					'content_ids'   => Tracker::catalog_ids( self::product_ids( $body ) ),
					'content_type'  => 'product',
				);
			default:
				return array();
		}
	}

	/**
	 * Up to 10 published product IDs from the body.
	 *
	 * @param array $body Body.
	 * @return int[]
	 */
	private static function product_ids( array $body ) {
		$out = array();
		$raw = isset( $body['pids'] ) && is_array( $body['pids'] ) ? array_slice( $body['pids'], 0, 10 ) : array();
		foreach ( $raw as $pid ) {
			$pid = absint( $pid );
			if ( $pid && 'product' === get_post_type( $pid ) && 'publish' === get_post_status( $pid ) ) {
				$out[] = $pid;
			}
		}
		return $out;
	}

	/**
	 * Did the request come from a page of this site (when the browser says where it came from)?
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function same_site( \WP_REST_Request $request ) {
		$home   = wp_parse_url( home_url(), PHP_URL_HOST );
		$origin = (string) $request->get_header( 'origin' );
		if ( '' !== $origin && 'null' !== $origin ) {
			return wp_parse_url( $origin, PHP_URL_HOST ) === $home;
		}
		$ref = (string) $request->get_header( 'referer' );
		if ( '' !== $ref ) {
			return wp_parse_url( $ref, PHP_URL_HOST ) === $home;
		}
		return false; // Browsers send Origin or Referer with these requests; scripts that send neither are refused.
	}

	/**
	 * Keep a URL only when it is on this site.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function own_url( $url ) {
		$url = esc_url_raw( mb_substr( $url, 0, 1000 ) );
		return wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ? $url : '';
	}

	/**
	 * The connecting address as the web server sees it (not forwarded headers, which a client can set).
	 *
	 * @return string
	 */
	private static function remote_addr() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/**
	 * Limits for browser-reported events, counted in the queue itself (an indexed read, no extra write):
	 * per connecting address and for the whole shop, per minute. Normal browsing reports one event per page.
	 *
	 * @param string $src Source hash.
	 * @return bool
	 */
	private static function rate_ok( $src ) {
		global $wpdb;
		/**
		 * Browser-reported events allowed per minute: per connecting address and in total.
		 *
		 * @param array $limits { per_source, total }.
		 */
		$limits = wp_parse_args( (array) apply_filters( 'cartnorm_cp_rest_limits', array() ), array( 'per_source' => 60, 'total' => 600 ) );
		$since  = time() - MINUTE_IN_SECONDS;
		$table  = \Cartnorm\CatalogPixel\Install::queue_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own table, indexed counts.
		$mine = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE src = %s AND created_at > %d', $table, $src, $since ) );
		if ( $mine >= (int) $limits['per_source'] ) {
			return false;
		}
		$all = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE created_at > %d AND src <> ''", $table, $since ) );
		// phpcs:enable
		return $all < (int) $limits['total'];
	}
}
