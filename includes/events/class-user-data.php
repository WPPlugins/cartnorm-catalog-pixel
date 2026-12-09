<?php
/**
 * Customer data for the Conversions API, normalised and hashed (SHA-256) as Meta requires. IP, browser,
 * fbp and fbc are sent unhashed (Meta's rule). Nothing is collected without consent where consent is needed.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Events;

use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * User_Data.
 */
final class User_Data {

	/**
	 * SHA-256 of a normalised value ('' stays '').
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function hash( $value ) {
		$value = (string) $value;
		return '' === $value ? '' : hash( 'sha256', $value );
	}

	/**
	 * Normalise: lower case, trimmed.
	 *
	 * @param string $v Value.
	 * @return string
	 */
	private static function lower( $v ) {
		return trim( mb_strtolower( (string) $v, 'UTF-8' ) );
	}

	/**
	 * Name: lower case, without punctuation (letters of every alphabet kept).
	 *
	 * @param string $v Name.
	 * @return string
	 */
	private static function name( $v ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[^\p{L}\p{M}\s]/u', '', self::lower( $v ) ) ) );
	}

	/**
	 * Phone: digits only, with the country calling code.
	 *
	 * @param string $phone   Phone.
	 * @param string $country ISO country.
	 * @return string
	 */
	public static function phone( $phone, $country = '' ) {
		$phone = trim( (string) $phone );
		if ( '' === $phone ) {
			return '';
		}
		$intl   = 0 === strpos( $phone, '+' ) || 0 === strpos( $phone, '00' );
		$digits = preg_replace( '/\D+/', '', $phone );
		if ( 0 === strpos( $phone, '00' ) ) {
			$digits = substr( $digits, 2 );
		}
		if ( ! $intl && '' !== $country && function_exists( 'WC' ) && WC()->countries ) {
			$code = preg_replace( '/\D/', '', (string) WC()->countries->get_country_calling_code( $country ) );
			// Without + or 00 the number is national, unless it already starts with the code and is long
			// enough to include it (an Italian mobile "393…" with 10 digits is national).
			$has_code = '' !== $code && 0 === strpos( $digits, $code ) && strlen( $digits ) >= 11 && '0' !== $digits[0];
			if ( '' !== $code && ! $has_code ) {
				$digits = $code . ltrim( $digits, '0' );
			}
		}
		return strlen( $digits ) >= 7 ? $digits : '';
	}

	/**
	 * Build user_data from known values.
	 *
	 * @param array $v email, phone, first, last, city, state, postcode, country, external_id, ip, ua, fbp, fbc.
	 * @return array
	 */
	public static function build( array $v ) {
		$v   = wp_parse_args( $v, array_fill_keys( array( 'email', 'phone', 'first', 'last', 'city', 'state', 'postcode', 'country', 'external_id', 'ip', 'ua', 'fbp', 'fbc' ), '' ) );
		$out = array();
		if ( 'yes' === Settings::get( 'advanced_matching' ) ) {
			$country = strtoupper( trim( (string) $v['country'] ) );
			$fields  = array(
				'em'      => is_email( trim( (string) $v['email'] ) ) ? self::lower( $v['email'] ) : '',
				'ph'      => self::phone( $v['phone'], $country ),
				'fn'      => self::name( $v['first'] ),
				'ln'      => self::name( $v['last'] ),
				'ct'      => preg_replace( '/[^\p{L}]/u', '', self::lower( $v['city'] ) ),
				'st'      => preg_replace( '/[^\p{L}0-9]/u', '', self::lower( $v['state'] ) ),
				'zp'      => 'US' === $country ? substr( preg_replace( '/[^0-9]/', '', (string) $v['postcode'] ), 0, 5 ) : preg_replace( '/[\s\-]+/', '', self::lower( $v['postcode'] ) ),
				'country' => strtolower( $country ),
			);
			foreach ( $fields as $k => $value ) {
				if ( '' !== $value ) {
					$out[ $k ] = array( self::hash( $value ) );
				}
			}
		}
		if ( '' !== (string) $v['external_id'] ) {
			$out['external_id'] = array( self::hash( (string) $v['external_id'] ) );
		}
		foreach ( array( 'ip' => 'client_ip_address', 'ua' => 'client_user_agent', 'fbp' => 'fbp', 'fbc' => 'fbc' ) as $k => $key ) {
			if ( '' !== (string) $v[ $k ] ) {
				$out[ $key ] = (string) $v[ $k ];
			}
		}
		return $out;
	}

	/**
	 * Values of the current request (visitor): IP, browser, fbp/fbc and — for a logged-in customer — contact data.
	 *
	 * @param int $user_id Logged-in user (0 = guest).
	 * @return array Raw values for build().
	 */
	public static function from_request( $user_id = 0 ) {
		$v = array(
			'ip'  => self::ip(),
			'ua'  => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 400 ) : '',
			'fbp' => self::cookie( '_fbp' ),
			'fbc' => self::fbc(),
		);
		if ( $user_id ) {
			$customer = new \WC_Customer( $user_id );
			$v       += array(
				'email'       => $customer->get_billing_email() ? $customer->get_billing_email() : $customer->get_email(),
				'phone'       => $customer->get_billing_phone(),
				'first'       => $customer->get_billing_first_name() ? $customer->get_billing_first_name() : $customer->get_first_name(),
				'last'        => $customer->get_billing_last_name() ? $customer->get_billing_last_name() : $customer->get_last_name(),
				'city'        => $customer->get_billing_city(),
				'state'       => $customer->get_billing_state(),
				'postcode'    => $customer->get_billing_postcode(),
				'country'     => $customer->get_billing_country(),
				'external_id' => 'u' . $user_id,
			);
		}
		return $v;
	}

	/**
	 * Values from an order (plus what was saved from the browser at checkout).
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function from_order( \WC_Order $order ) {
		$saved = (array) $order->get_meta( '_cartnorm_cp' );
		return array(
			'email'       => $order->get_billing_email(),
			'phone'       => $order->get_billing_phone(),
			'first'       => $order->get_billing_first_name(),
			'last'        => $order->get_billing_last_name(),
			'city'        => $order->get_billing_city(),
			'state'       => $order->get_billing_state(),
			'postcode'    => $order->get_billing_postcode(),
			'country'     => $order->get_billing_country(),
			'external_id' => $order->get_customer_id() ? 'u' . $order->get_customer_id() : ( $order->get_billing_email() ? 'e' . strtolower( trim( $order->get_billing_email() ) ) : '' ),
			'ip'          => $order->get_customer_ip_address() ? $order->get_customer_ip_address() : ( isset( $saved['ip'] ) ? $saved['ip'] : '' ),
			'ua'          => $order->get_customer_user_agent() ? $order->get_customer_user_agent() : ( isset( $saved['ua'] ) ? $saved['ua'] : '' ),
			'fbp'         => isset( $saved['fbp'] ) ? (string) $saved['fbp'] : '',
			'fbc'         => isset( $saved['fbc'] ) ? (string) $saved['fbc'] : '',
		);
	}

	/**
	 * Visitor IP (WooCommerce's detection, which respects trusted proxy headers).
	 *
	 * @return string
	 */
	public static function ip() {
		return class_exists( 'WC_Geolocation' ) ? (string) \WC_Geolocation::get_ip_address() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
	}

	/**
	 * A cookie value (fbp/fbc format check).
	 *
	 * @param string $name Cookie.
	 * @return string
	 */
	public static function cookie( $name ) {
		$v = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		return preg_match( '/^fb\.\d\.\d{10,13}\.[A-Za-z0-9_\-.]{1,500}$/', $v ) ? $v : '';
	}

	/**
	 * fbc: the _fbc cookie, or built from ?fbclid= on this request.
	 *
	 * @return string
	 */
	public static function fbc() {
		$c = self::cookie( '_fbc' );
		if ( '' !== $c ) {
			return $c;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only ad click id.
		$id = isset( $_GET['fbclid'] ) ? preg_replace( '/[^A-Za-z0-9_\-]/', '', sanitize_text_field( wp_unslash( $_GET['fbclid'] ) ) ) : '';
		return '' !== $id ? 'fb.1.' . (int) round( microtime( true ) * 1000 ) . '.' . substr( $id, 0, 500 ) : '';
	}
}
