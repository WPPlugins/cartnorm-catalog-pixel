<?php
/**
 * Consent on the server. The browser script asks the shop's cookie banner (WP Consent API, Borlabs Cookie,
 * Real Cookie Banner or a named cookie) and mirrors the answer into our own first-party cookie; the server
 * reads the WP Consent API directly when it is there, otherwise that mirror. Server events follow the same
 * answer as the browser, so nothing is sent from the server that the banner refused.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Consent;

use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Consent.
 */
final class Consent {

	const COOKIE = 'cartnorm_cp_consent';

	/**
	 * May we track this visitor (server side)?
	 *
	 * @return bool
	 */
	public static function allowed() {
		$source = (string) Settings::get( 'consent_source' );
		// Only an explicit "allow" stored by the visitor's own choice counts. Opt-out set-ups, where a banner
		// reports consent before the visitor has answered, never do.
		if ( ( 'auto' === $source || 'wp_consent_api' === $source ) && self::consent_api_active() ) {
			$allowed = self::consent_api_optin() && 'allow' === self::cookie( self::consent_api_prefix() . '_marketing' );
		} elseif ( ( 'auto' === $source || 'complianz' === $source ) && function_exists( 'cmplz_has_consent' ) ) {
			$allowed = 'allow' === self::cookie( 'cmplz_marketing' ) && 'dismissed' === self::cookie( 'cmplz_banner-status' );
		} elseif ( ( 'auto' === $source || 'cookieyes' === $source ) && isset( $_COOKIE['cookieyes-consent'] ) ) {
			$cky     = sanitize_text_field( wp_unslash( $_COOKIE['cookieyes-consent'] ) );
			$allowed = (bool) preg_match( '/(?:^|,)action:yes(?:,|$)/', $cky ) && (bool) preg_match( '/(?:^|,)advertisement:yes(?:,|$)/', $cky );
		} elseif ( 'cookie' === $source && '' !== (string) Settings::get( 'consent_cookie' ) ) {
			$allowed = self::truthy_cookie( (string) Settings::get( 'consent_cookie' ) );
		} else {
			$allowed = isset( $_COOKIE[ self::COOKIE ] ) && '1' === $_COOKIE[ self::COOKIE ];
		}
		/**
		 * Server-side consent for marketing tracking of the current visitor.
		 *
		 * @param bool $allowed Allowed.
		 */
		return (bool) apply_filters( 'cartnorm_cp_consent_allowed', $allowed );
	}

	/**
	 * A cookie's value, sanitized ('' when absent).
	 *
	 * @param string $name Cookie name.
	 * @return string
	 */
	private static function cookie( $name ) {
		return isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
	}

	/**
	 * Does the banner run the WP Consent API in opt-in mode? In opt-out mode it may report "allow" before the
	 * visitor answers, so it never counts as consent.
	 *
	 * @return bool
	 */
	public static function consent_api_optin() {
		return function_exists( 'wp_get_consent_type' ) && 'optin' === (string) wp_get_consent_type();
	}

	/**
	 * The WP Consent API's cookie prefix (wp_consent by default).
	 *
	 * @return string
	 */
	public static function consent_api_prefix() {
		$prefix = 'wp_consent';
		if ( class_exists( 'WP_CONSENT_API' ) && isset( \WP_CONSENT_API::$config ) && is_object( \WP_CONSENT_API::$config ) && method_exists( \WP_CONSENT_API::$config, 'consent_cookie_prefix' ) ) {
			$prefix = (string) \WP_CONSENT_API::$config->consent_cookie_prefix();
		}
		return '' !== $prefix ? $prefix : 'wp_consent';
	}

	/**
	 * Is a banner registered with the WP Consent API (otherwise wp_has_consent() would answer for nobody)?
	 *
	 * @return bool
	 */
	public static function consent_api_active() {
		return function_exists( 'wp_has_consent' ) && function_exists( 'wp_get_consent_type' ) && (bool) wp_get_consent_type();
	}

	/**
	 * Does a cookie mean "allowed"?
	 *
	 * @param string $name Cookie name.
	 * @return bool
	 */
	public static function truthy_cookie( $name ) {
		if ( ! isset( $_COOKIE[ $name ] ) ) {
			return false;
		}
		$v = strtolower( sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) );
		return '' !== $v && ! in_array( $v, array( '0', 'no', 'false', 'deny', 'denied', 'reject', 'rejected' ), true );
	}

	/**
	 * Which banner was found (for the setup and health screens).
	 *
	 * @return string wp_consent_api | complianz | cookieyes | borlabs | rcb | '' (none found).
	 */
	public static function detected() {
		if ( self::consent_api_active() ) {
			return 'wp_consent_api';
		}
		if ( function_exists( 'cmplz_has_consent' ) ) {
			return 'complianz';
		}
		if ( defined( 'CLI_VERSION' ) || defined( 'CKY_APP_ASSETS_URL' ) || class_exists( '\CookieYes\Lite\Includes\Cli' ) ) {
			return 'cookieyes';
		}
		if ( defined( 'BORLABS_COOKIE_VERSION' ) || class_exists( '\Borlabs\Cookie\System\Option\Option' ) || function_exists( 'BorlabsCookieHelper' ) ) {
			return 'borlabs';
		}
		if ( defined( 'RCB_VERSION' ) || function_exists( 'wp_rcb_consent_given' ) ) {
			return 'rcb';
		}
		return '';
	}

	/**
	 * Settings for the browser script.
	 *
	 * @return array
	 */
	public static function js_config() {
		return array(
			'required' => Settings::consent_required(),
			'source'   => (string) Settings::get( 'consent_source' ),
			'cookie'   => (string) Settings::get( 'consent_cookie' ),
			'service'  => (string) Settings::get( 'consent_service' ),
			'mirror'   => self::COOKIE,
		);
	}
}
