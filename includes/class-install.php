<?php
/**
 * Install: the event queue table (also the short diagnostic log). Upgrades when the stored DB version is
 * behind. Deactivation stops the background jobs; data is removed only on uninstall when the shop opted in.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel;

defined( 'ABSPATH' ) || exit;

/**
 * Install.
 */
final class Install {

	const OPTION_DB = 'cartnorm_cp_db_version';
	const OPTION_ERROR    = 'cartnorm_cp_install_error';
	const RETRY_TRANSIENT = 'cartnorm_cp_install_retry';
	const RETRY_EVERY     = 600;
	const RETRY_ACTION    = 'cartnorm_cp_install_retry';
	const AS_GROUP  = 'cartnorm-catalog-pixel';

	/**
	 * Activation.
	 *
	 * @param bool $network Network-wide.
	 */
	public static function activate( $network = false ) {
		if ( is_multisite() && $network ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog ) {
				switch_to_blog( $blog );
				self::install();
				restore_current_blog();
			}
			return;
		}
		self::install();
	}

	/**
	 * Deactivation: stop our scheduled jobs (settings and data stay).
	 *
	 * @param bool $network Network-wide.
	 */
	public static function deactivate( $network = false ) {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		if ( is_multisite() && $network ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog ) {
				switch_to_blog( $blog );
				as_unschedule_all_actions( '', array(), self::AS_GROUP );
				restore_current_blog();
			}
			return;
		}
		as_unschedule_all_actions( '', array(), self::AS_GROUP );
	}

	/**
	 * Hook for the retry button. The notice itself is added by maybe_upgrade() only while tables are missing.
	 */
	public static function init() {
		add_action( 'admin_post_' . self::RETRY_ACTION, array( __CLASS__, 'handle_retry' ) );
	}

	/**
	 * Whether the tables are installed and current.
	 *
	 * @return bool
	 */
	public static function ready() {
		return (int) get_option( self::OPTION_DB, 0 ) >= CARTNORM_CP_DB_VERSION;
	}

	/**
	 * Install or upgrade when the stored DB version is behind. After a failure, retried at most every
	 * RETRY_EVERY seconds so a database that refuses CREATE is not hit on every request.
	 *
	 * @return bool Whether the tables are ready.
	 */
	public static function maybe_upgrade() {
		if ( self::ready() ) {
			return true;
		}
		// Only while the tables are missing does the plugin add an admin notice.
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		if ( get_transient( self::RETRY_TRANSIENT ) ) {
			return false;
		}
		return self::install();
	}

	/**
	 * Queue table name.
	 *
	 * @return string
	 */
	public static function queue_table() {
		global $wpdb;
		return $wpdb->prefix . 'cartnorm_cp_queue';
	}

	/**
	 * Create / update tables, then verify them. The DB version is stored only when every table and column
	 * exists, so a failed creation is retried instead of being taken for done.
	 *
	 * @return bool Whether every table and column exists afterwards.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$t       = self::queue_table();
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  pixel_id varchar(32) NOT NULL DEFAULT '',
  event_name varchar(40) NOT NULL DEFAULT '',
  event_id varchar(64) NOT NULL DEFAULT '',
  payload longtext NOT NULL,
  state varchar(12) NOT NULL DEFAULT 'queued',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  created_at bigint(20) unsigned NOT NULL DEFAULT 0,
  next_at bigint(20) unsigned NOT NULL DEFAULT 0,
  sent_at bigint(20) unsigned NOT NULL DEFAULT 0,
  error varchar(255) NOT NULL DEFAULT '',
  src char(12) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY event_unique (pixel_id,event_name,event_id),
  KEY state_next (state,next_at),
  KEY created (created_at),
  KEY src_created (src,created_at)
) {$charset};"
		);
		$db_error = (string) $wpdb->last_error; // Before verify() runs its own queries.
		$missing  = self::verify();
		if ( $missing ) {
			update_option(
				self::OPTION_ERROR,
				array(
					'missing' => $missing,
					'db'      => sanitize_text_field( $db_error ),
					'time'    => time(),
				),
				false
			);
			set_transient( self::RETRY_TRANSIENT, 1, self::RETRY_EVERY );
			return false;
		}
		delete_option( self::OPTION_ERROR );
		delete_transient( self::RETRY_TRANSIENT );
		update_option( self::OPTION_DB, CARTNORM_CP_DB_VERSION, true ); // Autoloaded: read on every request.
		return true;
	}

	/**
	 * Expected tables and the columns each must have.
	 *
	 * @return array<string, string[]> Full table name => column names.
	 */
	public static function schema() {
		return array(
			self::queue_table() => array( 'id', 'pixel_id', 'event_name', 'event_id', 'payload', 'state', 'attempts', 'created_at', 'next_at', 'sent_at', 'error', 'src' ),
		);
	}

	/**
	 * Check that every table and column exists.
	 *
	 * @return string[] Missing items ("table" or "table.column"); empty when complete.
	 */
	public static function verify() {
		global $wpdb;
		$missing = array();
		foreach ( self::schema() as $table => $columns ) {
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check during install.
			if ( $exists !== $table ) {
				$missing[] = $table;
				continue;
			}
			$have = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check during install.
			foreach ( array_diff( $columns, (array) $have ) as $column ) {
				$missing[] = $table . '.' . $column;
			}
		}
		return $missing;
	}

	/**
	 * Notice for administrators while the tables are missing: Plugins screen, dashboard and our screen.
	 */
	public static function notice() {
		if ( self::ready() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! ( in_array( $screen->id, array( 'plugins', 'plugins-network', 'dashboard' ), true ) || false !== strpos( (string) $screen->id, 'cartnorm-catalog-pixel' ) ) ) {
			return;
		}
		$error   = get_option( self::OPTION_ERROR );
		$missing = is_array( $error ) && ! empty( $error['missing'] ) ? implode( ', ', array_map( 'strval', (array) $error['missing'] ) ) : '';
		$db      = is_array( $error ) && ! empty( $error['db'] ) ? (string) $error['db'] : '';
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Cartnorm Catalog & Pixel could not create its database tables.', 'cartnorm-catalog-pixel' ) . '</strong> ';
		echo esc_html__( 'Tracking and the catalog feed are paused until the tables exist. Please make sure the database user is allowed to create and alter tables, then try again.', 'cartnorm-catalog-pixel' ) . '</p>';
		if ( '' !== $missing ) {
			/* translators: %s: list of missing database tables or columns. */
			echo '<p>' . esc_html( sprintf( __( 'Missing: %s', 'cartnorm-catalog-pixel' ), $missing ) ) . '</p>';
		}
		if ( '' !== $db ) {
			/* translators: %s: database error message. */
			echo '<p>' . esc_html( sprintf( __( 'Database error: %s', 'cartnorm-catalog-pixel' ), $db ) ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::RETRY_ACTION ) . '" />';
		wp_nonce_field( self::RETRY_ACTION );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Try again', 'cartnorm-catalog-pixel' ) . '</button></p></form></div>';
	}

	/**
	 * "Try again" button.
	 */
	public static function handle_retry() {
		check_admin_referer( self::RETRY_ACTION );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cartnorm-catalog-pixel' ) );
		}
		self::install();
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
		exit;
	}
}
