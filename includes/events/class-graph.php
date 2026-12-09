<?php
/**
 * Minimal Graph API client for the Conversions API (POST /{pixel_id}/events) and the token check.
 * The shop's own token from Events Manager; no app of ours, nothing passes through our servers.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Graph.
 */
final class Graph {

	const VERSION = 'v26.0';

	/**
	 * Base URL (overridable for tests and proxies).
	 *
	 * @return string
	 */
	public static function base() {
		$base = defined( 'CARTNORM_CP_GRAPH_URL' ) ? (string) CARTNORM_CP_GRAPH_URL : 'https://graph.facebook.com';
		/**
		 * Graph API version used for the Conversions API.
		 *
		 * @param string $version e.g. v26.0.
		 */
		$version = (string) apply_filters( 'cartnorm_cp_graph_version', self::VERSION );
		return untrailingslashit( $base ) . '/' . $version;
	}

	/**
	 * Send events.
	 *
	 * @param string $pixel_id Pixel / dataset ID.
	 * @param string $token    Access token.
	 * @param array  $events   Events (max 1000).
	 * @param string $test     Test event code ('' = live).
	 * @return array [ ok(bool), transient(bool), code(int), message(string), received(int) ]
	 */
	public static function send( $pixel_id, $token, array $events, $test = '' ) {
		$body = array(
			'data'         => wp_json_encode( array_values( $events ) ),
			'access_token' => $token,
		);
		if ( '' !== $test ) {
			$body['test_event_code'] = $test;
		}
		$res = wp_remote_post(
			self::base() . '/' . rawurlencode( $pixel_id ) . '/events',
			array(
				'timeout' => 15,
				'body'    => $body,
			)
		);
		return self::parse( $res );
	}

	/**
	 * Check a token against a pixel (GET /{pixel_id}?fields=id,name).
	 *
	 * @param string $pixel_id Pixel ID.
	 * @param string $token    Token.
	 * @return array Same shape as send(); message = dataset name when ok.
	 */
	public static function check( $pixel_id, $token ) {
		// Token in a header, not in the URL (URLs end up in logs).
		$res = wp_remote_get(
			self::base() . '/' . rawurlencode( $pixel_id ) . '?fields=id,name',
			array(
				'timeout' => 10,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
		$r   = self::parse( $res );
		if ( $r['ok'] ) {
			$json         = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			$r['message'] = isset( $json['name'] ) ? (string) $json['name'] : '';
		}
		return $r;
	}

	/**
	 * Parse a response.
	 *
	 * @param array|\WP_Error $res Response.
	 * @return array
	 */
	private static function parse( $res ) {
		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'transient' => true, 'code' => 0, 'message' => $res->get_error_message(), 'received' => 0 );
		}
		$http = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $http >= 200 && $http < 300 && is_array( $json ) && ! isset( $json['error'] ) ) {
			return array( 'ok' => true, 'transient' => false, 'code' => 0, 'message' => '', 'received' => isset( $json['events_received'] ) ? (int) $json['events_received'] : 0 );
		}
		$err  = is_array( $json ) && isset( $json['error'] ) ? (array) $json['error'] : array();
		$code = isset( $err['code'] ) ? (int) $err['code'] : 0;
		// Transient: server errors, throttling (4, 17, 32, 613, 80004), unknown/temporary (1, 2) or flagged by Meta.
		$transient = $http >= 500 || in_array( $code, array( 1, 2, 4, 17, 32, 341, 613, 80004 ), true ) || ! empty( $err['is_transient'] );
		$msg       = isset( $err['message'] ) ? (string) $err['message'] : 'HTTP ' . $http;
		return array( 'ok' => false, 'transient' => $transient, 'code' => $code, 'message' => mb_substr( $msg, 0, 240 ), 'received' => 0 );
	}
}
