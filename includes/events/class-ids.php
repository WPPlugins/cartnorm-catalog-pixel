<?php
/**
 * Catalog IDs: one function decides the ID of a product for both the feed and the events, so they always
 * match (a mismatch silently breaks dynamic ads). The default is the product / variation ID, the same as the
 * official Meta plugin since 3.5.17, so a shop can switch without a new catalog.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Events;

use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Ids.
 */
final class Ids {

	/**
	 * Catalog ID of a product or variation.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function of( \WC_Product $product ) {
		$orig = self::original_id( $product->get_id() );
		if ( $orig !== $product->get_id() ) {
			$o = wc_get_product( $orig );
			if ( $o ) {
				$product = $o; // A translation is listed under its original product (WPML, Polylang).
			}
		}
		$id     = (string) $product->get_id();
		$format = (string) Settings::get( 'id_format' );
		$own    = trim( (string) $product->get_sku( 'edit' ) ); // A variation's own SKU (not the parent's).
		if ( 'sku' === $format && '' !== $own ) {
			$out = $own;
		} elseif ( 'legacy' === $format ) {
			// Format of the official plugin before 3.5.17: "{sku}_{id}" (a variation without SKU used the parent's), or "wc_post_id_{id}".
			$sku = trim( (string) $product->get_sku() );
			$out = '' !== $sku ? $sku . '_' . $id : 'wc_post_id_' . $id;
		} else {
			$out = $id;
		}
		/**
		 * Catalog ID used in the feed and in events.
		 *
		 * @param string      $out     ID.
		 * @param \WC_Product $product Product.
		 */
		return (string) apply_filters( 'cartnorm_cp_catalog_id', $out, $product );
	}

	/**
	 * ID of the product in the shop's default language (WPML, Polylang), or the ID itself.
	 *
	 * @param int $id Product or variation ID.
	 * @return int
	 */
	public static function original_id( $id ) {
		$id = (int) $id;
		if ( has_filter( 'wpml_object_id' ) ) {
			$default = apply_filters( 'wpml_default_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's API.
			if ( $default ) {
				return (int) apply_filters( 'wpml_object_id', $id, (string) get_post_type( $id ), true, $default ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's API.
			}
		} elseif ( function_exists( 'pll_get_post' ) && function_exists( 'pll_default_language' ) ) {
			$o = (int) pll_get_post( $id, pll_default_language() );
			return $o ? $o : $id;
		}
		return $id;
	}

	/**
	 * Is this product a translation (not the default-language original)?
	 *
	 * @param int $id Product ID.
	 * @return bool
	 */
	public static function is_translation( $id ) {
		return self::original_id( $id ) !== (int) $id;
	}

	/**
	 * Group ID (item_group_id) of a variation, or the ID of a variable product.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function group_of( \WC_Product $product ) {
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			return $parent ? self::of( $parent ) : '';
		}
		return self::of( $product );
	}

	/**
	 * Content ID and type for a product page (variable products are matched as a product group).
	 *
	 * @param \WC_Product $product Product.
	 * @return array [ id, content_type ]
	 */
	public static function for_view( \WC_Product $product ) {
		if ( $product->is_type( 'variable' ) ) {
			return array( self::of( $product ), 'product_group' );
		}
		return array( self::of( $product ), 'product' );
	}
}
