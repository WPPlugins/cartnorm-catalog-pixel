<?php
/**
 * custom_data for events: products, cart and order, with catalog IDs that match the feed.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Data.
 */
final class Data {

	/**
	 * Money with the shop's decimals.
	 *
	 * @param float $v Value.
	 * @return float
	 */
	public static function money( $v ) {
		return (float) round( (float) $v, wc_get_price_decimals() );
	}

	/**
	 * Displayed price of a product (taxes as the shop shows them).
	 *
	 * @param \WC_Product $product Product.
	 * @return float
	 */
	public static function price( \WC_Product $product ) {
		return self::money( wc_get_price_to_display( $product ) );
	}

	/**
	 * Category names of a product (deepest path of the first category).
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function category( \WC_Product $product ) {
		$id    = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		$terms = get_the_terms( $id, 'product_cat' );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return '';
		}
		return html_entity_decode( $terms[0]->name, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * custom_data for one product (ViewContent / AddToCart).
	 *
	 * @param \WC_Product $product Product.
	 * @param int         $qty     Quantity.
	 * @param bool        $view    Product page (variable products as product groups).
	 * @return array
	 */
	public static function product( \WC_Product $product, $qty = 1, $view = false ) {
		list( $id, $type ) = $view ? Ids::for_view( $product ) : array( Ids::of( $product ), 'product' );
		$price             = self::price( $product );
		$qty               = max( 1, (int) $qty );
		$out               = array(
			'content_ids'  => array( $id ),
			'content_type' => $type,
			'content_name' => html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' ),
			'contents'     => array(
				array(
					'id'         => $id,
					'quantity'   => $qty,
					'item_price' => $price,
				),
			),
			'value'        => self::money( $price * $qty ),
			'currency'     => get_woocommerce_currency(),
		);
		$cat = self::category( $product );
		if ( '' !== $cat ) {
			$out['content_category'] = $cat;
		}
		return $out;
	}

	/**
	 * custom_data for the cart (InitiateCheckout).
	 *
	 * @return array
	 */
	public static function cart() {
		$ids      = array();
		$contents = array();
		$items    = 0;
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return array();
		}
		foreach ( WC()->cart->get_cart() as $line ) {
			if ( empty( $line['data'] ) || ! $line['data'] instanceof \WC_Product ) {
				continue;
			}
			$id         = Ids::of( $line['data'] );
			$qty        = (int) $line['quantity'];
			$ids[]      = $id;
			$items     += $qty;
			$contents[] = array(
				'id'         => $id,
				'quantity'   => $qty,
				'item_price' => $qty ? self::money( ( (float) $line['line_total'] + ( WC()->cart->display_prices_including_tax() ? (float) $line['line_tax'] : 0 ) ) / $qty ) : 0,
			);
		}
		$total = (float) WC()->cart->get_total( 'edit' );
		return array(
			'content_ids'  => array_values( array_unique( $ids ) ),
			'content_type' => 'product',
			'contents'     => $contents,
			'num_items'    => $items,
			'value'        => self::money( $total ),
			'currency'     => get_woocommerce_currency(),
		);
	}

	/**
	 * custom_data for an order (Purchase).
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function order( \WC_Order $order ) {
		$ids      = array();
		$contents = array();
		$items    = 0;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$id      = $product ? Ids::of( $product ) : (string) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
			$qty     = (int) $item->get_quantity();
			$ids[]   = $id;
			$items  += $qty;
			$line    = (float) $item->get_total() + ( 'incl' === get_option( 'woocommerce_tax_display_cart' ) ? (float) $item->get_total_tax() : 0 );
			$contents[] = array(
				'id'         => $id,
				'quantity'   => $qty,
				'item_price' => $qty ? self::money( $line / $qty ) : 0,
			);
		}
		$data = array(
			'content_ids'  => array_values( array_unique( $ids ) ),
			'content_type' => 'product',
			'contents'     => $contents,
			'num_items'    => $items,
			'value'        => self::money( $order->get_total() ),
			'currency'     => $order->get_currency(),
			'order_id'     => (string) $order->get_order_number(),
		);
		/**
		 * custom_data of a Purchase.
		 *
		 * @param array     $data  Data.
		 * @param \WC_Order $order Order.
		 */
		return (array) apply_filters( 'cartnorm_cp_order_data', $data, $order );
	}
}
