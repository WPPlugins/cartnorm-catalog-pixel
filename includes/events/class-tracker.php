<?php
/**
 * Browser side: loads the Pixel (only after consent where consent is needed) and describes the events of the
 * current page. Everything in the page is the same for every visitor, so full-page caches stay safe; events
 * that depend on the visitor (add to cart, registration) travel in a short-lived cookie with the event ID the
 * server already used, the checkout and "Thank you" pages are never cached.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Events;

use Cartnorm\CatalogPixel\Consent\Consent;
use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Tracker.
 */
final class Tracker {

	const COOKIE       = 'cartnorm_cp_ev';
	const META_BROWSER = '_cartnorm_cp_browser';

	/**
	 * Events added during this request for the pending cookie.
	 *
	 * @var array
	 */
	private static $pending = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add_to_cart' ), 20, 4 );
		add_action( 'user_register', array( __CLASS__, 'on_register' ), 20 );
	}

	/**
	 * Is the current visitor a shop manager we should not count?
	 *
	 * @param int $user_id User (default: current).
	 * @return bool
	 */
	public static function excluded( $user_id = null ) {
		$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
		if ( ! $user_id || 'yes' === Settings::get( 'track_admins' ) || '' !== (string) Settings::get( 'test_event_code' ) ) {
			return false;
		}
		return user_can( $user_id, 'manage_woocommerce' );
	}

	/**
	 * Is the pixel set up?
	 *
	 * @return bool
	 */
	public static function active() {
		return array() !== Server::pixels();
	}

	/**
	 * Enqueue the script with the page's events.
	 */
	public static function enqueue() {
		if ( ! self::active() || self::excluded() || is_admin() || is_customize_preview() ) {
			return;
		}
		wp_enqueue_script( 'cartnorm-cp', CARTNORM_CP_URL . 'assets/js/cp.js', array(), CARTNORM_CP_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		$config = array(
			'pixels'  => Server::pixels(),
			'rest'    => Server::enabled() ? esc_url_raw( rest_url( 'cartnorm-cp/v1/e' ) ) : '',
			'consent' => Consent::js_config(),
			'ldu'     => 'yes' === Settings::get( 'ldu' ),
			'pending' => self::COOKIE,
			'path'    => COOKIEPATH ? COOKIEPATH : '/',
			'domain'  => COOKIE_DOMAIN ? (string) COOKIE_DOMAIN : '',
			'events'  => self::page_events(),
		);
		wp_add_inline_script( 'cartnorm-cp', 'window.cartnormCp = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Events of the current page.
	 *
	 * @return array List of { n: name, id?: event ID, d: data, custom?: bool, rest?: data for the server }.
	 */
	public static function page_events() {
		$events = array();
		if ( Settings::event_on( 'PageView' ) ) {
			$events[] = array(
				'n'    => 'PageView',
				'd'    => new \stdClass(),
				'rest' => 'yes' === Settings::get( 'capi_pageview' ) ? new \stdClass() : null,
			);
		}
		if ( function_exists( 'is_product' ) && is_product() && Settings::event_on( 'ViewContent' ) ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$events[] = array(
					'n'    => 'ViewContent',
					'd'    => Data::product( $product, 1, true ),
					'rest' => array( 'pid' => $product->get_id() ),
				);
			}
		} elseif ( function_exists( 'is_product_category' ) && is_product_category() && Settings::event_on( 'ViewCategory' ) ) {
			$term = get_queried_object();
			$pids = self::loop_product_ids();
			$events[] = array(
				'n'      => 'ViewCategory',
				'custom' => true,
				'd'      => array(
					'content_category' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
					'content_ids'      => self::catalog_ids( $pids ),
					'content_type'     => 'product',
				),
				'rest'   => array( 'cat' => (int) $term->term_id, 'pids' => $pids ),
			);
		} elseif ( is_search() && Settings::event_on( 'Search' ) ) {
			$pids     = self::loop_product_ids();
			$events[] = array(
				'n'    => 'Search',
				'd'    => array(
					'search_string' => get_search_query( false ),
					'content_ids'   => self::catalog_ids( $pids ),
					'content_type'  => 'product',
				),
				'rest' => array( 'q' => get_search_query( false ), 'pids' => $pids ),
			);
		}
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			$events = array_merge( $events, self::thankyou_events() );
		} elseif ( function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url() ) {
			$events = array_merge( $events, self::checkout_events() );
		}
		/**
		 * Browser events of the current page.
		 *
		 * @param array $events Events.
		 */
		return array_values( (array) apply_filters( 'cartnorm_cp_page_events', $events ) );
	}

	/**
	 * Product IDs shown in the main loop (first 10).
	 *
	 * @return int[]
	 */
	private static function loop_product_ids() {
		global $wp_query;
		$ids = array();
		if ( $wp_query && ! empty( $wp_query->posts ) ) {
			foreach ( $wp_query->posts as $post ) {
				if ( isset( $post->post_type ) && 'product' === $post->post_type ) {
					$ids[] = (int) $post->ID;
				}
				if ( count( $ids ) >= 10 ) {
					break;
				}
			}
		}
		return $ids;
	}

	/**
	 * Catalog IDs of product IDs.
	 *
	 * @param int[] $pids Product IDs.
	 * @return string[]
	 */
	public static function catalog_ids( array $pids ) {
		$out = array();
		foreach ( $pids as $pid ) {
			$p = wc_get_product( $pid );
			if ( $p ) {
				$out[] = Ids::of( $p );
			}
		}
		return $out;
	}

	/**
	 * InitiateCheckout (once per cart content), sent from the server right away.
	 *
	 * @return array
	 */
	private static function checkout_events() {
		if ( ! Settings::event_on( 'InitiateCheckout' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return array();
		}
		$hash = WC()->cart->get_cart_hash();
		if ( WC()->session && WC()->session->get( 'cartnorm_cp_ic' ) === $hash ) {
			return array(); // Same cart, page reloaded.
		}
		if ( WC()->session ) {
			WC()->session->set( 'cartnorm_cp_ic', $hash );
		}
		$id   = Server::new_id( 'ic' );
		$data = Data::cart();
		if ( Consent::allowed() ) {
			Server::track( 'InitiateCheckout', $id, $data, User_Data::from_request( get_current_user_id() ), wc_get_checkout_url() );
		}
		return array(
			array(
				'n'  => 'InitiateCheckout',
				'id' => $id,
				'd'  => $data,
			),
		);
	}

	/**
	 * "Thank you" page: Purchase with the order's event ID (once), consent update.
	 *
	 * @return array
	 */
	private static function thankyou_events() {
		$order_id = absint( get_query_var( 'order-received' ) );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the access check.
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( ! $order instanceof \WC_Order || ! hash_equals( $order->get_order_key(), $key ) ) {
			return array();
		}
		// Consent given during checkout (banner accepted late): remember it, then report the purchase.
		if ( Consent::allowed() && ! Purchase::consented( $order ) ) {
			$saved            = (array) $order->get_meta( Purchase::META );
			$saved['consent'] = 1;
			$saved['fbp']     = User_Data::cookie( '_fbp' );
			$saved['fbc']     = User_Data::fbc();
			$order->update_meta_data( Purchase::META, $saved );
			$order->save_meta_data();
		}
		Purchase::maybe_send( $order );
		if ( ! Purchase::trackable( $order ) || $order->get_meta( self::META_BROWSER ) ) {
			return array();
		}
		$events = array();
		if ( Settings::event_on( 'AddPaymentInfo' ) ) {
			$events[] = array( 'n' => 'AddPaymentInfo', 'id' => Server::site_id( 'api', $order->get_id() ), 'd' => Purchase::payment_data( $order ) );
		}
		if ( Settings::event_on( 'Purchase' ) ) {
			$events[] = array( 'n' => 'Purchase', 'id' => Server::site_id( 'order', $order->get_id() ), 'd' => Data::order( $order ) );
		}
		foreach ( Purchase::subscription_events( $order ) as $name => $data ) {
			if ( Settings::event_on( $name ) ) {
				$events[] = array( 'n' => $name, 'id' => Purchase::sub_event_id( $name, $order->get_id() ), 'd' => $data );
			}
		}
		if ( $events ) {
			$order->update_meta_data( self::META_BROWSER, time() );
			$order->save_meta_data();
		}
		return $events;
	}

	/**
	 * AddToCart: server event now, browser event through the pending cookie (same event ID).
	 *
	 * @param string $key          Cart item key.
	 * @param int    $product_id   Product.
	 * @param int    $quantity     Quantity.
	 * @param int    $variation_id Variation.
	 */
	public static function on_add_to_cart( $key, $product_id, $quantity, $variation_id = 0 ) {
		if ( ! self::active() || ! Settings::event_on( 'AddToCart' ) || self::excluded() || is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product ) {
			return;
		}
		if ( ! Consent::allowed() ) {
			return; // Nothing for this visitor, in the browser or from the server.
		}
		$id   = Server::new_id( 'atc' );
		$data = Data::product( $product, $quantity );
		$url  = wp_get_referer();
		Server::track( 'AddToCart', $id, $data, User_Data::from_request( get_current_user_id() ), $url ? $url : '' );
		self::push( 'AddToCart', $id, $data );
	}

	/**
	 * CompleteRegistration (a customer signing up on the shop, not an admin adding users).
	 *
	 * @param int $user_id New user.
	 */
	public static function on_register( $user_id ) {
		if ( ! self::active() || ! Settings::event_on( 'CompleteRegistration' ) || ( is_admin() && ! wp_doing_ajax() ) ) {
			return;
		}
		$current = get_current_user_id();
		if ( $current && (int) $current !== (int) $user_id ) {
			return; // Created by someone else.
		}
		if ( ! Consent::allowed() ) {
			return;
		}
		$id   = Server::site_id( 'reg', $user_id );
		$data = array( 'status' => 'registered' );
		Server::track( 'CompleteRegistration', $id, $data, User_Data::from_request( $user_id ) );
		self::push( 'CompleteRegistration', $id, $data );
	}

	/**
	 * Add an event to the pending cookie (read and cleared by the browser script).
	 *
	 * @param string $name Event.
	 * @param string $id   Event ID.
	 * @param array  $data Data.
	 */
	public static function push( $name, $id, array $data ) {
		if ( ! self::$pending ) {
			$old = isset( $_COOKIE[ self::COOKIE ] ) ? json_decode( sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ), true ) : array();
			self::$pending = is_array( $old ) ? array_slice( $old, -4 ) : array();
		}
		unset( $data['contents'] ); // Keep the cookie small; the server event has the full data.
		self::$pending[] = array(
			'n'  => $name,
			'id' => $id,
			'd'  => $data,
		);
		self::$pending = array_slice( self::$pending, -5 );
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			(string) wp_json_encode( self::$pending ),
			array(
				'expires'  => time() + 600,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
	}
}
