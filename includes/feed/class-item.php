<?php
/**
 * One product → catalog rows (one per purchasable variation for variable products), checked against Meta's
 * rules while it is built: items Meta would reject are left out with a reason, smaller problems are reported
 * as warnings so the shop can fix them in WordPress instead of hunting in Commerce Manager.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Feed;

use Cartnorm\CatalogPixel\Events\Ids;
use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Item.
 */
final class Item {

	const META_EXCLUDE = '_cartnorm_cp_exclude';
	const TERM_GPC     = 'cartnorm_cp_gpc';

	/**
	 * Columns of the main feed, in order.
	 */
	const COLUMNS = array( 'id', 'item_group_id', 'title', 'description', 'availability', 'condition', 'price', 'sale_price', 'sale_price_effective_date', 'link', 'image_link', 'additional_image_link', 'brand', 'gtin', 'mpn', 'google_product_category', 'product_type', 'color', 'size', 'gender', 'age_group', 'material', 'pattern', 'quantity_to_sell_on_facebook', 'shipping', 'shipping_weight', 'status' );

	/**
	 * Problems that leave an item out.
	 *
	 * @return array code => label
	 */
	public static function errors() {
		return array(
			'excluded'     => __( 'Excluded on the product screen', 'cartnorm-catalog-pixel' ),
			'hidden'       => __( 'Catalog visibility is "Hidden"', 'cartnorm-catalog-pixel' ),
			'password'     => __( 'Password protected', 'cartnorm-catalog-pixel' ),
			'grouped'      => __( 'Grouped product (its products are listed on their own)', 'cartnorm-catalog-pixel' ),
			'no_price'     => __( 'No price', 'cartnorm-catalog-pixel' ),
			'no_image'     => __( 'No image', 'cartnorm-catalog-pixel' ),
			'no_title'     => __( 'No title', 'cartnorm-catalog-pixel' ),
			'out_of_stock' => __( 'Out of stock (left out by your setting)', 'cartnorm-catalog-pixel' ),
			'duplicate_id' => __( 'Same catalog ID as another product (SKU used twice)', 'cartnorm-catalog-pixel' ),
			'no_variations' => __( 'Variable product without purchasable variations', 'cartnorm-catalog-pixel' ),
			'crashed'      => __( 'Stopped the build (an error, memory or time limit)', 'cartnorm-catalog-pixel' ),
		);
	}

	/**
	 * Problems Meta accepts but that cost reach or approval.
	 *
	 * @return array code => label
	 */
	public static function warnings() {
		return array(
			'image_small'    => __( 'Main image smaller than 500 × 500 px', 'cartnorm-catalog-pixel' ),
			'image_format'   => __( 'Main image is not JPEG or PNG', 'cartnorm-catalog-pixel' ),
			'no_description' => __( 'No description (the title is used)', 'cartnorm-catalog-pixel' ),
			'brand_fallback' => __( 'No brand (the shop name is used)', 'cartnorm-catalog-pixel' ),
			'gtin_invalid'   => __( 'GTIN has a wrong length or check digit (left out)', 'cartnorm-catalog-pixel' ),
			'no_category'    => __( 'No Google product category', 'cartnorm-catalog-pixel' ),
			'title_long'     => __( 'Title longer than 150 characters', 'cartnorm-catalog-pixel' ),
			'caps'           => __( 'Title in capital letters', 'cartnorm-catalog-pixel' ),
			'sale_not_lower' => __( 'Sale price not lower than the regular price (left out)', 'cartnorm-catalog-pixel' ),
		);
	}

	/**
	 * Per-run context: settings and values computed once.
	 *
	 * @return array
	 */
	public static function context() {
		$s = Settings::all();
		return array(
			'currency'   => get_woocommerce_currency(),
			'decimals'   => wc_get_price_decimals(),
			'condition'  => in_array( $s['condition'], array( 'new', 'refurbished', 'used' ), true ) ? $s['condition'] : 'new',
			'oos'        => 'yes' === $s['exclude_out_of_stock'],
			'mpn'        => 'sku' === $s['mpn_source'],
			'brand'      => (string) $s['brand_source'],
			'brand_fix'  => (string) $s['brand_fixed'],
			'site'       => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'gpc'        => preg_replace( '/\D/', '', (string) $s['default_gpc'] ),
			'attrs'      => self::attribute_map( $s ),
			'shipping'   => 'yes' === $s['include_shipping'] ? self::shipping_rates() : array(),
			'weight'     => get_option( 'woocommerce_weight_unit', 'kg' ),
			'tz'         => wp_timezone(),
			'gpc_cache'  => array(),
			'dupes'      => self::duplicate_skus(),
		);
	}

	/**
	 * Rows for a product.
	 *
	 * @param \WC_Product $product Product (not a variation).
	 * @param array       $ctx     Context (by reference: caches).
	 * @return array{rows: array, skipped: array} rows: list of [row, warnings, product_id]; skipped: list of [product_id, code].
	 */
	public static function build( \WC_Product $product, array &$ctx ) {
		$out = array( 'rows' => array(), 'skipped' => array() );
		$pid = $product->get_id();
		if ( Ids::is_translation( $pid ) ) {
			return $out; // Translations go into language feeds (Pro), not into the main catalog.
		}
		$why = self::product_excluded( $product );
		if ( '' !== $why ) {
			$out['skipped'][] = array( $pid, $why );
			return $out;
		}
		if ( $product->is_type( 'variable' ) ) {
			$children = $product->get_children();
			$any      = false;
			foreach ( $children as $vid ) {
				$variation = wc_get_product( $vid );
				if ( ! $variation instanceof \WC_Product_Variation || 'publish' !== $variation->get_status() ) {
					continue;
				}
				$any = true;
				$r   = self::row( $variation, $product, $ctx );
				if ( is_string( $r ) ) {
					$out['skipped'][] = array( $vid, $r );
				} else {
					$out['rows'][] = $r;
				}
			}
			if ( ! $any ) {
				$out['skipped'][] = array( $pid, 'no_variations' );
			}
			return $out;
		}
		$r = self::row( $product, null, $ctx );
		if ( is_string( $r ) ) {
			$out['skipped'][] = array( $pid, $r );
		} else {
			$out['rows'][] = $r;
		}
		return $out;
	}

	/**
	 * Reasons a whole product stays out.
	 *
	 * @param \WC_Product $product Product.
	 * @return string Code or ''.
	 */
	public static function product_excluded( \WC_Product $product ) {
		if ( 'yes' === $product->get_meta( self::META_EXCLUDE ) || 'no' === $product->get_meta( '_wc_facebook_sync_enabled' ) ) {
			return 'excluded';
		}
		if ( 'hidden' === $product->get_catalog_visibility() ) {
			return 'hidden';
		}
		if ( post_password_required( $product->get_id() ) || '' !== (string) get_post_field( 'post_password', $product->get_id() ) ) {
			return 'password';
		}
		if ( $product->is_type( 'grouped' ) ) {
			return 'grouped';
		}
		/**
		 * Leave a product out of the catalog: return a reason code (or '' to keep it).
		 *
		 * @param string      $why     Reason code.
		 * @param \WC_Product $product Product.
		 */
		return (string) apply_filters( 'cartnorm_cp_feed_exclude', '', $product );
	}

	/**
	 * One row.
	 *
	 * @param \WC_Product      $p      Simple product or variation.
	 * @param \WC_Product|null $parent Parent of a variation.
	 * @param array            $ctx    Context.
	 * @return array|string [row, warnings, id] or an error code.
	 */
	public static function row( \WC_Product $p, $parent, array &$ctx ) {
		$warn = array();
		$base = $parent ? $parent : $p;
		if ( $parent && 'yes' === $p->get_meta( self::META_EXCLUDE ) ) {
			return 'excluded';
		}
		$stock = $p->get_stock_status();
		if ( 'outofstock' === $stock && $ctx['oos'] ) {
			return 'out_of_stock';
		}
		$regular = (string) $p->get_regular_price( 'edit' );
		if ( '' === $regular || (float) $regular <= 0 ) {
			$regular = (string) $p->get_price( 'edit' );
		}
		if ( '' === $regular || (float) $regular <= 0 ) {
			return 'no_price';
		}
		$image_id = (int) $p->get_image_id( 'edit' );
		if ( ! $image_id && $parent ) {
			$image_id = (int) $parent->get_image_id( 'edit' );
		}
		$image = $image_id ? wp_get_attachment_url( $image_id ) : '';
		if ( ! $image ) {
			return 'no_image';
		}
		$title = self::text( $p->get_name( 'edit' ) );
		if ( '' === $title ) {
			return 'no_title';
		}
		$id = Ids::of( $p );
		if ( isset( $ctx['dupes'][ $id ] ) ) {
			return 'duplicate_id';
		}
		if ( mb_strlen( $title ) > 150 ) {
			$warn[] = 'title_long';
		}
		if ( mb_strlen( $title ) > 10 && mb_strtoupper( $title, 'UTF-8' ) === $title && preg_match( '/\p{Lu}/u', $title ) ) {
			$warn[] = 'caps';
		}
		// Image checks (size from the attachment's metadata, no download).
		$meta = wp_get_attachment_metadata( $image_id );
		if ( is_array( $meta ) && ! empty( $meta['width'] ) && ( (int) $meta['width'] < 500 || (int) $meta['height'] < 500 ) ) {
			$warn[] = 'image_small';
		}
		$mime = (string) get_post_mime_type( $image_id );
		if ( '' !== $mime && ! in_array( $mime, array( 'image/jpeg', 'image/png' ), true ) ) {
			$warn[] = 'image_format';
		}
		// Description.
		$desc = '';
		if ( $parent ) {
			$desc = self::text( $p->get_description( 'edit' ) );
		}
		if ( '' === $desc ) {
			$desc = self::text( $base->get_short_description( 'edit' ) );
		}
		if ( '' === $desc ) {
			$desc = self::text( $base->get_description( 'edit' ) );
		}
		if ( '' === $desc ) {
			$desc   = $title;
			$warn[] = 'no_description';
		}
		$row = array_fill_keys( self::COLUMNS, '' );

		$row['id']            = $id;
		$row['item_group_id'] = $parent ? Ids::of( $parent ) : '';
		$row['title']         = mb_substr( $title, 0, 200 );
		$row['description']   = mb_substr( $desc, 0, 9999 );
		$row['availability']  = 'outofstock' === $stock ? 'out of stock' : 'in stock';
		$row['condition']     = $ctx['condition'];
		$row['price']         = self::money( wc_get_price_to_display( $p, array( 'price' => $regular ) ), $ctx );
		$row['link']          = $p->get_permalink();
		$row['image_link']    = $image;
		$row['status']        = 'active';

		// Sale price with its dates (a future sale is sent ahead and applied by Meta on time).
		$sale = (string) $p->get_sale_price( 'edit' );
		if ( '' !== $sale && (float) $sale >= 0 ) {
			$to   = $p->get_date_on_sale_to( 'edit' );
			$from = $p->get_date_on_sale_from( 'edit' );
			if ( ! $to || $to->getTimestamp() > time() ) {
				if ( (float) $sale < (float) $regular ) {
					$row['sale_price'] = self::money( wc_get_price_to_display( $p, array( 'price' => $sale ) ), $ctx );
					if ( $from || $to ) {
						$start = $from ? $from->getTimestamp() : time() - DAY_IN_SECONDS;
						$end   = $to ? $to->getTimestamp() : time() + YEAR_IN_SECONDS;
						$row['sale_price_effective_date'] = wp_date( 'Y-m-d\TH:iP', $start, $ctx['tz'] ) . '/' . wp_date( 'Y-m-d\TH:iP', $end, $ctx['tz'] );
					}
				} else {
					$warn[] = 'sale_not_lower';
				}
			}
		}

		// Extra images: the variation's own image first, then the product gallery.
		$gallery = array();
		foreach ( array_slice( (array) $base->get_gallery_image_ids( 'edit' ), 0, 10 ) as $gid ) {
			$url = wp_get_attachment_url( (int) $gid );
			if ( $url && $url !== $image ) {
				$gallery[] = $url;
			}
		}
		if ( $parent && $parent->get_image_id( 'edit' ) && (int) $parent->get_image_id( 'edit' ) !== $image_id ) {
			array_unshift( $gallery, wp_get_attachment_url( (int) $parent->get_image_id( 'edit' ) ) );
		}
		$row['additional_image_link'] = array_values( array_unique( array_filter( $gallery ) ) );

		// Brand, GTIN, MPN.
		$brand = self::brand( $base, $ctx );
		if ( '' === $brand ) {
			$brand  = $ctx['site'];
			$warn[] = 'brand_fallback';
		}
		$row['brand'] = mb_substr( $brand, 0, 100 );
		$gtin         = self::gtin( $p, $parent );
		if ( '' !== $gtin ) {
			if ( self::valid_gtin( $gtin ) ) {
				$row['gtin'] = $gtin;
			} else {
				$warn[] = 'gtin_invalid';
			}
		}
		if ( $ctx['mpn'] && '' !== (string) $p->get_sku() ) {
			$row['mpn'] = mb_substr( (string) $p->get_sku(), 0, 100 );
		}

		// Categories.
		$row['google_product_category'] = self::gpc( $base, $ctx );
		if ( '' === $row['google_product_category'] ) {
			$warn[] = 'no_category';
		}
		$row['product_type'] = self::product_type( $base );

		// Attributes.
		foreach ( $ctx['attrs'] as $field => $names ) {
			$value = '';
			foreach ( $names as $name ) {
				$value = (string) $p->get_attribute( $name );
				if ( '' === $value && $parent ) {
					$value = (string) $parent->get_attribute( $name );
				}
				if ( '' !== $value ) {
					break;
				}
			}
			$value = self::text( $value );
			if ( 'gender' === $field ) {
				$value = self::gender( '' !== $value ? $value : (string) $base->get_meta( '_wc_facebook_gender' ) );
			} elseif ( 'age_group' === $field ) {
				$value = self::age_group( $value );
			}
			$row[ $field ] = mb_substr( $value, 0, 'color' === $field || 'material' === $field ? 200 : 100 );
		}
		if ( '' === $row['gender'] && $base->get_meta( '_wc_facebook_gender' ) ) {
			$row['gender'] = self::gender( (string) $base->get_meta( '_wc_facebook_gender' ) );
		}

		if ( $p->managing_stock() && null !== $p->get_stock_quantity() ) {
			$row['quantity_to_sell_on_facebook'] = (string) max( 0, (int) $p->get_stock_quantity() );
		}
		if ( $ctx['shipping'] ) {
			$row['shipping'] = $ctx['shipping'];
		}
		$weight = (string) $p->get_weight();
		if ( '' === $weight && $parent ) {
			$weight = (string) $parent->get_weight();
		}
		if ( '' !== $weight && (float) $weight > 0 ) {
			$row['shipping_weight'] = wc_format_decimal( $weight ) . ' ' . $ctx['weight'];
		}
		/**
		 * One catalog row before it is written.
		 *
		 * @param array            $row    Row (column => value; additional_image_link is a list; shipping a list of rates).
		 * @param \WC_Product      $p      Product or variation.
		 * @param \WC_Product|null $parent Parent of a variation.
		 */
		$row = (array) apply_filters( 'cartnorm_cp_feed_row', $row, $p, $parent );
		return array( $row, array_values( array_unique( $warn ) ), $p->get_id() );
	}

	/**
	 * Plain text: shortcodes, tags and entities removed, spaces collapsed.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function text( $s ) {
		$s = strip_shortcodes( (string) $s );
		$s = preg_replace( '#<(script|style)[^>]*>.*?</\1>#si', ' ', $s );
		$s = preg_replace( '#<(br|/p|/li|/h\d|/div)[^>]*>#i', ' ', (string) $s );
		$s = html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$s = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $s );
		return trim( (string) preg_replace( '/\s+/u', ' ', (string) $s ) );
	}

	/**
	 * Price string "12.50 EUR".
	 *
	 * @param float $v   Amount.
	 * @param array $ctx Context.
	 * @return string
	 */
	public static function money( $v, array $ctx ) {
		return number_format( (float) $v, (int) $ctx['decimals'], '.', '' ) . ' ' . $ctx['currency'];
	}

	/**
	 * Brand of a product.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $ctx     Context.
	 * @return string
	 */
	public static function brand( \WC_Product $product, array $ctx ) {
		$src = $ctx['brand'];
		if ( 'fixed' === $src ) {
			return $ctx['brand_fix'];
		}
		if ( 0 === strpos( $src, 'attribute:' ) ) {
			$v = self::text( $product->get_attribute( substr( $src, 10 ) ) );
			return '' !== $v ? $v : $ctx['brand_fix'];
		}
		foreach ( array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand' ) as $tax ) {
			if ( taxonomy_exists( $tax ) ) {
				$terms = get_the_terms( $product->get_id(), $tax );
				if ( $terms && ! is_wp_error( $terms ) ) {
					return self::text( $terms[0]->name );
				}
			}
		}
		foreach ( array( 'pa_brand', 'brand', 'pa_marke', 'marke', 'pa_marque', 'marque' ) as $name ) {
			$v = self::text( $product->get_attribute( $name ) );
			if ( '' !== $v ) {
				return $v;
			}
		}
		return $ctx['brand_fix'];
	}

	/**
	 * GTIN: WooCommerce's own field, then fields of common GTIN plugins.
	 *
	 * @param \WC_Product      $p      Product or variation.
	 * @param \WC_Product|null $parent Parent.
	 * @return string Digits.
	 */
	public static function gtin( \WC_Product $p, $parent ) {
		$v = method_exists( $p, 'get_global_unique_id' ) ? (string) $p->get_global_unique_id( 'edit' ) : '';
		if ( '' === $v ) {
			foreach ( array( '_gtin', '_ean', '_wpm_gtin_code', 'hwp_product_gtin', 'hwp_var_gtin', '_alg_ean', '_ts_gtin', '_wpsso_product_gtin' ) as $key ) {
				$v = (string) $p->get_meta( $key );
				if ( '' !== $v ) {
					break;
				}
			}
		}
		return preg_replace( '/[\s\-]/', '', $v );
	}

	/**
	 * GTIN-8/12/13/14 with a valid check digit.
	 *
	 * @param string $g GTIN.
	 * @return bool
	 */
	public static function valid_gtin( $g ) {
		if ( ! preg_match( '/^(\d{8}|\d{12}|\d{13}|\d{14})$/', $g ) ) {
			return false;
		}
		$digits = str_split( str_pad( $g, 14, '0', STR_PAD_LEFT ) );
		$check  = (int) array_pop( $digits );
		$sum    = 0;
		foreach ( $digits as $i => $d ) {
			$sum += (int) $d * ( 0 === $i % 2 ? 3 : 1 );
		}
		return ( 10 - $sum % 10 ) % 10 === $check;
	}

	/**
	 * Google product category: product, its categories (nearest first, then parents), the shop default.
	 * Values set in the official Meta plugin are used too.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $ctx     Context (cache).
	 * @return string Numeric ID.
	 */
	public static function gpc( \WC_Product $product, array &$ctx ) {
		$own = preg_replace( '/\D/', '', (string) $product->get_meta( '_wc_facebook_google_product_category' ) );
		if ( '' !== $own ) {
			return $own;
		}
		$terms = get_the_terms( $product->get_id(), 'product_cat' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			// Deepest categories first.
			usort(
				$terms,
				function ( $a, $b ) {
					return count( get_ancestors( $b->term_id, 'product_cat' ) ) - count( get_ancestors( $a->term_id, 'product_cat' ) );
				}
			);
			foreach ( $terms as $term ) {
				foreach ( array_merge( array( $term->term_id ), get_ancestors( $term->term_id, 'product_cat' ) ) as $tid ) {
					if ( ! isset( $ctx['gpc_cache'][ $tid ] ) ) {
						$v = (string) get_term_meta( $tid, self::TERM_GPC, true );
						if ( '' === $v ) {
							$v = (string) get_term_meta( $tid, '_wc_facebook_google_product_category', true );
						}
						$ctx['gpc_cache'][ $tid ] = preg_replace( '/\D/', '', $v );
					}
					if ( '' !== $ctx['gpc_cache'][ $tid ] ) {
						return $ctx['gpc_cache'][ $tid ];
					}
				}
			}
		}
		return $ctx['gpc'];
	}

	/**
	 * Category path "Clothing > Shirts" (deepest category).
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function product_type( \WC_Product $product ) {
		$terms = get_the_terms( $product->get_id(), 'product_cat' );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return '';
		}
		$best = null;
		$len  = -1;
		foreach ( $terms as $t ) {
			$n = count( get_ancestors( $t->term_id, 'product_cat' ) );
			if ( $n > $len ) {
				$best = $t;
				$len  = $n;
			}
		}
		$names = array();
		foreach ( array_reverse( get_ancestors( $best->term_id, 'product_cat' ) ) as $aid ) {
			$a = get_term( $aid, 'product_cat' );
			if ( $a && ! is_wp_error( $a ) ) {
				$names[] = self::text( $a->name );
			}
		}
		$names[] = self::text( $best->name );
		return mb_substr( implode( ' > ', $names ), 0, 750 );
	}

	/**
	 * Which attributes hold color, size and so on (setting, else recognised by name in several languages).
	 *
	 * @param array $s Settings.
	 * @return array field => list of attribute names.
	 */
	public static function attribute_map( array $s ) {
		$patterns = array(
			'color'     => '/colou?r|farbe|couleur|colore|kolor|колір|цвет|barva|f[aä]rg|farve|v[aä]ri|kleur/iu',
			'size'      => '/size|gr[oö](ss|ß)e|taille|taglia|rozmiar|розмір|размер|talla|maat|storlek|st[oø]rrelse|velikost|koko/iu',
			'material'  => '/material|stoff|mati[eè]re|materiale|матеріал|материал|tworzywo/iu',
			'pattern'   => '/pattern|muster|motif|wz[oó]r|візерунок|узор|patroon/iu',
			'gender'    => '/gender|geschlecht|genre|sesso|p[lł]e[cć]|стать|пол$/iu',
			'age_group' => '/age.?group|altersgruppe|tranche.?d.?[aâ]ge|grupa.?wiekowa/iu',
		);
		$taxonomies = function_exists( 'wc_get_attribute_taxonomies' ) ? wc_get_attribute_taxonomies() : array();
		$out        = array();
		foreach ( $patterns as $field => $re ) {
			$set = isset( $s[ 'attr_' . $field ] ) ? sanitize_title( (string) $s[ 'attr_' . $field ] ) : '';
			if ( '' !== $set ) {
				$out[ $field ] = array( 0 === strpos( $set, 'pa_' ) ? $set : 'pa_' . $set, $set );
				continue;
			}
			$names = array();
			foreach ( $taxonomies as $tax ) {
				if ( preg_match( $re, $tax->attribute_name ) || preg_match( $re, $tax->attribute_label ) ) {
					$names[] = 'pa_' . $tax->attribute_name;
				}
			}
			$names[]       = $field; // Custom (local) attribute with the English name.
			$out[ $field ] = array_values( array_unique( $names ) );
		}
		return $out;
	}

	/**
	 * Gender in Meta's words.
	 *
	 * @param string $v Value.
	 * @return string female | male | unisex | ''.
	 */
	public static function gender( $v ) {
		$v = mb_strtolower( trim( $v ), 'UTF-8' );
		if ( '' === $v ) {
			return '';
		}
		if ( preg_match( '/unisex|uni/u', $v ) ) {
			return 'unisex';
		}
		if ( preg_match( '/female|wom[ae]n|lad(y|ies)|girl|damen|frau|femme|donna|kobiet|damsk|жін|жен|dame/u', $v ) ) {
			return 'female';
		}
		if ( preg_match( '/\bmale|\bm[ae]n\b|boy|herren|mann|homme|uomo|m[eę]żczy|męsk|чол|муж|heren/u', $v ) ) {
			return 'male';
		}
		return '';
	}

	/**
	 * Age group in Meta's words.
	 *
	 * @param string $v Value.
	 * @return string
	 */
	public static function age_group( $v ) {
		$v   = mb_strtolower( trim( $v ), 'UTF-8' );
		$map = array(
			'newborn'  => '/newborn|neugeboren|nouveau-n/u',
			'infant'   => '/infant|baby|säugling|bébé/u',
			'toddler'  => '/toddler|kleinkind/u',
			'kids'     => '/kid|child|kinder|enfant|bambin|dzieci|дит|дет/u',
			'teen'     => '/teen|jugend|ado/u',
			'all ages' => '/all ages|alle/u',
			'adult'    => '/adult|erwachsen|doros|дорос|взросл/u',
		);
		foreach ( $map as $out => $re ) {
			if ( preg_match( $re, $v ) ) {
				return $out;
			}
		}
		return '';
	}

	/**
	 * Shipping rates per country from the shop's zones: the cheapest flat rate (fixed cost) or free
	 * shipping without conditions. Rates with formulas or conditions are skipped (Meta needs one price).
	 *
	 * @return array List of [country, service, price string].
	 */
	public static function shipping_rates() {
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return array();
		}
		$best     = array();
		$currency = get_woocommerce_currency();
		foreach ( \WC_Shipping_Zones::get_zones() as $zone_data ) {
			$zone      = new \WC_Shipping_Zone( $zone_data['id'] );
			$countries = array();
			foreach ( $zone->get_zone_locations() as $loc ) {
				if ( 'country' === $loc->type ) {
					$countries[] = $loc->code;
				} elseif ( 'state' === $loc->type ) {
					$countries[] = strtok( $loc->code, ':' );
				}
			}
			$cost = null;
			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				if ( 'free_shipping' === $method->id && '' === (string) $method->get_option( 'requires', '' ) ) {
					$c = 0.0;
				} elseif ( 'flat_rate' === $method->id && is_numeric( trim( (string) $method->get_option( 'cost', '' ) ) ) ) {
					$c = (float) $method->get_option( 'cost' );
				} else {
					continue;
				}
				$cost = null === $cost ? $c : min( $cost, $c );
			}
			if ( null === $cost ) {
				continue;
			}
			foreach ( array_unique( $countries ) as $cc ) {
				if ( ! isset( $best[ $cc ] ) || $cost < $best[ $cc ] ) {
					$best[ $cc ] = $cost;
				}
			}
		}
		$out = array();
		foreach ( array_slice( $best, 0, 100, true ) as $cc => $cost ) {
			$out[] = array( $cc, 'Standard', number_format( $cost, wc_get_price_decimals(), '.', '' ) . ' ' . $currency );
		}
		return $out;
	}

	/**
	 * SKUs used by more than one product (only matters when the catalog ID is the SKU).
	 *
	 * @return array sku => true
	 */
	public static function duplicate_skus() {
		if ( 'sku' !== Settings::get( 'id_format' ) ) {
			return array();
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one grouped query per feed run.
		$rows = $wpdb->get_col( "SELECT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_status = 'publish' AND p.post_type IN ('product','product_variation') WHERE pm.meta_key = '_sku' AND pm.meta_value <> '' GROUP BY pm.meta_value HAVING COUNT(*) > 1 LIMIT 1000" );
		return array_fill_keys( array_map( 'strval', (array) $rows ), true );
	}
}
