<?php
/**
 * Server event queue: events are stored (unique per pixel + event name + event id, so the same event is
 * never sent twice) and sent in the background in batches. Network errors and throttling are retried
 * with growing pauses; data errors are not. Personal data is removed from a row once it was sent; rows are
 * kept 7 days (sent) / 30 days (failed) as a short diagnostic log.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Events;

use Cartnorm\CatalogPixel\Install;
use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Queue.
 */
final class Queue {

	const HOOK_SEND    = 'cartnorm_cp_send';
	const HOOK_CLEANUP = 'cartnorm_cp_cleanup';
	const BATCH        = 500;
	const LOCK         = 'cartnorm_cp_send_lock';
	const STATUS       = 'cartnorm_cp_capi_status'; // Last result (health screen).

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::HOOK_SEND, array( __CLASS__, 'send' ) );
		add_action( self::HOOK_CLEANUP, array( __CLASS__, 'cleanup' ) );
		add_action( 'init', array( __CLASS__, 'schedule_cleanup' ) );
	}

	/**
	 * Daily cleanup job.
	 */
	public static function schedule_cleanup() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK_CLEANUP, array(), Install::AS_GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK_CLEANUP, array(), Install::AS_GROUP, true );
		}
	}

	/**
	 * Add an event (ignored when the same event was queued before).
	 *
	 * @param string $pixel_id Pixel.
	 * @param array  $event    Server event.
	 * @param string $src      Short hash of the reporting browser's address (browser-reported events only).
	 * @return bool Queued now.
	 */
	public static function add( $pixel_id, array $event, $src = '' ) {
		global $wpdb;
		if ( '' === (string) $pixel_id || empty( $event['event_name'] ) || empty( $event['event_id'] ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table; the UNIQUE key drops repeats.
		$n = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (pixel_id, event_name, event_id, payload, state, created_at, next_at, src) VALUES (%s, %s, %s, %s, %s, %d, %d, %s)',
				Install::queue_table(),
				(string) $pixel_id,
				substr( (string) $event['event_name'], 0, 40 ),
				substr( (string) $event['event_id'], 0, 64 ),
				wp_json_encode( $event ),
				'queued',
				time(),
				0,
				substr( (string) $src, 0, 12 )
			)
		);
		if ( 1 === (int) $n ) {
			self::kick();
			return true;
		}
		return false;
	}

	/**
	 * Make sure a send job is coming soon.
	 *
	 * @param int $delay Seconds.
	 */
	public static function kick( $delay = 5 ) {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		$next = as_next_scheduled_action( self::HOOK_SEND, array(), Install::AS_GROUP );
		if ( false === $next ) {
			as_schedule_single_action( time() + $delay, self::HOOK_SEND, array(), Install::AS_GROUP, true );
		} elseif ( is_int( $next ) && $next > time() + $delay + 30 ) {
			// A later run waits for events that are paused; new events must not wait for it.
			as_schedule_single_action( time() + $delay, self::HOOK_SEND, array(), Install::AS_GROUP, false );
		}
	}

	/**
	 * Send due events (one runner at a time).
	 *
	 * @return array Counts.
	 */
	public static function send() {
		global $wpdb;
		$counts = array( 'sent' => 0, 'failed' => 0, 'retry' => 0 );
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			if ( (int) get_option( self::LOCK ) > time() - 900 ) {
				return $counts; // Another runner is busy.
			}
			update_option( self::LOCK, time(), false ); // Stale lock.
		}
		try {
			self::expire();
			$token = Settings::token();
			$test  = (string) Settings::get( 'test_event_code' );
			$table = Install::queue_table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, pixel_id, payload, attempts FROM %i WHERE state = 'queued' AND next_at <= %d ORDER BY id ASC LIMIT %d", $table, time(), self::BATCH ) );
			if ( ! $rows ) {
				return $counts;
			}
			if ( '' === $token ) {
				self::status( false, 0, __( 'No Conversions API access token.', 'cartnorm-catalog-pixel' ) );
				return $counts; // Kept queued until a token is set (and dropped by the cleanup after 7 days).
			}
			$by_pixel = array();
			foreach ( $rows as $r ) {
				$by_pixel[ $r->pixel_id ][] = $r;
			}
			foreach ( $by_pixel as $pixel => $list ) {
				/**
				 * Access token for a pixel (an add-on can give each pixel its own token).
				 *
				 * @param string $token Token.
				 * @param string $pixel Pixel ID.
				 */
				$pixel_token = (string) apply_filters( 'cartnorm_cp_pixel_token', $token, (string) $pixel );
				if ( '' !== $pixel_token ) {
					$singles = 0;
					self::send_rows( (string) $pixel, $pixel_token, $test, $list, $counts, $singles );
				} else {
					/* translators: %s: pixel ID */
					self::status( false, 0, sprintf( __( 'No access token for pixel %s.', 'cartnorm-catalog-pixel' ), $pixel ), 'token' );
				}
			}
		} finally {
			delete_option( self::LOCK );
		}
		// More waiting? Continue soon.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$more = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE state = 'queued'", Install::queue_table() ) );
		if ( $more ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$next = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(next_at) FROM %i WHERE state = 'queued'", Install::queue_table() ) );
			self::kick( max( 5, $next - time() ) );
		}
		return $counts;
	}

	/**
	 * Send rows of one pixel; on a data error in a batch, retry them one by one to isolate the bad one.
	 *
	 * @param string $pixel  Pixel.
	 * @param string $token  Token.
	 * @param string $test   Test code.
	 * @param array  $rows   Rows.
	 * @param array  $counts  Counts (by reference).
	 * @param int    $singles Single-event requests made in this run (by reference; capped so a run stays short).
	 */
	private static function send_rows( $pixel, $token, $test, array $rows, array &$counts, &$singles ) {
		$events = array();
		foreach ( $rows as $r ) {
			$e = json_decode( $r->payload, true );
			if ( is_array( $e ) ) {
				$events[] = $e;
			}
		}
		$res = Graph::send( $pixel, $token, $events, $test );
		if ( $res['ok'] ) {
			self::mark_sent( $rows );
			$counts['sent'] += count( $rows );
			self::status( true, count( $rows ), '' );
			return;
		}
		if ( $res['transient'] ) {
			self::retry( $rows, $res['message'] );
			$counts['retry'] += count( $rows );
			self::status( false, 0, $res['message'] );
			return;
		}
		if ( 190 === $res['code'] || 102 === $res['code'] || 10 === $res['code'] || 200 === $res['code'] ) {
			// Token or permission problem: keep the events (with their data) until the token is fixed or they expire.
			self::retry( $rows, $res['message'], HOUR_IN_SECONDS, false );
			$counts['retry'] += count( $rows );
			self::status( false, 0, $res['message'], 'token' );
			return;
		}
		if ( count( $rows ) > 1 ) {
			foreach ( $rows as $r ) {
				if ( $singles >= 50 ) {
					self::retry( array( $r ), $res['message'], 60 ); // Isolated in a later run.
					continue;
				}
				++$singles;
				self::send_rows( $pixel, $token, $test, array( $r ), $counts, $singles );
			}
			return;
		}
		self::mark_failed( $rows, $res['message'] );
		++$counts['failed'];
		self::status( false, 0, $res['message'] );
	}

	/**
	 * Mark rows sent and remove the personal data from their payload.
	 *
	 * @param array $rows Rows.
	 */
	private static function mark_sent( array $rows ) {
		global $wpdb;
		foreach ( $rows as $r ) {
			$e = json_decode( $r->payload, true );
			if ( is_array( $e ) ) {
				unset( $e['user_data'] );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$wpdb->update( Install::queue_table(), array( 'state' => 'sent', 'sent_at' => time(), 'payload' => wp_json_encode( $e ), 'error' => '' ), array( 'id' => (int) $r->id ) );
		}
	}

	/**
	 * Retry later with a growing pause (up to 6 hours). Events are kept until Meta's 7-day limit
	 * (see expire()), so a long outage or a broken token loses nothing that can still be sent.
	 *
	 * @param array  $rows  Rows.
	 * @param string $error Error.
	 * @param int    $min   Minimum pause.
	 * @param bool   $count Count as an attempt (token problems do not grow the pause).
	 */
	private static function retry( array $rows, $error, $min = 0, $count = true ) {
		global $wpdb;
		foreach ( $rows as $r ) {
			$attempts = (int) $r->attempts + ( $count ? 1 : 0 );
			$pause    = max( $min, min( 6 * HOUR_IN_SECONDS, 60 * ( 2 ** min( 10, max( 1, $attempts ) ) ) ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$wpdb->update( Install::queue_table(), array( 'attempts' => $attempts, 'next_at' => time() + $pause, 'error' => mb_substr( (string) $error, 0, 250 ) ), array( 'id' => (int) $r->id ) );
		}
	}

	/**
	 * Mark rows failed (personal data removed).
	 *
	 * @param array  $rows  Rows.
	 * @param string $error Error.
	 */
	private static function mark_failed( array $rows, $error ) {
		global $wpdb;
		foreach ( $rows as $r ) {
			$e = json_decode( $r->payload, true );
			if ( is_array( $e ) ) {
				unset( $e['user_data'] );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$wpdb->update( Install::queue_table(), array( 'state' => 'failed', 'payload' => wp_json_encode( $e ), 'error' => mb_substr( (string) $error, 0, 250 ) ), array( 'id' => (int) $r->id ) );
		}
	}

	/**
	 * Remember the last result for the health screen.
	 *
	 * @param bool   $ok    OK.
	 * @param int    $n     Events sent.
	 * @param string $error Error.
	 * @param string $kind  '' | token.
	 */
	private static function status( $ok, $n, $error, $kind = '' ) {
		$s = (array) get_option( self::STATUS, array() );
		if ( $ok ) {
			$s['last_ok']   = time();
			$s['last_n']    = (int) $n;
			$s['error']     = '';
			$s['kind']      = '';
		} else {
			$s['last_error'] = time();
			$s['error']      = (string) $error;
			$s['kind']       = (string) $kind;
		}
		update_option( self::STATUS, $s, false );
	}

	/**
	 * Delete old rows; queued rows older than 7 days are dropped (Meta accepts events up to 7 days old).
	 */
	public static function cleanup() {
		global $wpdb;
		$t = Install::queue_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE state = 'sent' AND created_at < %d", $t, time() - 7 * DAY_IN_SECONDS ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE state = 'failed' AND created_at < %d", $t, time() - 30 * DAY_IN_SECONDS ) );
		// phpcs:enable
		self::expire();
	}

	/**
	 * Give up on events close to Meta's 7-day limit: one such event makes Meta reject the whole batch.
	 */
	public static function expire() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'failed', payload = '{}', error = %s WHERE state = 'queued' AND created_at < %d", Install::queue_table(), 'Older than 7 days, not accepted by Meta any more.', time() - 7 * DAY_IN_SECONDS + HOUR_IN_SECONDS ) );
	}

	/**
	 * Counts for the health screen (last 24 hours).
	 *
	 * @return array state => count
	 */
	public static function counts_24h() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, small admin query.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT state, COUNT(*) AS n FROM %i WHERE created_at >= %d GROUP BY state', Install::queue_table(), time() - DAY_IN_SECONDS ) );
		$out  = array( 'queued' => 0, 'sent' => 0, 'failed' => 0 );
		foreach ( (array) $rows as $r ) {
			$out[ $r->state ] = (int) $r->n;
		}
		return $out;
	}
}
