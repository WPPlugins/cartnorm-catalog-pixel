<?php
/**
 * Builds Conversions API events and puts them in the queue — one per pixel. Values (price, currency,
 * products) always come from the shop's own data, never from the browser.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Events;

use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Server.
 */
final class Server {

	/**
	 * Pixels to send to (Pro can add more).
	 *
	 * @return string[]
	 */
	public static function pixels() {
		$ids = array_filter( array( (string) Settings::get( 'pixel_id' ) ) );
		/**
		 * Pixel (dataset) IDs that receive events.
		 *
		 * @param string[] $ids IDs.
		 */
		$ids = (array) apply_filters( 'cartnorm_cp_pixel_ids', $ids );
		return array_values( array_unique( array_filter( array_map( 'strval', $ids ), array( __CLASS__, 'valid_pixel' ) ) ) );
	}

	/**
	 * Pixel ID format (digits).
	 *
	 * @param string $id ID.
	 * @return bool
	 */
	public static function valid_pixel( $id ) {
		return (bool) preg_match( '/^\d{8,20}$/', (string) $id );
	}

	/**
	 * Is sending from the server possible and switched on?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === Settings::get( 'capi_enabled' ) && '' !== Settings::token() && array() !== self::pixels();
	}

	/**
	 * Queue one event for every pixel.
	 *
	 * @param string $name        Event name.
	 * @param string $event_id    Event ID (same as in the browser for deduplication).
	 * @param array  $custom_data custom_data.
	 * @param array  $user        Raw user values (see User_Data::build()).
	 * @param string $url         Page URL.
	 * @param int    $time        Event time (default now).
	 * @param string $src         Source hash for rate limiting (browser-reported events).
	 * @return int Number of pixels the event was queued for.
	 */
	public static function track( $name, $event_id, array $custom_data, array $user, $url = '', $time = 0, $src = '' ) {
		if ( ! self::enabled() || ! Settings::event_on( $name ) ) {
			return 0;
		}
		$event = array(
			'event_name'       => $name,
			'event_time'       => $time ? (int) $time : time(),
			'event_id'         => (string) $event_id,
			'action_source'    => 'website',
			'event_source_url' => '' !== $url ? esc_url_raw( $url ) : home_url( '/' ),
			'user_data'        => User_Data::build( $user ),
		);
		if ( $custom_data ) {
			$event['custom_data'] = $custom_data;
		}
		if ( 'yes' === Settings::get( 'ldu' ) ) {
			$event['data_processing_options']         = array( 'LDU' );
			$event['data_processing_options_country'] = 0;
			$event['data_processing_options_state']   = 0;
		}
		/**
		 * Server event before it is queued; return an empty value to skip it.
		 *
		 * @param array  $event Event.
		 * @param string $name  Event name.
		 */
		$event = apply_filters( 'cartnorm_cp_server_event', $event, $name );
		if ( ! is_array( $event ) || ! $event ) {
			return 0;
		}
		$n = 0;
		foreach ( self::pixels() as $pixel ) {
			$n += Queue::add( $pixel, $event, $src ) ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Event ID for something with an ID in this shop (order, user): unique per site, so two shops or a
	 * staging copy sending to the same pixel never collide, and the same in the browser and on the server.
	 *
	 * @param string $kind Kind (order, api, sub, trial, reg).
	 * @param int    $id   Object ID.
	 * @return string
	 */
	public static function site_id( $kind, $id ) {
		return $kind . '.' . substr( md5( get_current_blog_id() . '|' . home_url() ), 0, 6 ) . '.' . (int) $id;
	}

	/**
	 * A random event ID.
	 *
	 * @param string $prefix Prefix.
	 * @return string
	 */
	public static function new_id( $prefix = 'e' ) {
		return $prefix . '.' . str_replace( '-', '', wp_generate_uuid4() );
	}
}
