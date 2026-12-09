<?php
/**
 * Serves feed files at ?cartnorm_cp_feed={feed}-{secret} (the file is read from disk, nothing is generated
 * per request) and remembers when Meta fetched it, so the shop can see that the catalog really updates.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Feed;

defined( 'ABSPATH' ) || exit;

/**
 * Endpoint.
 */
final class Endpoint {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_serve' ), 1 );
	}

	/**
	 * Is this a request from Meta's crawler?
	 *
	 * @param string $ua User agent.
	 * @return bool
	 */
	public static function is_meta( $ua ) {
		return (bool) preg_match( '/facebookexternalhit|facebot|meta-externalagent|facebookcatalog|facebookplatform/i', (string) $ua );
	}

	/**
	 * Serve the file when the request asks for it.
	 */
	public static function maybe_serve() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public feed URL protected by its secret.
		if ( ! isset( $_GET['cartnorm_cp_feed'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$param = sanitize_text_field( wp_unslash( $_GET['cartnorm_cp_feed'] ) );
		$pos   = strrpos( $param, '-' );
		$id    = false === $pos ? '' : substr( $param, 0, $pos );
		$tok   = false === $pos ? '' : substr( $param, $pos + 1 );
		$feed  = '' !== $id ? Builder::feed( $id ) : null;
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( ! $feed || ! hash_equals( Builder::token(), $tok ) ) {
			status_header( 404 );
			exit;
		}
		$file = Builder::file( $feed );
		$ua   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		self::log( $id, $ua, is_file( $file ) );
		if ( ! is_file( $file ) ) {
			// First build still running (or never ran): ask to come back, start a build.
			if ( ! Builder::running( $id ) ) {
				Builder::start( $id );
			}
			status_header( 503 );
			header( 'Retry-After: 600' );
			exit;
		}
		$mtime = (int) filemtime( $file );
		header( 'Content-Type: ' . ( 'csv' === $feed['format'] ? 'text/csv' : 'application/xml' ) . '; charset=utf-8' );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
		header( 'Content-Disposition: inline; filename="catalog-' . $id . '.' . $feed['format'] . '"' );
		$since = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ? strtotime( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) ) : false;
		if ( $since && $since >= $mtime ) {
			status_header( 304 );
			exit;
		}
		status_header( 200 );
		header( 'Content-Length: ' . filesize( $file ) );
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === $_SERVER['REQUEST_METHOD'] ) {
			exit;
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a large file.
		exit;
	}

	/**
	 * Remember fetches (Meta's separately).
	 *
	 * @param string $id    Feed.
	 * @param string $ua    User agent.
	 * @param bool   $ready File existed.
	 */
	private static function log( $id, $ua, $ready ) {
		$log = (array) get_option( 'cartnorm_cp_feed_fetch_' . $id, array() );
		$now = time();
		if ( self::is_meta( $ua ) ) {
			$log['meta']    = $now;
			$log['meta_ok'] = $ready;
			$log['meta_ua'] = mb_substr( $ua, 0, 120 );
		} else {
			$log['other'] = $now;
		}
		update_option( 'cartnorm_cp_feed_fetch_' . $id, $log, false );
	}
}
