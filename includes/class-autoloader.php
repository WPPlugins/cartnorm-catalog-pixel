<?php
/**
 * PSR-4-like autoloader: Cartnorm\CatalogPixel\Feed\Builder → includes/feed/class-builder.php.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel;

defined( 'ABSPATH' ) || exit;

/**
 * Autoloader.
 */
final class Autoloader {

	const PREFIX = 'Cartnorm\\CatalogPixel\\';

	/**
	 * Register.
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load a class.
	 *
	 * @param string $class Class name.
	 */
	public static function load( $class ) {
		if ( 0 !== strpos( $class, self::PREFIX ) ) {
			return;
		}
		$parts = explode( '\\', substr( $class, strlen( self::PREFIX ) ) );
		$name  = array_pop( $parts );
		$dir   = $parts ? strtolower( implode( '/', $parts ) ) . '/' : '';
		$slug  = strtolower( str_replace( '_', '-', $name ) );
		foreach ( array( 'class-', 'interface-', 'trait-' ) as $kind ) {
			$file = CARTNORM_CP_DIR . 'includes/' . $dir . $kind . $slug . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
				return;
			}
		}
	}
}
