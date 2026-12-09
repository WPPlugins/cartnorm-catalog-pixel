<?php
/**
 * Settings (one option array) with safe defaults. The access token is kept in its own option that is not
 * autoloaded and never printed back in full.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel;

defined( 'ABSPATH' ) || exit;

/**
 * Settings.
 */
final class Settings {

	const OPTION       = 'cartnorm_cp_settings';
	const TOKEN_OPTION = 'cartnorm_cp_capi_token';

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'pixel_id'          => '',
			'test_event_code'   => '',
			'consent_source'    => 'auto',     // auto | wp_consent_api | complianz | cookieyes | borlabs | rcb | cookie.
			'consent_cookie'    => '',         // Cookie name that means "marketing allowed" (consent_source = cookie).
			'consent_service'   => 'facebook-pixel', // Service ID in Borlabs Cookie / Real Cookie Banner.
			'ldu'               => 'no',       // Limited Data Use for US states.
			'advanced_matching' => 'yes',      // Hashed email/phone/name in events (only with consent).
			'events'            => array( 'PageView', 'ViewContent', 'ViewCategory', 'AddToCart', 'InitiateCheckout', 'AddPaymentInfo', 'Purchase', 'Search', 'CompleteRegistration', 'Subscribe', 'StartTrial' ),
			'capi_enabled'      => 'yes',      // Send events from the server too (needs a token).
			'capi_pageview'     => 'no',       // PageView from the server: one more request per page view, not needed for ad optimisation.
			'track_admins'      => 'no',       // Track logged-in shop managers (always on while a test event code is set).
			'feed_enabled'      => 'yes',
			'feed_format'       => 'xml',      // xml | csv.
			'feed_schedule'     => 'hourly',   // hourly | twicedaily | daily.
			'id_format'         => 'id',       // id (product/variation ID) | sku (SKU, ID if empty) | legacy (format of the official plugin before 3.5.17).
			'brand_source'      => 'auto',     // auto (WooCommerce Brands, then a "brand" attribute) | attribute:{slug} | fixed.
			'brand_fixed'       => '',
			'mpn_source'        => 'sku',      // sku | none.
			'condition'         => 'new',
			'default_gpc'       => '',         // Google product category ID used when a product's categories have none.
			'exclude_out_of_stock' => 'no',
			'include_shipping'  => 'no',
			'attr_color'        => '',         // Attribute slug for color (auto-detected when empty).
			'attr_size'         => '',
			'attr_material'     => '',
			'attr_pattern'      => '',
			'attr_gender'       => '',
			'attr_age_group'    => '',
			'remove_data'       => 'no',
		);
	}

	/**
	 * All settings.
	 *
	 * @return array
	 */
	public static function all() {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
	}

	/**
	 * One setting (filterable).
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		/**
		 * Filter a setting.
		 *
		 * @param mixed  $value Value.
		 * @param string $key   Key.
		 */
		return apply_filters( 'cartnorm_cp_setting', isset( $all[ $key ] ) ? $all[ $key ] : null, $key );
	}

	/**
	 * Save some settings.
	 *
	 * @param array $values Key => value (already clean).
	 */
	public static function update( array $values ) {
		update_option( self::OPTION, array_merge( (array) get_option( self::OPTION, array() ), $values ) );
	}

	/**
	 * Conversions API access token.
	 *
	 * @return string
	 */
	public static function token() {
		if ( defined( 'CARTNORM_CP_CAPI_TOKEN' ) && is_string( CARTNORM_CP_CAPI_TOKEN ) ) {
			return CARTNORM_CP_CAPI_TOKEN; // Can be kept out of the database in wp-config.php.
		}
		return (string) get_option( self::TOKEN_OPTION, '' );
	}

	/**
	 * Save the token (not autoloaded).
	 *
	 * @param string $token Token.
	 */
	public static function set_token( $token ) {
		delete_option( self::TOKEN_OPTION );
		if ( '' !== $token ) {
			add_option( self::TOKEN_OPTION, $token, '', false );
		}
	}

	/**
	 * Token for display: only the last 4 characters.
	 *
	 * @return string
	 */
	public static function token_masked() {
		$t = self::token();
		return '' === $t ? '' : str_repeat( '•', 8 ) . substr( $t, -4 );
	}

	/**
	 * Is an event type switched on?
	 *
	 * @param string $name Event name.
	 * @return bool
	 */
	public static function event_on( $name ) {
		return in_array( $name, (array) self::get( 'events' ), true );
	}

	/**
	 * Tracking always waits for the visitor's marketing consent, wherever the shop is.
	 *
	 * @return bool
	 */
	public static function consent_required() {
		return true;
	}
}
