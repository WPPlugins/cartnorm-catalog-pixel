<?php
/**
 * Health checks for the overview screen and the support report: is the Pixel set, do server events go
 * through, is the consent banner found, is the catalog built and does Meta fetch it, is anything else
 * loading a second Pixel.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Admin;

use Cartnorm\CatalogPixel\Consent\Consent;
use Cartnorm\CatalogPixel\Events\Queue;
use Cartnorm\CatalogPixel\Events\Server;
use Cartnorm\CatalogPixel\Feed\Builder;
use Cartnorm\CatalogPixel\Install;
use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Health.
 */
final class Health {

	/**
	 * Plugins that also load a Meta Pixel.
	 *
	 * @return array plugin file => name
	 */
	public static function known_pixels() {
		return array(
			'facebook-for-woocommerce/facebook-for-woocommerce.php'     => 'Meta for WooCommerce',
			'official-facebook-pixel/facebook-for-wordpress.php'         => 'Meta Pixel for WordPress',
			'pixelyoursite/facebook-pixel-master.php'                   => 'PixelYourSite',
			'pixelyoursite-pro/pixelyoursite-pro.php'                   => 'PixelYourSite Pro',
			'woocommerce-google-adwords-conversion-tracking-tag/wgact.php' => 'Pixel Manager for WooCommerce',
			'facebook-conversion-pixel/facebook-conversion-pixel.php'   => 'Pixel Cat',
			'pixel-caffeine/pixel-caffeine.php'                         => 'Pixel Caffeine',
			'enhanced-e-commerce-for-woocommerce-store/enhanced-ecommerce-google-analytics.php' => 'Conversios',
		);
	}

	/**
	 * Active plugins that load another Pixel.
	 *
	 * @return array file => name
	 */
	public static function conflicts() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_intersect_key( self::known_pixels(), array_flip( $active ) );
	}

	/**
	 * Overdue background jobs of ours (WP-Cron / Action Scheduler not running?).
	 *
	 * @return int
	 */
	public static function overdue_jobs() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}
		$ids = as_get_scheduled_actions(
			array(
				'group'        => Install::AS_GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS ),
				'date_compare' => '<=',
				'per_page'     => 20,
			),
			'ids'
		);
		return count( (array) $ids );
	}

	/**
	 * All checks.
	 *
	 * @return array List of { status: ok|warn|todo|info, title, text, tab }.
	 */
	public static function checks() {
		$out   = array();
		$pixel = (string) Settings::get( 'pixel_id' );

		// Pixel.
		if ( '' === $pixel ) {
			$out[] = self::c( 'todo', __( 'Pixel ID', 'cartnorm-catalog-pixel' ), __( 'Add your Pixel (dataset) ID from Meta Events Manager.', 'cartnorm-catalog-pixel' ), 'pixel' );
		} elseif ( ! Server::valid_pixel( $pixel ) ) {
			$out[] = self::c( 'warn', __( 'Pixel ID', 'cartnorm-catalog-pixel' ), __( 'The Pixel ID should be 8–20 digits. Copy it again from Events Manager.', 'cartnorm-catalog-pixel' ), 'pixel' );
		} else {
			/* translators: %s: pixel ID */
			$out[] = self::c( 'ok', __( 'Pixel ID', 'cartnorm-catalog-pixel' ), sprintf( __( 'Pixel %s loads on your shop pages.', 'cartnorm-catalog-pixel' ), $pixel ), 'pixel' );
		}

		// Server events.
		$status = (array) get_option( Queue::STATUS, array() );
		if ( 'yes' !== Settings::get( 'capi_enabled' ) ) {
			$out[] = self::c( 'info', __( 'Server events (Conversions API)', 'cartnorm-catalog-pixel' ), __( 'Switched off. Browser events alone miss purchases blocked by ad blockers and browsers.', 'cartnorm-catalog-pixel' ), 'pixel' );
		} elseif ( '' === Settings::token() ) {
			$out[] = self::c( 'todo', __( 'Server events (Conversions API)', 'cartnorm-catalog-pixel' ), __( 'Add an access token from Events Manager → Settings → Conversions API.', 'cartnorm-catalog-pixel' ), 'pixel' );
		} elseif ( ! empty( $status['error'] ) && ( empty( $status['last_ok'] ) || (int) $status['last_error'] > (int) $status['last_ok'] ) ) {
			$text  = 'token' === ( isset( $status['kind'] ) ? $status['kind'] : '' )
				? __( 'Meta does not accept the access token. Create a new one in Events Manager and paste it here; waiting events are sent once it works.', 'cartnorm-catalog-pixel' )
				/* translators: %s: error message from Meta */
				: sprintf( __( 'Last answer from Meta: %s', 'cartnorm-catalog-pixel' ), $status['error'] );
			$out[] = self::c( 'warn', __( 'Server events (Conversions API)', 'cartnorm-catalog-pixel' ), $text, 'pixel' );
		} else {
			$c     = Queue::counts_24h();
			/* translators: 1: events sent, 2: events waiting */
			$text  = sprintf( __( 'Last 24 hours: %1$d sent, %2$d waiting.', 'cartnorm-catalog-pixel' ), $c['sent'], $c['queued'] );
			if ( $c['failed'] ) {
				/* translators: %d: number of events */
				$text .= ' ' . sprintf( _n( '%d event was not accepted (see Tools → Event log).', '%d events were not accepted (see Tools → Event log).', $c['failed'], 'cartnorm-catalog-pixel' ), $c['failed'] );
			}
			$out[] = self::c( $c['failed'] ? 'warn' : 'ok', __( 'Server events (Conversions API)', 'cartnorm-catalog-pixel' ), $text, 'tools' );
		}
		if ( '' !== (string) Settings::get( 'test_event_code' ) ) {
			$out[] = self::c( 'warn', __( 'Test event code', 'cartnorm-catalog-pixel' ), __( 'A test event code is set: events also show in Test events and are counted. Remove it when you have finished testing.', 'cartnorm-catalog-pixel' ), 'pixel' );
		}

		// Consent.
		$found = Consent::detected();
		if ( 'cookie' === Settings::get( 'consent_source' ) && '' !== (string) Settings::get( 'consent_cookie' ) ) {
			/* translators: %s: cookie name */
			$out[] = self::c( 'ok', __( 'Consent', 'cartnorm-catalog-pixel' ), sprintf( __( 'Tracking starts when the cookie "%s" says yes.', 'cartnorm-catalog-pixel' ), Settings::get( 'consent_cookie' ) ), 'consent' );
		} elseif ( '' === $found ) {
			$out[] = self::c( 'warn', __( 'Consent', 'cartnorm-catalog-pixel' ), __( 'Tracking waits for marketing consent, but no supported cookie banner was found, so nothing is tracked. Install a banner (Complianz, CookieYes, Borlabs Cookie, Real Cookie Banner …) or name the cookie your banner sets.', 'cartnorm-catalog-pixel' ), 'consent' );
		} elseif ( 'wp_consent_api' === $found && ! Consent::consent_api_optin() ) {
			$out[] = self::c( 'warn', __( 'Consent', 'cartnorm-catalog-pixel' ), __( 'Your cookie banner uses opt-out mode, where consent counts before visitors answer. That is not consent, so nothing is tracked. Switch the banner to opt-in (ask first) or choose another consent source.', 'cartnorm-catalog-pixel' ), 'consent' );
		} else {
			/* translators: %s: name of the consent tool */
			$out[] = self::c( 'ok', __( 'Consent', 'cartnorm-catalog-pixel' ), sprintf( __( 'Tracking waits for marketing consent from %s.', 'cartnorm-catalog-pixel' ), self::consent_name( $found ) ), 'consent' );
		}

		// Background jobs.
		$overdue = self::overdue_jobs();
		if ( $overdue ) {
			$out[] = self::c( 'warn', __( 'Background jobs', 'cartnorm-catalog-pixel' ), __( 'Some background jobs are more than 15 minutes late. WP-Cron may be disabled without a server cron job; events and the catalog wait until jobs run.', 'cartnorm-catalog-pixel' ), 'tools' );
		}

		// Catalog.
		if ( 'yes' === Settings::get( 'feed_enabled' ) ) {
			$info  = Builder::info( 'main' );
			$error = (string) get_option( 'cartnorm_cp_feed_error_main', '' );
			$fetch = (array) get_option( 'cartnorm_cp_feed_fetch_main', array() );
			if ( '' !== $error ) {
				$out[] = self::c( 'warn', __( 'Catalog feed', 'cartnorm-catalog-pixel' ), $error, 'catalog' );
			} elseif ( empty( $info['time'] ) ) {
				$out[] = self::c( 'todo', __( 'Catalog feed', 'cartnorm-catalog-pixel' ), Builder::running( 'main' ) ? __( 'The first catalog file is being built.', 'cartnorm-catalog-pixel' ) : __( 'Not built yet. Open the Catalog tab and build it.', 'cartnorm-catalog-pixel' ), 'catalog' );
			} else {
				/* translators: 1: products in the feed, 2: products left out, 3: time ago */
				$text  = sprintf( __( '%1$d items, %2$d left out. Built %3$s ago.', 'cartnorm-catalog-pixel' ), $info['items'], $info['skipped'], human_time_diff( (int) $info['time'] ) );
				$out[] = self::c( 'ok', __( 'Catalog feed', 'cartnorm-catalog-pixel' ), $text, 'catalog' );
			}
			if ( ! empty( $info['time'] ) ) {
				if ( empty( $fetch['meta'] ) ) {
					$out[] = self::c( 'todo', __( 'Meta fetches the catalog', 'cartnorm-catalog-pixel' ), __( 'Meta has not fetched the feed yet. Add the feed URL as a scheduled data source in Commerce Manager.', 'cartnorm-catalog-pixel' ), 'catalog' );
				} elseif ( (int) $fetch['meta'] < time() - 2 * DAY_IN_SECONDS ) {
					/* translators: %s: time ago */
					$out[] = self::c( 'warn', __( 'Meta fetches the catalog', 'cartnorm-catalog-pixel' ), sprintf( __( 'Last fetch by Meta was %s ago. Check the data source schedule in Commerce Manager.', 'cartnorm-catalog-pixel' ), human_time_diff( (int) $fetch['meta'] ) ), 'catalog' );
				} else {
					/* translators: %s: time ago */
					$out[] = self::c( 'ok', __( 'Meta fetches the catalog', 'cartnorm-catalog-pixel' ), sprintf( __( 'Last fetch by Meta %s ago.', 'cartnorm-catalog-pixel' ), human_time_diff( (int) $fetch['meta'] ) ), 'catalog' );
				}
			}
		}

		// Other pixels.
		foreach ( self::conflicts() as $file => $name ) {
			$text  = 'facebook-for-woocommerce/facebook-for-woocommerce.php' === $file
				? __( 'Meta for WooCommerce is active too. Running both counts events twice. Import its settings in Tools, then deactivate it.', 'cartnorm-catalog-pixel' )
				/* translators: %s: plugin name */
				: sprintf( __( '%s may load the Meta Pixel as well, which would count events twice. Turn its Meta Pixel off or deactivate it.', 'cartnorm-catalog-pixel' ), $name );
			$out[] = self::c( 'warn', __( 'Another Meta Pixel', 'cartnorm-catalog-pixel' ), $text, 'tools' );
		}
		/**
		 * Health checks.
		 *
		 * @param array $out Checks.
		 */
		return (array) apply_filters( 'cartnorm_cp_health_checks', $out );
	}

	/**
	 * Name of a consent tool.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function consent_name( $key ) {
		$names = array(
			'wp_consent_api' => __( 'your cookie banner (WP Consent API)', 'cartnorm-catalog-pixel' ),
			'complianz'      => 'Complianz',
			'cookieyes'      => 'CookieYes',
			'borlabs'        => 'Borlabs Cookie',
			'rcb'            => 'Real Cookie Banner',
		);
		return isset( $names[ $key ] ) ? $names[ $key ] : $key;
	}

	/**
	 * One check.
	 *
	 * @param string $status Status.
	 * @param string $title  Title.
	 * @param string $text   Text.
	 * @param string $tab    Tab to fix it.
	 * @return array
	 */
	private static function c( $status, $title, $text, $tab ) {
		return compact( 'status', 'title', 'text', 'tab' );
	}
}
