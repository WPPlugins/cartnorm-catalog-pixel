<?php
/**
 * Purchase from the server, exactly once per paid order. The event ID is derived from the order, so the
 * browser on the "Thank you" page uses the same one and Meta counts it once; the queue's unique key makes
 * a second send impossible even when several payment hooks fire at the same time. Orders paid later (bank
 * transfer, cash on delivery) are reported when they are paid, with the visitor data saved at checkout.
 * Subscription renewals are not purchases by default.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Events;

use Cartnorm\CatalogPixel\Consent\Consent;
use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Purchase.
 */
final class Purchase {

	const META      = '_cartnorm_cp';          // Saved at checkout: consent, fbp, fbc, ip, ua.
	const META_SENT = '_cartnorm_cp_purchase'; // Time the server Purchase was queued.

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_checkout_classic' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'capture' ), 20 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_paid' ), 20 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_paid' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_paid' ), 20 );
	}

	/**
	 * Classic checkout.
	 *
	 * @param int       $order_id Order ID.
	 * @param array     $posted   Posted data.
	 * @param \WC_Order $order    Order.
	 */
	public static function on_checkout_classic( $order_id, $posted = array(), $order = null ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $order ) {
			self::capture( $order );
		}
	}

	/**
	 * Save the visitor's consent and ad cookies on the order; AddPaymentInfo from the server.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function capture( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$allowed = Consent::allowed();
		$data    = array(
			'consent' => $allowed ? 1 : 0,
			'fbp'     => $allowed ? User_Data::cookie( '_fbp' ) : '',
			'fbc'     => $allowed ? User_Data::fbc() : '',
			't'       => time(),
		);
		$order->update_meta_data( self::META, $data );
		$order->save_meta_data();
		if ( $allowed ) {
			$user = User_Data::from_order( $order );
			Server::track( 'AddPaymentInfo', Server::site_id( 'api', $order->get_id() ), self::payment_data( $order ), $user, wc_get_checkout_url() );
		}
	}

	/**
	 * custom_data for AddPaymentInfo.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function payment_data( \WC_Order $order ) {
		$d = Data::order( $order );
		unset( $d['order_id'] );
		return $d;
	}

	/**
	 * Paid (any of the payment hooks).
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && ! $order instanceof \WC_Order_Refund ) {
			self::maybe_send( $order );
		}
	}

	/**
	 * Should this order be reported as a purchase?
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function trackable( \WC_Order $order ) {
		$ok = $order->is_paid() && ! self::is_renewal( $order ) && in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true );
		/**
		 * Report this order as a Purchase?
		 *
		 * @param bool      $ok    Default: paid, placed by the customer at checkout, not a subscription renewal.
		 * @param \WC_Order $order Order.
		 */
		return (bool) apply_filters( 'cartnorm_cp_track_purchase', $ok, $order );
	}

	/**
	 * Did the customer allow tracking (saved at checkout)?
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function consented( \WC_Order $order ) {
		$saved = $order->get_meta( self::META );
		if ( is_array( $saved ) && isset( $saved['consent'] ) ) {
			$ok = (bool) $saved['consent'];
		} else {
			$ok = false; // No answer saved (order placed before the plugin was active, or not at checkout).
		}
		/**
		 * Did the customer of this order allow marketing tracking (e.g. a renewal uses the first order's answer)?
		 *
		 * @param bool      $ok    Consent.
		 * @param \WC_Order $order Order.
		 */
		return (bool) apply_filters( 'cartnorm_cp_order_consented', $ok, $order );
	}

	/**
	 * Is this a subscription renewal (Cartnorm Subscriptions or WooCommerce Subscriptions)?
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function is_renewal( \WC_Order $order ) {
		if ( $order->get_meta( '_cnsub_subscription_id' ) ) {
			return true;
		}
		if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Queue Purchase (and Subscribe / StartTrial) once.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool Queued now.
	 */
	public static function maybe_send( \WC_Order $order ) {
		if ( $order->get_meta( self::META_SENT ) || ! self::trackable( $order ) || ! self::consented( $order ) || ! Server::enabled() || ( $order->get_customer_id() && Tracker::excluded( $order->get_customer_id() ) ) ) {
			return false;
		}
		$id   = $order->get_id();
		$user = User_Data::from_order( $order );
		$url  = $order->get_checkout_order_received_url();
		$n    = Server::track( 'Purchase', Server::site_id( 'order', $id ), Data::order( $order ), $user, $url );
		foreach ( self::subscription_events( $order ) as $name => $data ) {
			Server::track( $name, self::sub_event_id( $name, $id ), $data, $user, $url );
		}
		if ( $n || Settings::event_on( 'Purchase' ) ) {
			$order->update_meta_data( self::META_SENT, time() );
			$order->save_meta_data();
		}
		return $n > 0;
	}

	/**
	 * Event ID of Subscribe / StartTrial for an order.
	 *
	 * @param string $name Event.
	 * @param int    $id   Order ID.
	 * @return string
	 */
	public static function sub_event_id( $name, $id ) {
		return Server::site_id( 'StartTrial' === $name ? 'trial' : 'sub', $id );
	}

	/**
	 * Subscribe / StartTrial for an order with subscriptions (Cartnorm Subscriptions or WooCommerce Subscriptions).
	 *
	 * @param \WC_Order $order Order.
	 * @return array name => custom_data
	 */
	public static function subscription_events( \WC_Order $order ) {
		if ( self::is_renewal( $order ) ) {
			return array(); // A renewal is not a new subscription (its items still carry the plan).
		}
		$subs  = false;
		$trial = false;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$plan = $item->get_meta( '_cnsub_plan' );
			if ( is_array( $plan ) ) {
				$subs  = true;
				$trial = $trial || ! empty( $plan['trial_length'] );
			}
		}
		if ( ! $subs && function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order, 'parent' ) ) {
			$subs = true;
			foreach ( wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'parent' ) ) as $s ) {
				$trial = $trial || $s->get_time( 'trial_end' ) > time();
			}
		}
		if ( ! $subs ) {
			return array();
		}
		$base = array(
			'value'    => Data::money( $order->get_total() ),
			'currency' => $order->get_currency(),
		);
		$out  = array( 'Subscribe' => $base );
		if ( $trial ) {
			$out['StartTrial'] = $base;
		}
		return $out;
	}
}
