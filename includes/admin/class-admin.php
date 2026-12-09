<?php
/**
 * Settings screen: WooCommerce → Catalog & Pixel, with tabs Overview, Pixel & events, Consent, Catalog
 * and Tools. Every form posts to admin-post.php with a nonce and needs the manage_woocommerce capability.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Admin;

use Cartnorm\CatalogPixel\Consent\Consent;
use Cartnorm\CatalogPixel\Feed\Builder;
use Cartnorm\CatalogPixel\Feed\Item;
use Cartnorm\CatalogPixel\Feed\Product_Fields;
use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin.
 */
final class Admin {

	const SLUG = 'cartnorm-catalog-pixel';
	const CAP  = 'manage_woocommerce';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_cartnorm_cp_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_cartnorm_cp_action', array( __CLASS__, 'action' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CARTNORM_CP_FILE ), array( __CLASS__, 'links' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Catalog & Pixel', 'cartnorm-catalog-pixel' ), __( 'Catalog & Pixel', 'cartnorm-catalog-pixel' ), self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Plugins screen link.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'cartnorm-catalog-pixel' ) . '</a>' );
		return $links;
	}

	/**
	 * Styles for our screen.
	 */
	public static function assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, self::SLUG ) ) {
			wp_enqueue_style( 'cartnorm-cp-admin', CARTNORM_CP_URL . 'assets/css/admin.css', array(), CARTNORM_CP_VERSION );
			wp_enqueue_script( 'cartnorm-cp-admin', CARTNORM_CP_URL . 'assets/js/admin.js', array(), CARTNORM_CP_VERSION, true );
		}
	}

	/**
	 * Screen URL.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra args.
	 * @return string
	 */
	public static function url( $tab = '', array $args = array() ) {
		$q = array( 'page' => self::SLUG );
		if ( '' !== $tab ) {
			$q['tab'] = $tab;
		}
		return add_query_arg( array_merge( $q, $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Tabs.
	 *
	 * @return array slug => label
	 */
	public static function tabs() {
		$tabs = array(
			'overview' => __( 'Overview', 'cartnorm-catalog-pixel' ),
			'pixel'    => __( 'Pixel & events', 'cartnorm-catalog-pixel' ),
			'consent'  => __( 'Consent', 'cartnorm-catalog-pixel' ),
			'catalog'  => __( 'Catalog', 'cartnorm-catalog-pixel' ),
			'tools'    => __( 'Tools', 'cartnorm-catalog-pixel' ),
		);
		/**
		 * Tabs of the settings screen (add-ons add theirs; render with cartnorm_cp_admin_tab_{slug}).
		 *
		 * @param array $tabs slug => label.
		 */
		return (array) apply_filters( 'cartnorm_cp_admin_tabs', $tabs );
	}

	/**
	 * Render the screen.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}
		echo '<div class="wrap cartnorm-cp"><h1>' . esc_html__( 'Catalog & Pixel', 'cartnorm-catalog-pixel' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			printf( '<a href="%1$s" class="nav-tab%2$s">%3$s</a>', esc_url( self::url( $slug ) ), $slug === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		self::notices();
		switch ( $tab ) {
			case 'pixel':
				self::tab_pixel();
				break;
			case 'consent':
				self::tab_consent();
				break;
			case 'catalog':
				self::tab_catalog();
				break;
			case 'tools':
				self::tab_tools();
				break;
			case 'overview':
				self::tab_overview();
				break;
			default:
				/**
				 * Render an add-on tab.
				 */
				do_action( 'cartnorm_cp_admin_tab_' . $tab );
		}
		echo '</div>';
	}

	/**
	 * Result notices (our screen only).
	 */
	private static function notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display of a redirect result.
		$msg  = isset( $_GET['cp_msg'] ) ? sanitize_key( wp_unslash( $_GET['cp_msg'] ) ) : '';
		// phpcs:enable
		$text = '';
		$ok   = true;
		if ( 'flash' === $msg ) {
			// Result texts are kept on the server for this user, never taken from the URL.
			$flash = get_transient( 'cartnorm_cp_flash_' . get_current_user_id() );
			delete_transient( 'cartnorm_cp_flash_' . get_current_user_id() );
			if ( is_array( $flash ) ) {
				$text = (string) $flash['text'];
				$ok   = ! empty( $flash['ok'] );
			}
		}
		$messages = array(
			'saved'    => __( 'Settings saved.', 'cartnorm-catalog-pixel' ),
			'rebuild'  => __( 'The catalog is being rebuilt in the background. Reload this page in a minute.', 'cartnorm-catalog-pixel' ),
			'token'    => __( 'New feed URL created. Update the data source URL in Commerce Manager.', 'cartnorm-catalog-pixel' ),
			'migrated' => __( 'Settings imported.', 'cartnorm-catalog-pixel' ),
			'nothing'  => __( 'Nothing to import.', 'cartnorm-catalog-pixel' ),
		);
		if ( isset( $messages[ $msg ] ) ) {
			$text = $messages[ $msg ] . ( '' !== $text ? ' ' . $text : '' );
		}
		if ( '' !== $text ) {
			printf( '<div class="notice %1$s is-dismissible"><p>%2$s</p></div>', $ok ? 'notice-success' : 'notice-warning', esc_html( $text ) );
		}
	}

	/**
	 * Remember a result text for the next screen of this user.
	 *
	 * @param string $text Text.
	 * @param bool   $ok   Success.
	 */
	public static function flash( $text, $ok = true ) {
		set_transient( 'cartnorm_cp_flash_' . get_current_user_id(), array( 'text' => (string) $text, 'ok' => (bool) $ok ), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Form start.
	 *
	 * @param string $tab Tab.
	 */
	private static function form_open( $tab ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="cartnorm_cp_save" /><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
		wp_nonce_field( 'cartnorm_cp_save' );
		echo '<table class="form-table" role="presentation">';
	}

	/**
	 * Form end.
	 */
	private static function form_close() {
		echo '</table>';
		submit_button( __( 'Save changes', 'cartnorm-catalog-pixel' ) );
		echo '</form>';
	}

	/**
	 * Action button form.
	 *
	 * @param string $do      Action.
	 * @param string $label   Label.
	 * @param string $class   Button class.
	 * @param array  $hidden  Extra fields.
	 */
	public static function button( $do, $label, $class = 'button', array $hidden = array() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cartnorm-cp-inline">';
		echo '<input type="hidden" name="action" value="cartnorm_cp_action" /><input type="hidden" name="do" value="' . esc_attr( $do ) . '" />';
		foreach ( $hidden as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '" />';
		}
		wp_nonce_field( 'cartnorm_cp_action' );
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * A settings row.
	 *
	 * @param string $label Label.
	 * @param string $html  Field HTML (already escaped).
	 * @param string $help  Help text.
	 */
	private static function row( $label, $html, $help = '' ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
		echo wp_kses( $html, self::form_kses() );
		if ( '' !== $help ) {
			echo '<p class="description">' . wp_kses( $help, self::kses() ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Tags allowed in settings fields.
	 *
	 * @return array
	 */
	private static function form_kses() {
		$common = array(
			'class' => true,
			'id'    => true,
			'role'  => true,
		);
		return array_merge(
			self::kses(),
			array(
				'input'    => $common + array(
					'type'         => true,
					'name'         => true,
					'value'        => true,
					'placeholder'  => true,
					'inputmode'    => true,
					'autocomplete' => true,
					'checked'      => true,
					'disabled'     => true,
					'readonly'     => true,
				),
				'select'   => $common + array( 'name' => true ),
				'option'   => array(
					'value'    => true,
					'selected' => true,
				),
				'textarea' => $common + array(
					'name'     => true,
					'rows'     => true,
					'readonly' => true,
				),
				'label'    => $common + array( 'for' => true ),
				'div'      => $common,
				'span'     => $common,
				'p'        => $common,
				'ul'       => $common,
				'li'       => $common,
				'fieldset' => $common,
				'legend'   => $common,
			)
		);
	}

	/**
	 * Tags allowed in help texts.
	 *
	 * @return array
	 */
	private static function kses() {
		return array(
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'code'   => array(),
			'strong' => array(),
			'br'     => array(),
		);
	}

	/**
	 * Text input.
	 *
	 * @param string $key   Setting.
	 * @param string $extra Attributes.
	 * @return string
	 */
	private static function text( $key, $extra = '' ) {
		return '<input type="text" class="regular-text" name="cp[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) Settings::get( $key ) ) . '" ' . $extra . ' />';
	}

	/**
	 * Select.
	 *
	 * @param string $key     Setting.
	 * @param array  $options value => label.
	 * @return string
	 */
	private static function select( $key, array $options ) {
		$cur = (string) Settings::get( $key );
		$out = '<select name="cp[' . esc_attr( $key ) . ']">';
		foreach ( $options as $v => $l ) {
			$out .= '<option value="' . esc_attr( $v ) . '"' . selected( $cur, (string) $v, false ) . '>' . esc_html( $l ) . '</option>';
		}
		return $out . '</select>';
	}

	/**
	 * Checkbox.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @return string
	 */
	private static function check( $key, $label ) {
		return '<label><input type="hidden" name="cp[' . esc_attr( $key ) . ']" value="no" /><input type="checkbox" name="cp[' . esc_attr( $key ) . ']" value="yes"' . checked( 'yes', Settings::get( $key ), false ) . ' /> ' . esc_html( $label ) . '</label>';
	}

	/**
	 * Overview tab.
	 */
	private static function tab_overview() {
		echo '<h2>' . esc_html__( 'Status', 'cartnorm-catalog-pixel' ) . '</h2><ul class="cartnorm-cp-checks">';
		$labels = array(
			'ok'   => __( 'OK', 'cartnorm-catalog-pixel' ),
			'warn' => __( 'Check', 'cartnorm-catalog-pixel' ),
			'todo' => __( 'To do', 'cartnorm-catalog-pixel' ),
			'info' => __( 'Note', 'cartnorm-catalog-pixel' ),
		);
		foreach ( Health::checks() as $c ) {
			printf(
				'<li class="is-%1$s"><span class="cartnorm-cp-badge">%2$s</span><strong>%3$s</strong> <span>%4$s</span> <a href="%5$s">%6$s</a></li>',
				esc_attr( $c['status'] ),
				esc_html( $labels[ $c['status'] ] ),
				esc_html( $c['title'] ),
				esc_html( $c['text'] ),
				esc_url( self::url( $c['tab'] ) ),
				esc_html__( 'Open', 'cartnorm-catalog-pixel' )
			);
		}
		echo '</ul>';
		echo '<h2>' . esc_html__( 'Set up in four steps', 'cartnorm-catalog-pixel' ) . '</h2><ol class="cartnorm-cp-steps">';
		echo '<li>' . wp_kses( __( '<strong>Pixel:</strong> in Meta Events Manager, open your dataset (Pixel) and copy its ID into <em>Pixel & events</em>.', 'cartnorm-catalog-pixel' ), self::kses() + array( 'em' => array() ) ) . '</li>';
		echo '<li>' . wp_kses( __( '<strong>Server events:</strong> in the same dataset, Settings → Conversions API → Generate access token. Paste it into <em>Pixel & events</em> and press "Check connection".', 'cartnorm-catalog-pixel' ), self::kses() + array( 'em' => array() ) ) . '</li>';
		echo '<li>' . wp_kses( __( '<strong>Consent:</strong> tracking starts only after a visitor agrees to marketing cookies, so use a cookie banner in opt-in mode; check in <em>Consent</em> that it is found.', 'cartnorm-catalog-pixel' ), self::kses() + array( 'em' => array() ) ) . '</li>';
		echo '<li>' . wp_kses( __( '<strong>Catalog:</strong> copy the feed URL from <em>Catalog</em> and add it in Commerce Manager → Catalog → Data sources → Data feed → Scheduled feed, hourly or daily.', 'cartnorm-catalog-pixel' ), self::kses() + array( 'em' => array() ) ) . '</li>';
		echo '</ol>';
		/**
		 * After the overview (add-ons add their status).
		 */
		do_action( 'cartnorm_cp_admin_overview' );
	}

	/**
	 * Pixel tab.
	 */
	private static function tab_pixel() {
		self::form_open( 'pixel' );
		self::row( __( 'Pixel (dataset) ID', 'cartnorm-catalog-pixel' ), self::text( 'pixel_id', 'inputmode="numeric" placeholder="123456789012345"' ), __( 'Events Manager → Data sources → your dataset. Digits only.', 'cartnorm-catalog-pixel' ) );
		$token_help = defined( 'CARTNORM_CP_CAPI_TOKEN' )
			? __( 'The token is set in wp-config.php (CARTNORM_CP_CAPI_TOKEN).', 'cartnorm-catalog-pixel' )
			: __( 'Events Manager → your dataset → Settings → Conversions API → Generate access token. It is stored without autoload and never shown again in full. Leave empty to keep the current token.', 'cartnorm-catalog-pixel' );
		$token_field = defined( 'CARTNORM_CP_CAPI_TOKEN' ) ? '<code>' . esc_html( Settings::token_masked() ) . '</code>' : '<input type="password" class="regular-text" name="cp_token" value="" autocomplete="off" placeholder="' . esc_attr( '' !== Settings::token() ? Settings::token_masked() : __( 'Paste the access token', 'cartnorm-catalog-pixel' ) ) . '" />';
		if ( '' !== Settings::token() && ! defined( 'CARTNORM_CP_CAPI_TOKEN' ) ) {
			$token_field .= ' <label><input type="checkbox" name="cp_token_remove" value="1" /> ' . esc_html__( 'Remove token', 'cartnorm-catalog-pixel' ) . '</label>';
		}
		self::row( __( 'Conversions API access token', 'cartnorm-catalog-pixel' ), $token_field, $token_help );
		self::row( __( 'Server events', 'cartnorm-catalog-pixel' ), self::check( 'capi_enabled', __( 'Send events from the server too (recommended)', 'cartnorm-catalog-pixel' ) ) . '<br />' . self::check( 'capi_pageview', __( 'Also send PageView from the server', 'cartnorm-catalog-pixel' ) ), __( 'Server copies use the same event ID, so Meta counts each event once. PageView from the server adds one request per page view and does not help ad optimisation, so it is off by default.', 'cartnorm-catalog-pixel' ) );
		self::row( __( 'Test event code', 'cartnorm-catalog-pixel' ), self::text( 'test_event_code', 'placeholder="TEST12345"' ), __( 'Only while testing: Events Manager → Test events. Remove it afterwards.', 'cartnorm-catalog-pixel' ) );
		$names   = array(
			'PageView'             => __( 'Page view', 'cartnorm-catalog-pixel' ),
			'ViewContent'          => __( 'Product view', 'cartnorm-catalog-pixel' ),
			'ViewCategory'         => __( 'Category view', 'cartnorm-catalog-pixel' ),
			'Search'               => __( 'Search', 'cartnorm-catalog-pixel' ),
			'AddToCart'            => __( 'Add to cart', 'cartnorm-catalog-pixel' ),
			'InitiateCheckout'     => __( 'Checkout started', 'cartnorm-catalog-pixel' ),
			'AddPaymentInfo'       => __( 'Order placed (payment info)', 'cartnorm-catalog-pixel' ),
			'Purchase'             => __( 'Purchase (paid orders, once)', 'cartnorm-catalog-pixel' ),
			'CompleteRegistration' => __( 'Customer account created', 'cartnorm-catalog-pixel' ),
			'Subscribe'            => __( 'Subscription started', 'cartnorm-catalog-pixel' ),
			'StartTrial'           => __( 'Trial started', 'cartnorm-catalog-pixel' ),
		);
		$on      = (array) Settings::get( 'events' );
		$boxes   = '<input type="hidden" name="cp[events][]" value="" /><fieldset class="cartnorm-cp-cols">';
		foreach ( $names as $k => $l ) {
			$boxes .= '<label><input type="checkbox" name="cp[events][]" value="' . esc_attr( $k ) . '"' . checked( in_array( $k, $on, true ), true, false ) . ' /> ' . esc_html( $l ) . ' <code>' . esc_html( $k ) . '</code></label>';
		}
		$boxes .= '</fieldset>';
		self::row( __( 'Events', 'cartnorm-catalog-pixel' ), $boxes, __( 'Subscribe and StartTrial work with Cartnorm Subscriptions and WooCommerce Subscriptions. Renewals are not counted as purchases.', 'cartnorm-catalog-pixel' ) );
		self::row( __( 'Matching', 'cartnorm-catalog-pixel' ), self::check( 'advanced_matching', __( 'Send hashed email, phone, name and address with server events', 'cartnorm-catalog-pixel' ) ), __( 'Only with consent. Values are normalised and hashed (SHA-256) before they leave your site; this raises Event Match Quality.', 'cartnorm-catalog-pixel' ) );
		self::row( __( 'US privacy', 'cartnorm-catalog-pixel' ), self::check( 'ldu', __( 'Limited Data Use (Meta applies it to visitors from US states with privacy laws)', 'cartnorm-catalog-pixel' ) ) );
		self::row( __( 'Shop managers', 'cartnorm-catalog-pixel' ), self::check( 'track_admins', __( 'Track logged-in shop managers and administrators', 'cartnorm-catalog-pixel' ) ), __( 'Off by default so your own visits do not count. While a test event code is set, you are always tracked.', 'cartnorm-catalog-pixel' ) );
		self::form_close();
		echo '<h2>' . esc_html__( 'Check connection', 'cartnorm-catalog-pixel' ) . '</h2><p>' . esc_html__( 'Checks the Pixel ID and token with Meta and, when a test event code is set, sends one test event.', 'cartnorm-catalog-pixel' ) . '</p>';
		self::button( 'test', __( 'Check connection', 'cartnorm-catalog-pixel' ), 'button button-secondary' );
	}

	/**
	 * Consent tab.
	 */
	private static function tab_consent() {
		$found = Consent::detected();
		echo '<p class="cartnorm-cp-lead">';
		if ( '' !== $found ) {
			/* translators: %s: consent tool */
			echo esc_html( sprintf( __( 'Found: %s.', 'cartnorm-catalog-pixel' ), Health::consent_name( $found ) ) ) . ' ';
		}
		echo esc_html__( 'Nothing is tracked until a visitor agrees to marketing cookies in your cookie banner.', 'cartnorm-catalog-pixel' );
		echo '</p><p>' . esc_html__( 'Until then the Pixel script is not loaded at all and nothing is sent from the server. Events of the current page are sent the moment the visitor agrees. Purchases are reported only if the customer agreed before or during checkout, or on the order confirmation page.', 'cartnorm-catalog-pixel' ) . '</p>';
		self::form_open( 'consent' );
		self::row(
			__( 'Cookie banner', 'cartnorm-catalog-pixel' ),
			self::select(
				'consent_source',
				array(
					'auto'           => __( 'Detect automatically', 'cartnorm-catalog-pixel' ),
					'wp_consent_api' => __( 'WP Consent API (Complianz, CookieYes, Cookiebot, iubenda …)', 'cartnorm-catalog-pixel' ),
					'complianz'      => 'Complianz',
					'cookieyes'      => 'CookieYes',
					'borlabs'        => 'Borlabs Cookie',
					'rcb'            => 'Real Cookie Banner',
					'cookie'         => __( 'A cookie I name', 'cartnorm-catalog-pixel' ),
				)
			)
		);
		self::row( __( 'Service ID', 'cartnorm-catalog-pixel' ), self::text( 'consent_service' ), __( 'Borlabs Cookie and Real Cookie Banner: the ID of the Meta Pixel service in your banner (usually <code>facebook-pixel</code>).', 'cartnorm-catalog-pixel' ) );
		self::row( __( 'Cookie name', 'cartnorm-catalog-pixel' ), self::text( 'consent_cookie' ), __( 'Only for "A cookie I name": tracking starts when this cookie exists and is not 0, no, false or deny.', 'cartnorm-catalog-pixel' ) );
		self::form_close();
		echo '<p class="description">' . wp_kses( __( 'Other banners can start tracking with <code>window.cartnormCp.grant()</code> in their opt-in code.', 'cartnorm-catalog-pixel' ), self::kses() ) . '</p>';
	}

	/**
	 * Catalog tab.
	 */
	private static function tab_catalog() {
		$info    = Builder::info( 'main' );
		$running = Builder::running( 'main' );
		$fetch   = (array) get_option( 'cartnorm_cp_feed_fetch_main', array() );
		$error   = (string) get_option( 'cartnorm_cp_feed_error_main', '' );
		if ( 'yes' === Settings::get( 'feed_enabled' ) ) {
			echo '<div class="cartnorm-cp-card"><h2>' . esc_html__( 'Feed URL', 'cartnorm-catalog-pixel' ) . '</h2>';
			echo '<p><input type="text" readonly class="large-text code cartnorm-cp-copy" value="' . esc_attr( Builder::url( 'main' ) ) . '" /></p>';
			echo '<p class="description">' . esc_html__( 'Commerce Manager → Catalog → Data sources → Add items → Data feed → Scheduled feed. Paste this URL and choose hourly or daily. Keep the URL private.', 'cartnorm-catalog-pixel' ) . '</p>';
			echo '<ul class="cartnorm-cp-facts">';
			if ( $running ) {
				$total = max( 1, (int) $running['total'] );
				/* translators: 1: items written so far, 2: total products */
				echo '<li>' . esc_html( sprintf( __( 'Building now: %1$d items written (about %2$d products to go through).', 'cartnorm-catalog-pixel' ), $running['items'], $total ) ) . '</li>';
			}
			if ( ! empty( $info['time'] ) ) {
				/* translators: 1: time ago, 2: number of items, 3: number left out, 4: file size, 5: seconds */
				echo '<li>' . esc_html( sprintf( __( 'Last built %1$s ago: %2$d items, %3$d left out, %4$s, %5$d s.', 'cartnorm-catalog-pixel' ), human_time_diff( (int) $info['time'] ), $info['items'], $info['skipped'], size_format( (int) $info['size'] ), $info['seconds'] ) ) . '</li>';
			}
			if ( ! empty( $fetch['meta'] ) ) {
				/* translators: %s: time ago */
				echo '<li>' . esc_html( sprintf( __( 'Last fetched by Meta %s ago.', 'cartnorm-catalog-pixel' ), human_time_diff( (int) $fetch['meta'] ) ) ) . '</li>';
			} else {
				echo '<li>' . esc_html__( 'Not fetched by Meta yet.', 'cartnorm-catalog-pixel' ) . '</li>';
			}
			if ( '' !== $error ) {
				echo '<li class="is-warn">' . esc_html( $error ) . '</li>';
			}
			echo '</ul>';
			self::button( 'rebuild', __( 'Rebuild now', 'cartnorm-catalog-pixel' ), 'button button-secondary' );
			self::button( 'new_token', __( 'New secret URL', 'cartnorm-catalog-pixel' ), 'button-link' );
			echo '</div>';
			self::report();
		}
		self::form_open( 'catalog' );
		self::row( __( 'Catalog feed', 'cartnorm-catalog-pixel' ), self::check( 'feed_enabled', __( 'Build a catalog file for Meta', 'cartnorm-catalog-pixel' ) ) );
		self::row(
			__( 'Format and schedule', 'cartnorm-catalog-pixel' ),
			self::select(
				'feed_format',
				array(
					'xml' => 'XML (RSS)',
					'csv' => 'CSV',
				)
			) . ' ' . self::select(
				'feed_schedule',
				array(
					'hourly'     => __( 'Rebuild every hour', 'cartnorm-catalog-pixel' ),
					'twicedaily' => __( 'Rebuild twice a day', 'cartnorm-catalog-pixel' ),
					'daily'      => __( 'Rebuild once a day', 'cartnorm-catalog-pixel' ),
				)
			),
			__( 'The file is built in the background, 200 products at a time, and swapped in when complete.', 'cartnorm-catalog-pixel' )
		);
		self::row(
			__( 'Product IDs', 'cartnorm-catalog-pixel' ),
			self::select(
				'id_format',
				array(
					'id'     => __( 'Product / variation ID (same as Meta for WooCommerce 3.5.17+)', 'cartnorm-catalog-pixel' ),
					'sku'    => __( 'SKU (ID when a product has no SKU)', 'cartnorm-catalog-pixel' ),
					'legacy' => __( 'Older Meta for WooCommerce format: SKU_ID or wc_post_id_ID', 'cartnorm-catalog-pixel' ),
				)
			),
			__( 'Events and the catalog always use the same IDs. Change this only to keep an existing catalog: a different format makes Meta see new products.', 'cartnorm-catalog-pixel' )
		);
		$brand_opts = array(
			'auto'  => __( 'Automatic: brand taxonomy, then a "Brand" attribute', 'cartnorm-catalog-pixel' ),
			'fixed' => __( 'The same brand for all products', 'cartnorm-catalog-pixel' ),
		);
		foreach ( wc_get_attribute_taxonomies() as $tax ) {
			/* translators: %s: attribute name */
			$brand_opts[ 'attribute:pa_' . $tax->attribute_name ] = sprintf( __( 'Attribute: %s', 'cartnorm-catalog-pixel' ), $tax->attribute_label );
		}
		self::row( __( 'Brand', 'cartnorm-catalog-pixel' ), self::select( 'brand_source', $brand_opts ) . ' ' . self::text( 'brand_fixed', 'placeholder="' . esc_attr__( 'Brand name', 'cartnorm-catalog-pixel' ) . '"' ), __( 'The brand name is also used when the chosen source is empty; without any, the shop name is used.', 'cartnorm-catalog-pixel' ) );
		self::row(
			__( 'Condition', 'cartnorm-catalog-pixel' ),
			self::select(
				'condition',
				array(
					'new'         => __( 'New', 'cartnorm-catalog-pixel' ),
					'refurbished' => __( 'Refurbished', 'cartnorm-catalog-pixel' ),
					'used'        => __( 'Used', 'cartnorm-catalog-pixel' ),
				)
			)
		);
		$gpc       = (string) Settings::get( 'default_gpc' );
		$gpc_label = Product_Fields::gpc_label( $gpc );
		$gpc_html  = '<span class="cartnorm-cp-gpc"><input type="hidden" name="cp[default_gpc]" class="cartnorm-cp-gpc-id" value="' . esc_attr( $gpc ) . '" /><input type="text" class="cartnorm-cp-gpc-search regular-text" autocomplete="off" value="' . esc_attr( '' !== $gpc_label ? $gpc . ' – ' . $gpc_label : $gpc ) . '" placeholder="' . esc_attr__( 'Type to search', 'cartnorm-catalog-pixel' ) . '" /><span class="cartnorm-cp-gpc-list" role="listbox"></span></span>';
		self::row( __( 'Default Google category', 'cartnorm-catalog-pixel' ), $gpc_html, wp_kses( sprintf( /* translators: %s: link to product categories */ __( 'Used when a product\'s categories have none. Set categories precisely on <a href="%s">Products → Categories</a> (subcategories inherit them). Categories set in Meta for WooCommerce are used too.', 'cartnorm-catalog-pixel' ), esc_url( admin_url( 'edit-tags.php?taxonomy=product_cat&post_type=product' ) ) ), self::kses() ) );
		self::row( __( 'Identifiers', 'cartnorm-catalog-pixel' ), self::select( 'mpn_source', array( 'sku' => __( 'Send the SKU as MPN', 'cartnorm-catalog-pixel' ), 'none' => __( 'No MPN', 'cartnorm-catalog-pixel' ) ) ), __( 'GTIN comes from the GTIN, UPC, EAN or ISBN field of WooCommerce (Inventory tab) or common GTIN plugins; invalid numbers are left out.', 'cartnorm-catalog-pixel' ) );
		self::row( __( 'Stock', 'cartnorm-catalog-pixel' ), self::check( 'exclude_out_of_stock', __( 'Leave out products that are out of stock', 'cartnorm-catalog-pixel' ) ), __( 'Otherwise they are listed as "out of stock" and Meta stops advertising them.', 'cartnorm-catalog-pixel' ) );
		self::row( __( 'Shipping', 'cartnorm-catalog-pixel' ), self::check( 'include_shipping', __( 'Add shipping costs per country from my shipping zones', 'cartnorm-catalog-pixel' ) ), __( 'Uses the cheapest flat rate with a fixed cost, or free shipping without conditions.', 'cartnorm-catalog-pixel' ) );
		$attr_opts = array( '' => __( 'Detect automatically', 'cartnorm-catalog-pixel' ) );
		foreach ( wc_get_attribute_taxonomies() as $tax ) {
			$attr_opts[ 'pa_' . $tax->attribute_name ] = $tax->attribute_label;
		}
		$fields = array(
			'color'     => __( 'Color', 'cartnorm-catalog-pixel' ),
			'size'      => __( 'Size', 'cartnorm-catalog-pixel' ),
			'material'  => __( 'Material', 'cartnorm-catalog-pixel' ),
			'pattern'   => __( 'Pattern', 'cartnorm-catalog-pixel' ),
			'gender'    => __( 'Gender', 'cartnorm-catalog-pixel' ),
			'age_group' => __( 'Age group', 'cartnorm-catalog-pixel' ),
		);
		$attrs = '<div class="cartnorm-cp-cols">';
		foreach ( $fields as $k => $l ) {
			$attrs .= '<label>' . esc_html( $l ) . '<br />' . self::select( 'attr_' . $k, $attr_opts ) . '</label>';
		}
		$attrs .= '</div>';
		self::row( __( 'Attributes', 'cartnorm-catalog-pixel' ), $attrs, __( 'Automatic detection recognises attribute names in several languages (Color, Farbe, Couleur, Колір …).', 'cartnorm-catalog-pixel' ) );
		self::form_close();
		if ( ! defined( 'CARTNORM_CP_PRO_VERSION' ) ) {
			echo '<div class="cartnorm-cp-card cartnorm-cp-pro"><h2>' . esc_html__( 'Selling in several languages or currencies?', 'cartnorm-catalog-pixel' ) . '</h2><p>' . esc_html__( 'Catalog & Pixel Pro adds language and country feeds (WPML, Polylang, TranslatePress and currency switchers), extra feeds with filters, custom labels, per-product feed fields, email alerts when the catalog or events stop, and several pixels.', 'cartnorm-catalog-pixel' ) . '</p><p><a class="button" href="' . esc_url( 'https://cartnorm.com/catalog-pixel/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'About Pro', 'cartnorm-catalog-pixel' ) . '</a></p></div>';
		}
	}

	/**
	 * Problem report of the last build.
	 */
	private static function report() {
		$report = Builder::report( 'main' );
		if ( ! $report['counts'] ) {
			return;
		}
		$errors   = Item::errors();
		$warnings = Item::warnings();
		echo '<div class="cartnorm-cp-card"><h2>' . esc_html__( 'Catalog check', 'cartnorm-catalog-pixel' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Checked against Meta\'s rules while the file was built. Left out items would be rejected by Meta; notes cost reach or approval.', 'cartnorm-catalog-pixel' ) . '</p>';
		echo '<table class="widefat striped cartnorm-cp-report"><thead><tr><th>' . esc_html__( 'Problem', 'cartnorm-catalog-pixel' ) . '</th><th>' . esc_html__( 'Items', 'cartnorm-catalog-pixel' ) . '</th><th>' . esc_html__( 'Examples', 'cartnorm-catalog-pixel' ) . '</th></tr></thead><tbody>';
		$by_code = array();
		foreach ( $report['samples'] as $s ) {
			if ( ! isset( $by_code[ $s[1] ] ) || count( $by_code[ $s[1] ] ) < 8 ) {
				$by_code[ $s[1] ][] = (int) $s[0];
			}
		}
		arsort( $report['counts'] );
		foreach ( $report['counts'] as $code => $n ) {
			$is_err = isset( $errors[ $code ] );
			$label  = $is_err ? $errors[ $code ] : ( isset( $warnings[ $code ] ) ? $warnings[ $code ] : $code );
			$links  = array();
			foreach ( isset( $by_code[ $code ] ) ? $by_code[ $code ] : array() as $pid ) {
				$edit = 'product_variation' === get_post_type( $pid ) ? wp_get_post_parent_id( $pid ) : $pid;
				$name = get_the_title( $pid );
				$links[] = '<a href="' . esc_url( (string) get_edit_post_link( $edit ) ) . '">' . esc_html( '' !== $name ? $name : '#' . $pid ) . '</a>';
			}
			printf(
				'<tr><td><span class="cartnorm-cp-tag %1$s">%2$s</span> %3$s</td><td>%4$d</td><td>%5$s</td></tr>',
				$is_err ? 'is-out' : 'is-note',
				esc_html( $is_err ? __( 'Left out', 'cartnorm-catalog-pixel' ) : __( 'Note', 'cartnorm-catalog-pixel' ) ),
				esc_html( $label ),
				(int) $n,
				wp_kses( implode( ', ', $links ), self::kses() )
			);
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Tools tab.
	 */
	private static function tab_tools() {
		$o = Tools::official();
		echo '<div class="cartnorm-cp-card"><h2>' . esc_html__( 'Switch from Meta for WooCommerce', 'cartnorm-catalog-pixel' ) . '</h2>';
		if ( $o['found'] ) {
			echo '<ul class="cartnorm-cp-facts">';
			if ( '' !== $o['pixel_id'] ) {
				/* translators: %s: pixel ID */
				echo '<li>' . esc_html( sprintf( __( 'Pixel ID found: %s', 'cartnorm-catalog-pixel' ), $o['pixel_id'] ) ) . '</li>';
			}
			if ( '' !== $o['version'] ) {
				/* translators: %s: version */
				echo '<li>' . esc_html( sprintf( __( 'Version used: %s', 'cartnorm-catalog-pixel' ), $o['version'] ) ) . ( $o['legacy_ids'] ? ' — ' . esc_html__( 'older product ID format, it will be kept so your catalog and audiences still match.', 'cartnorm-catalog-pixel' ) : '' ) . '</li>';
			}
			echo '<li>' . esc_html__( 'Google categories set in Meta for WooCommerce are read automatically.', 'cartnorm-catalog-pixel' ) . '</li>';
			echo '<li>' . esc_html__( 'Its access token belongs to its own Meta app and cannot be reused: create your own token in Events Manager.', 'cartnorm-catalog-pixel' ) . '</li></ul>';
			self::button( 'migrate', __( 'Import settings', 'cartnorm-catalog-pixel' ), 'button button-secondary' );
			echo '<p class="description">' . esc_html__( 'Then deactivate Meta for WooCommerce so events are not counted twice, and point your catalog data source to the feed URL from the Catalog tab (the product IDs match).', 'cartnorm-catalog-pixel' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'No settings of Meta for WooCommerce were found on this site.', 'cartnorm-catalog-pixel' ) . '</p>';
		}
		echo '</div>';

		echo '<div class="cartnorm-cp-card"><h2>' . esc_html__( 'Other Pixels on your shop', 'cartnorm-catalog-pixel' ) . '</h2><p>' . esc_html__( 'Loads your home page and looks for Meta Pixel code that does not come from this plugin (a theme, a tag manager snippet or another plugin).', 'cartnorm-catalog-pixel' ) . '</p>';
		self::button( 'site_check', __( 'Check my home page', 'cartnorm-catalog-pixel' ), 'button button-secondary' );
		echo '</div>';

		echo '<div class="cartnorm-cp-card"><h2>' . esc_html__( 'Event log', 'cartnorm-catalog-pixel' ) . '</h2><p class="description">' . esc_html__( 'Server events of the last days. Network problems and token problems are retried automatically until Meta\'s 7-day limit. Customer data is removed from each event once it is sent or refused; sent events are kept 7 days, refused ones 30 days.', 'cartnorm-catalog-pixel' ) . '</p>';
		$rows = Tools::log( 50 );
		if ( $rows ) {
			$states = array(
				'queued' => __( 'Waiting', 'cartnorm-catalog-pixel' ),
				'sent'   => __( 'Sent', 'cartnorm-catalog-pixel' ),
				'failed' => __( 'Not accepted', 'cartnorm-catalog-pixel' ),
			);
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Time', 'cartnorm-catalog-pixel' ) . '</th><th>' . esc_html__( 'Event', 'cartnorm-catalog-pixel' ) . '</th><th>' . esc_html__( 'Event ID', 'cartnorm-catalog-pixel' ) . '</th><th>' . esc_html__( 'Status', 'cartnorm-catalog-pixel' ) . '</th><th>' . esc_html__( 'Meta said', 'cartnorm-catalog-pixel' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				printf(
					'<tr><td>%1$s</td><td>%2$s</td><td><code>%3$s</code></td><td><span class="cartnorm-cp-tag is-%4$s">%5$s</span>%6$s</td><td>%7$s</td></tr>',
					esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $r->created_at ) ),
					esc_html( $r->event_name ),
					esc_html( $r->event_id ),
					esc_attr( $r->state ),
					esc_html( isset( $states[ $r->state ] ) ? $states[ $r->state ] : $r->state ),
					$r->attempts > 0 && 'queued' === $r->state ? ' ' . esc_html( sprintf( /* translators: %d: attempts */ __( '(try %d)', 'cartnorm-catalog-pixel' ), $r->attempts + 1 ) ) : '',
					esc_html( $r->error )
				);
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'No server events yet.', 'cartnorm-catalog-pixel' ) . '</p>';
		}
		echo '</div>';

		echo '<div class="cartnorm-cp-card"><h2>' . esc_html__( 'Support report', 'cartnorm-catalog-pixel' ) . '</h2><p class="description">' . esc_html__( 'Copy this into a support request. It contains no token and no customer data.', 'cartnorm-catalog-pixel' ) . '</p>';
		echo '<textarea readonly class="large-text code cartnorm-cp-copy" rows="10">' . esc_textarea( Tools::report() ) . '</textarea></div>';

		echo '<div class="cartnorm-cp-card"><h2>' . esc_html__( 'On uninstall', 'cartnorm-catalog-pixel' ) . '</h2>';
		self::form_open( 'tools' );
		self::row( __( 'Data', 'cartnorm-catalog-pixel' ), self::check( 'remove_data', __( 'Delete settings, event log and feed files when the plugin is deleted', 'cartnorm-catalog-pixel' ) ) );
		self::form_close();
		echo '</div>';
	}

	/**
	 * Keys each tab may save.
	 *
	 * @return array tab => keys
	 */
	private static function tab_keys() {
		return array(
			'pixel'   => array( 'pixel_id', 'test_event_code', 'capi_enabled', 'capi_pageview', 'events', 'advanced_matching', 'ldu', 'track_admins' ),
			'consent' => array( 'consent_source', 'consent_service', 'consent_cookie' ),
			'catalog' => array( 'feed_enabled', 'feed_format', 'feed_schedule', 'id_format', 'brand_source', 'brand_fixed', 'condition', 'default_gpc', 'mpn_source', 'exclude_out_of_stock', 'include_shipping', 'attr_color', 'attr_size', 'attr_material', 'attr_pattern', 'attr_gender', 'attr_age_group' ),
			'tools'   => array( 'remove_data' ),
		);
	}

	/**
	 * Clean one value.
	 *
	 * @param string $key Key.
	 * @param mixed  $raw Raw value.
	 * @return mixed
	 */
	public static function clean( $key, $raw ) {
		$yes_no = array( 'capi_enabled', 'capi_pageview', 'advanced_matching', 'ldu', 'track_admins', 'feed_enabled', 'exclude_out_of_stock', 'include_shipping', 'remove_data' );
		$enums  = array(
			'consent_source' => array( 'auto', 'wp_consent_api', 'complianz', 'cookieyes', 'borlabs', 'rcb', 'cookie' ),
			'feed_format'    => array( 'xml', 'csv' ),
			'feed_schedule'  => array( 'hourly', 'twicedaily', 'daily' ),
			'id_format'      => array( 'id', 'sku', 'legacy' ),
			'condition'      => array( 'new', 'refurbished', 'used' ),
			'mpn_source'     => array( 'sku', 'none' ),
		);
		$defaults = Settings::defaults();
		if ( in_array( $key, $yes_no, true ) ) {
			return 'yes' === $raw ? 'yes' : 'no';
		}
		if ( isset( $enums[ $key ] ) ) {
			return in_array( $raw, $enums[ $key ], true ) ? $raw : $defaults[ $key ];
		}
		switch ( $key ) {
			case 'pixel_id':
			case 'default_gpc':
				return substr( preg_replace( '/\D/', '', (string) $raw ), 0, 20 );
			case 'test_event_code':
				return substr( preg_replace( '/[^A-Za-z0-9]/', '', (string) $raw ), 0, 40 );
			case 'events':
				$allowed = $defaults['events'];
				return array_values( array_intersect( $allowed, array_map( 'strval', (array) $raw ) ) );
			case 'consent_service':
				$v = sanitize_key( (string) $raw );
				return '' !== $v ? $v : 'facebook-pixel';
			case 'consent_cookie':
				return substr( preg_replace( '/[^A-Za-z0-9_\-.]/', '', (string) $raw ), 0, 100 );
			case 'brand_source':
				$v = (string) $raw;
				return in_array( $v, array( 'auto', 'fixed' ), true ) || preg_match( '/^attribute:pa_[a-z0-9_\-]+$/', $v ) ? $v : 'auto';
			case 'brand_fixed':
				return mb_substr( sanitize_text_field( (string) $raw ), 0, 100 );
			default:
				if ( 0 === strpos( $key, 'attr_' ) ) {
					$v = sanitize_title( (string) $raw );
					return preg_match( '/^pa_[a-z0-9_\-]+$/', $v ) ? $v : '';
				}
				return sanitize_text_field( (string) $raw );
		}
	}

	/**
	 * Save a tab.
	 */
	public static function save() {
		check_admin_referer( 'cartnorm_cp_save' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cartnorm-catalog-pixel' ) );
		}
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		$keys = self::tab_keys();
		if ( isset( $keys[ $tab ] ) ) {
			$raw  = isset( $_POST['cp'] ) && is_array( $_POST['cp'] ) ? map_deep( wp_unslash( $_POST['cp'] ), 'sanitize_text_field' ) : array();
			$vals = array();
			foreach ( $keys[ $tab ] as $k ) {
				if ( array_key_exists( $k, $raw ) ) {
					$vals[ $k ] = self::clean( $k, $raw[ $k ] );
				}
			}
			$before = Settings::all();
			Settings::update( $vals );
			if ( 'pixel' === $tab && ! defined( 'CARTNORM_CP_CAPI_TOKEN' ) ) {
				if ( ! empty( $_POST['cp_token_remove'] ) ) {
					Settings::set_token( '' );
				} elseif ( ! empty( $_POST['cp_token'] ) ) {
					// Tokens are long base64-like strings; keep only those characters.
					Settings::set_token( substr( preg_replace( '/[^A-Za-z0-9_\-.|]/', '', sanitize_text_field( wp_unslash( $_POST['cp_token'] ) ) ), 0, 512 ) );
					delete_option( \Cartnorm\CatalogPixel\Events\Queue::STATUS );
					\Cartnorm\CatalogPixel\Events\Queue::kick();
				}
			}
			if ( 'catalog' === $tab ) {
				Builder::ensure_schedule();
				$after = Settings::all();
				if ( 'yes' === $after['feed_enabled'] && array_intersect_key( $before, array_flip( $keys['catalog'] ) ) != array_intersect_key( $after, array_flip( $keys['catalog'] ) ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- array comparison.
					Builder::start( 'main', true );
				}
			}
			/**
			 * After settings of a tab were saved.
			 *
			 * @param string $tab Tab.
			 */
			do_action( 'cartnorm_cp_settings_saved', $tab );
		} else {
			/**
			 * Save an add-on tab (verify your own fields; the "cartnorm_cp_save" nonce and the capability were checked).
			 *
			 * @param string $tab Tab.
			 */
			do_action( 'cartnorm_cp_save_tab', $tab );
		}
		wp_safe_redirect( self::url( $tab, array( 'cp_msg' => 'saved' ) ) );
		exit;
	}

	/**
	 * Buttons.
	 */
	public static function action() {
		check_admin_referer( 'cartnorm_cp_action' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cartnorm-catalog-pixel' ) );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$tab  = 'tools';
		$args = array();
		switch ( $do ) {
			case 'rebuild':
				Builder::start( 'main', true );
				$tab  = 'catalog';
				$args = array( 'cp_msg' => 'rebuild' );
				break;
			case 'new_token':
				delete_option( Builder::TOKEN_OPTION );
				Builder::token();
				Builder::start( 'main', true );
				$tab  = 'catalog';
				$args = array( 'cp_msg' => 'token' );
				break;
			case 'test':
				$r    = Tools::test_event();
				$tab  = 'pixel';
				$args = array(
					'cp_text' => $r['message'],
					'cp_ok'   => $r['ok'] ? '1' : '0',
				);
				break;
			case 'migrate':
				$done = Tools::migrate();
				$args = array( 'cp_msg' => $done ? 'migrated' : 'nothing' );
				break;
			case 'site_check':
				$r = Tools::site_check();
				if ( ! $r['ok'] ) {
					/* translators: %s: error */
					$args = array( 'cp_text' => sprintf( __( 'The home page could not be loaded: %s', 'cartnorm-catalog-pixel' ), $r['error'] ), 'cp_ok' => '0' );
				} elseif ( $r['inits'] || $r['scripts'] ) {
					/* translators: %s: pixel IDs */
					$args = array( 'cp_text' => sprintf( __( 'Other Meta Pixel code found in your home page (Pixel IDs: %s). Remove it from your theme, tag manager or the other plugin so events are not counted twice.', 'cartnorm-catalog-pixel' ), $r['inits'] ? implode( ', ', $r['inits'] ) : '?' ), 'cp_ok' => '0' );
				} else {
					$args = array( 'cp_text' => __( 'No other Meta Pixel code found in your home page.', 'cartnorm-catalog-pixel' ) );
				}
				break;
			default:
				/**
				 * Add-on action button (the "cartnorm_cp_action" nonce and the capability were checked).
				 *
				 * @param string $do Action.
				 */
				do_action( 'cartnorm_cp_admin_action', $do );
		}
		if ( isset( $args['cp_text'] ) ) {
			self::flash( $args['cp_text'], ! isset( $args['cp_ok'] ) || '1' === $args['cp_ok'] );
			$args = array( 'cp_msg' => 'flash' );
		}
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}
}
