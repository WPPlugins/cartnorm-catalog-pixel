<?php
/**
 * Feed file formats: XML (RSS 2.0 with the g: namespace) and CSV. One field per line in XML (Meta rejects
 * lines over 5 MB), UTF-8, characters XML does not allow are removed.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Feed;

defined( 'ABSPATH' ) || exit;

/**
 * Writer.
 */
final class Writer {

	/**
	 * Fields written without the g: prefix in XML (Meta's own fields).
	 */
	const PLAIN = array( 'additional_image_link', 'quantity_to_sell_on_facebook', 'status', 'override', 'rich_text_description', 'internal_label', 'fb_product_category' );

	/**
	 * File start.
	 *
	 * @param string $format  xml | csv.
	 * @param array  $columns Columns.
	 * @param string $title   Channel title.
	 * @return string
	 */
	public static function header( $format, array $columns, $title = '' ) {
		if ( 'csv' === $format ) {
			return self::csv_line( $columns );
		}
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<rss xmlns:g="http://base.google.com/ns/1.0" version="2.0">' . "\n<channel>\n"
			. '<title>' . self::x( '' !== $title ? $title : get_bloginfo( 'name' ) ) . "</title>\n"
			. '<link>' . self::x( home_url( '/' ) ) . "</link>\n"
			. '<description>' . self::x( 'Product catalog' ) . "</description>\n";
	}

	/**
	 * File end.
	 *
	 * @param string $format Format.
	 * @return string
	 */
	public static function footer( $format ) {
		return 'csv' === $format ? '' : "</channel>\n</rss>\n";
	}

	/**
	 * One item.
	 *
	 * @param string $format  Format.
	 * @param array  $columns Columns.
	 * @param array  $row     Row.
	 * @return string
	 */
	public static function row( $format, array $columns, array $row ) {
		if ( 'csv' === $format ) {
			$values = array();
			foreach ( $columns as $c ) {
				$v = isset( $row[ $c ] ) ? $row[ $c ] : '';
				if ( 'shipping' === $c && is_array( $v ) ) {
					$v = implode(
						',',
						array_map(
							function ( $r ) {
								return $r[0] . '::' . $r[1] . ':' . $r[2];
							},
							$v
						)
					);
				} elseif ( is_array( $v ) ) {
					$v = implode( ',', $v );
				}
				$values[] = (string) $v;
			}
			return self::csv_line( $values );
		}
		$out    = "<item>\n";
		$nested = array();
		foreach ( $columns as $c ) {
			$v = isset( $row[ $c ] ) ? $row[ $c ] : '';
			if ( '' === $v || array() === $v ) {
				continue;
			}
			if ( false !== strpos( $c, '.' ) ) {
				// Nested field written as <parent><child>…</child></parent> (e.g. unit_price.value).
				list( $parent, $child )       = explode( '.', $c, 2 );
				$nested[ $parent ][ $child ] = (string) $v;
				continue;
			}
			$tag = in_array( $c, self::PLAIN, true ) ? $c : 'g:' . $c;
			if ( 'shipping' === $c && is_array( $v ) ) {
				foreach ( $v as $r ) {
					$out .= '<g:shipping><g:country>' . self::x( $r[0] ) . '</g:country><g:service>' . self::x( $r[1] ) . '</g:service><g:price>' . self::x( $r[2] ) . "</g:price></g:shipping>\n";
				}
				continue;
			}
			foreach ( (array) $v as $one ) {
				$out .= '<' . $tag . '>' . self::x( (string) $one ) . '</' . $tag . ">\n";
			}
		}
		foreach ( $nested as $parent => $children ) {
			$out .= '<' . $parent . '>';
			foreach ( $children as $child => $v ) {
				$out .= '<' . $child . '>' . self::x( $v ) . '</' . $child . '>';
			}
			$out .= '</' . $parent . ">\n";
		}
		return $out . "</item>\n";
	}

	/**
	 * Escape text for XML (and drop characters XML 1.0 does not allow).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function x( $s ) {
		$s = wp_check_invalid_utf8( (string) $s, true ); // Repair instead of dropping the whole field.
		$s = preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $s );
		return htmlspecialchars( (string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * One CSV line (RFC 4180 quoting).
	 *
	 * @param array $values Values.
	 * @return string
	 */
	public static function csv_line( array $values ) {
		$cells = array();
		foreach ( $values as $v ) {
			$v       = str_replace( array( "\r\n", "\r", "\n" ), ' ', (string) $v );
			$cells[] = preg_match( '/[",\s;]/', $v ) ? '"' . str_replace( '"', '""', $v ) . '"' : $v;
		}
		return implode( ',', $cells ) . "\n";
	}
}
