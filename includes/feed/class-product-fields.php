<?php
/**
 * Fields on WooCommerce screens: "leave out of the catalog" on products and variations, and the Google
 * product category on product categories (searchable list, inherited by subcategories and products).
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Feed;

defined( 'ABSPATH' ) || exit;

/**
 * Product_Fields.
 */
final class Product_Fields {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'product_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product' ) );
		add_action( 'woocommerce_variation_options', array( __CLASS__, 'variation_field' ), 20, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation' ), 10, 2 );
		add_action( 'product_cat_add_form_fields', array( __CLASS__, 'term_add' ) );
		add_action( 'product_cat_edit_form_fields', array( __CLASS__, 'term_edit' ) );
		add_action( 'created_product_cat', array( __CLASS__, 'term_save' ) );
		add_action( 'edited_product_cat', array( __CLASS__, 'term_save' ) );
		add_action( 'wp_ajax_cartnorm_cp_gpc', array( __CLASS__, 'ajax_search' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Product checkbox.
	 */
	public static function product_field() {
		echo '<div class="options_group">';
		wp_nonce_field( 'cartnorm_cp_product', 'cartnorm_cp_product_nonce' );
		woocommerce_wp_checkbox(
			array(
				'id'          => Item::META_EXCLUDE,
				'label'       => __( 'Meta catalog', 'cartnorm-catalog-pixel' ),
				'description' => __( 'Leave this product out of the catalog feed', 'cartnorm-catalog-pixel' ),
			)
		);
		echo '</div>';
	}

	/**
	 * Save product checkbox (own nonce and capability checked first).
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function save_product( $product ) {
		if ( ! isset( $_POST['cartnorm_cp_product_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cartnorm_cp_product_nonce'] ) ), 'cartnorm_cp_product' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $product->get_id() ) ) {
			return;
		}
		$product->update_meta_data( Item::META_EXCLUDE, isset( $_POST[ Item::META_EXCLUDE ] ) ? 'yes' : 'no' );
	}

	/**
	 * Variation checkbox.
	 *
	 * @param int      $loop      Index.
	 * @param array    $data      Data.
	 * @param \WP_Post $variation Variation post.
	 */
	public static function variation_field( $loop, $data, $variation ) {
		$checked = 'yes' === get_post_meta( $variation->ID, Item::META_EXCLUDE, true );
		printf( '<input type="hidden" name="cartnorm_cp_variation_nonce[%1$d]" value="%2$s" />', (int) $loop, esc_attr( wp_create_nonce( 'cartnorm_cp_variation' ) ) );
		printf(
			'<label class="tips" data-tip="%1$s"><input type="checkbox" name="%2$s[%3$d]" value="1" %4$s /> %5$s</label>',
			esc_attr__( 'Leave this variation out of the Meta catalog feed', 'cartnorm-catalog-pixel' ),
			esc_attr( Item::META_EXCLUDE ),
			(int) $loop,
			checked( $checked, true, false ),
			esc_html__( 'Not in Meta catalog', 'cartnorm-catalog-pixel' )
		);
	}

	/**
	 * Save variation checkbox (own nonce and capability checked first).
	 *
	 * @param \WC_Product_Variation $variation Variation.
	 * @param int                   $i         Index.
	 */
	public static function save_variation( $variation, $i ) {
		$i = absint( $i );
		if ( ! isset( $_POST['cartnorm_cp_variation_nonce'][ $i ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cartnorm_cp_variation_nonce'][ $i ] ) ), 'cartnorm_cp_variation' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $variation->get_parent_id() ) ) {
			return;
		}
		$variation->update_meta_data( Item::META_EXCLUDE, isset( $_POST[ Item::META_EXCLUDE ][ $i ] ) ? 'yes' : 'no' );
	}

	/**
	 * Label of a category ID from the taxonomy list.
	 *
	 * @param string $id ID.
	 * @return string
	 */
	public static function gpc_label( $id ) {
		$id = preg_replace( '/\D/', '', (string) $id );
		if ( '' === $id ) {
			return '';
		}
		foreach ( self::taxonomy() as $row ) {
			if ( $row[0] === $id ) {
				return $row[1];
			}
		}
		return '';
	}

	/**
	 * Google product taxonomy (ID, path).
	 *
	 * @return array
	 */
	public static function taxonomy() {
		static $rows = null;
		if ( null !== $rows ) {
			return $rows;
		}
		$rows = array();
		$file = CARTNORM_CP_DIR . 'data/google-product-taxonomy.txt';
		if ( ! is_readable( $file ) ) {
			return $rows;
		}
		foreach ( (array) file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
			if ( '#' === $line[0] ) {
				continue;
			}
			$parts = explode( ' - ', $line, 2 );
			if ( 2 === count( $parts ) ) {
				$rows[] = array( trim( $parts[0] ), trim( $parts[1] ) );
			}
		}
		return $rows;
	}

	/**
	 * Field markup.
	 *
	 * @param string $value Current ID.
	 */
	private static function gpc_input( $value ) {
		$label = self::gpc_label( $value );
		printf(
			'<span class="cartnorm-cp-gpc"><input type="hidden" name="cartnorm_cp_gpc" class="cartnorm-cp-gpc-id" value="%1$s" /><input type="text" class="cartnorm-cp-gpc-search regular-text" value="%2$s" placeholder="%3$s" autocomplete="off" /><span class="cartnorm-cp-gpc-list" role="listbox"></span></span>',
			esc_attr( $value ),
			esc_attr( '' !== $label ? $value . ' – ' . $label : $value ),
			esc_attr__( 'Type to search, e.g. "shirts"', 'cartnorm-catalog-pixel' )
		);
		wp_nonce_field( 'cartnorm_cp_gpc_term', 'cartnorm_cp_gpc_nonce', false );
	}

	/**
	 * Add-category screen.
	 */
	public static function term_add() {
		echo '<div class="form-field"><label>' . esc_html__( 'Google product category (Meta catalog)', 'cartnorm-catalog-pixel' ) . '</label>';
		self::gpc_input( '' );
		echo '<p>' . esc_html__( 'Used for products in this category and its subcategories, unless they set their own.', 'cartnorm-catalog-pixel' ) . '</p></div>';
	}

	/**
	 * Edit-category screen.
	 *
	 * @param \WP_Term $term Term.
	 */
	public static function term_edit( $term ) {
		$value = (string) get_term_meta( $term->term_id, Item::TERM_GPC, true );
		if ( '' === $value ) {
			$value = (string) get_term_meta( $term->term_id, '_wc_facebook_google_product_category', true );
		}
		echo '<tr class="form-field"><th scope="row"><label>' . esc_html__( 'Google product category (Meta catalog)', 'cartnorm-catalog-pixel' ) . '</label></th><td>';
		self::gpc_input( $value );
		$inherited = '' === $value ? self::inherited( $term->term_id ) : '';
		if ( '' !== $inherited ) {
			/* translators: %s: category from a parent category */
			echo '<p class="description">' . esc_html( sprintf( __( 'Inherited from a parent category: %s', 'cartnorm-catalog-pixel' ), $inherited . ' – ' . self::gpc_label( $inherited ) ) ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Used for products in this category and its subcategories, unless they set their own.', 'cartnorm-catalog-pixel' ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Category set on a parent.
	 *
	 * @param int $term_id Term.
	 * @return string
	 */
	private static function inherited( $term_id ) {
		foreach ( get_ancestors( $term_id, 'product_cat' ) as $aid ) {
			$v = (string) get_term_meta( $aid, Item::TERM_GPC, true );
			if ( '' !== $v ) {
				return $v;
			}
		}
		return '';
	}

	/**
	 * Save category field.
	 *
	 * @param int $term_id Term.
	 */
	public static function term_save( $term_id ) {
		if ( ! isset( $_POST['cartnorm_cp_gpc_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cartnorm_cp_gpc_nonce'] ) ), 'cartnorm_cp_gpc_term' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_product_terms' ) ) {
			return;
		}
		$v = isset( $_POST['cartnorm_cp_gpc'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['cartnorm_cp_gpc'] ) ) ) : '';
		if ( '' === $v ) {
			delete_term_meta( $term_id, Item::TERM_GPC );
		} else {
			update_term_meta( $term_id, Item::TERM_GPC, $v );
		}
	}

	/**
	 * Search the taxonomy (admin AJAX).
	 */
	public static function ajax_search() {
		check_ajax_referer( 'cartnorm_cp_gpc_search', 'nonce' );
		if ( ! current_user_can( 'manage_product_terms' ) ) {
			wp_send_json_error( null, 403 );
		}
		$q = isset( $_GET['q'] ) ? mb_strtolower( sanitize_text_field( wp_unslash( $_GET['q'] ) ), 'UTF-8' ) : '';
		wp_send_json_success( self::search( $q ) );
	}

	/**
	 * Matches for a query: by ID, or all words in the path (leaf matches first).
	 *
	 * @param string $q Query.
	 * @return array List of { id, label }.
	 */
	public static function search( $q ) {
		$q = trim( mb_strtolower( (string) $q, 'UTF-8' ) );
		if ( mb_strlen( $q ) < 2 ) {
			return array();
		}
		$words = array_filter( preg_split( '/\s+/u', $q ) );
		$hits  = array();
		foreach ( self::taxonomy() as $row ) {
			if ( ctype_digit( $q ) ) {
				if ( 0 === strpos( $row[0], $q ) ) {
					$hits[] = array( 0, $row );
				}
				continue;
			}
			$path = mb_strtolower( $row[1], 'UTF-8' );
			$ok   = true;
			foreach ( $words as $w ) {
				if ( false === mb_strpos( $path, $w ) ) {
					$ok = false;
					break;
				}
			}
			if ( $ok ) {
				$leaf   = mb_strtolower( (string) substr( strrchr( ' > ' . $row[1], '>' ), 1 ), 'UTF-8' );
				$score  = false !== mb_strpos( $leaf, $words[0] ) ? 0 : 1;
				$hits[] = array( $score * 100 + substr_count( $row[1], '>' ), $row );
			}
		}
		usort(
			$hits,
			function ( $a, $b ) {
				return $a[0] - $b[0];
			}
		);
		$out = array();
		foreach ( array_slice( $hits, 0, 25 ) as $h ) {
			$out[] = array(
				'id'    => $h[1][0],
				'label' => $h[1][1],
			);
		}
		return $out;
	}

	/**
	 * Script for the category search (category screens and our settings screen).
	 *
	 * @param string $hook Screen hook.
	 */
	public static function assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$ours   = $screen && ( 'edit-product_cat' === $screen->id || false !== strpos( (string) $screen->id, 'cartnorm-catalog-pixel' ) );
		if ( ! $ours ) {
			return;
		}
		wp_enqueue_script( 'cartnorm-cp-gpc', CARTNORM_CP_URL . 'assets/js/gpc.js', array(), CARTNORM_CP_VERSION, true );
		wp_add_inline_script(
			'cartnorm-cp-gpc',
			'window.cartnormCpGpc = ' . wp_json_encode(
				array(
					'url'   => admin_url( 'admin-ajax.php' ),
					'nonce' => wp_create_nonce( 'cartnorm_cp_gpc_search' ),
				)
			) . ';',
			'before'
		);
		wp_enqueue_style( 'cartnorm-cp-admin', CARTNORM_CP_URL . 'assets/css/admin.css', array(), CARTNORM_CP_VERSION );
	}
}
