<?php
/**
 * Builds feed files in the background: 200 products per step, one step at a time, never on a page view.
 * The new file is written next to the old one and swapped in only when complete, so Meta never fetches a
 * half-written catalog. Product saves do not trigger anything (that is what made the official plugin heavy);
 * the file is rebuilt on schedule or on request.
 *
 * @package Cartnorm\CatalogPixel
 */

namespace Cartnorm\CatalogPixel\Feed;

use Cartnorm\CatalogPixel\Install;
use Cartnorm\CatalogPixel\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Builder.
 */
final class Builder {

	const HOOK_SCHEDULE = 'cartnorm_cp_feed_schedule';
	const HOOK_BATCH    = 'cartnorm_cp_feed_batch';
	const BATCH         = 200;
	const TIME_LIMIT    = 20;
	const TOKEN_OPTION  = 'cartnorm_cp_feed_token';
	const SAMPLES       = 1000;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::HOOK_SCHEDULE, array( __CLASS__, 'start_all' ) );
		add_action( self::HOOK_BATCH, array( __CLASS__, 'batch' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ), 20 );
	}

	/**
	 * Feeds to build (Pro adds language / country feeds and filtered feeds).
	 *
	 * @return array id => definition { id, label, format, columns, build (callable|null) }.
	 */
	public static function feeds() {
		$feeds = array();
		if ( 'yes' === Settings::get( 'feed_enabled' ) ) {
			$feeds['main'] = array(
				'id'      => 'main',
				'label'   => __( 'Main catalog', 'cartnorm-catalog-pixel' ),
				'format'  => 'csv' === Settings::get( 'feed_format' ) ? 'csv' : 'xml',
				'columns' => Item::COLUMNS,
				'build'   => null,
			);
		}
		/**
		 * Feeds to build.
		 *
		 * @param array $feeds id => definition.
		 */
		$feeds = (array) apply_filters( 'cartnorm_cp_feeds', $feeds );
		foreach ( $feeds as $id => $f ) {
			if ( ! preg_match( '/^[a-z0-9_]{1,40}$/', (string) $id ) ) {
				unset( $feeds[ $id ] );
				continue;
			}
			$feeds[ $id ] = wp_parse_args(
				$f,
				array(
					'id'      => $id,
					'label'   => $id,
					'format'  => 'csv',
					'columns' => Item::COLUMNS,
					'build'   => null,
				)
			);
		}
		return $feeds;
	}

	/**
	 * One feed definition.
	 *
	 * @param string $id Feed.
	 * @return array|null
	 */
	public static function feed( $id ) {
		$feeds = self::feeds();
		return isset( $feeds[ $id ] ) ? $feeds[ $id ] : null;
	}

	/**
	 * Recurring build on the chosen schedule (Meta fetches at most hourly anyway).
	 */
	public static function ensure_schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$intervals = array(
			'hourly'     => HOUR_IN_SECONDS,
			'twicedaily' => 12 * HOUR_IN_SECONDS,
			'daily'      => DAY_IN_SECONDS,
		);
		$schedule  = (string) Settings::get( 'feed_schedule' );
		$interval  = isset( $intervals[ $schedule ] ) ? $intervals[ $schedule ] : HOUR_IN_SECONDS;
		$stored    = (int) get_option( 'cartnorm_cp_feed_interval', 0 );
		$has       = as_has_scheduled_action( self::HOOK_SCHEDULE, array(), Install::AS_GROUP );
		if ( ! self::feeds() ) {
			if ( $has ) {
				as_unschedule_all_actions( self::HOOK_SCHEDULE, array(), Install::AS_GROUP );
			}
			return;
		}
		if ( $has && $stored === $interval ) {
			return;
		}
		as_unschedule_all_actions( self::HOOK_SCHEDULE, array(), Install::AS_GROUP );
		as_schedule_recurring_action( time() + 60, $interval, self::HOOK_SCHEDULE, array(), Install::AS_GROUP, true );
		update_option( 'cartnorm_cp_feed_interval', $interval, false );
	}

	/**
	 * Start every feed.
	 */
	public static function start_all() {
		foreach ( array_keys( self::feeds() ) as $id ) {
			self::start( $id );
		}
	}

	/**
	 * Folder for feed files (not listed, direct access denied where the server honours .htaccess).
	 *
	 * @return string
	 */
	public static function dir() {
		$up  = wp_upload_dir( null, false );
		$dir = trailingslashit( $up['basedir'] ) . 'cartnorm-catalog-pixel';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny guard files in our own folder.
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		return $dir;
	}

	/**
	 * Secret in the feed URL.
	 *
	 * @return string
	 */
	public static function token() {
		$t = (string) get_option( self::TOKEN_OPTION, '' );
		if ( ! preg_match( '/^[a-z0-9]{24}$/', $t ) ) {
			$t = strtolower( wp_generate_password( 24, false, false ) );
			update_option( self::TOKEN_OPTION, $t, false );
		}
		return $t;
	}

	/**
	 * Path of a feed file.
	 *
	 * @param array $feed Feed.
	 * @return string
	 */
	public static function file( array $feed ) {
		return self::dir() . '/' . $feed['id'] . '-' . self::token() . '.' . $feed['format'];
	}

	/**
	 * Public URL of a feed (served by Endpoint, which also logs Meta's fetches).
	 *
	 * @param string $id Feed.
	 * @return string
	 */
	public static function url( $id ) {
		return add_query_arg( 'cartnorm_cp_feed', $id . '-' . self::token(), home_url( '/' ) );
	}

	/**
	 * State option of a running build.
	 *
	 * @param string $id Feed.
	 * @return string
	 */
	private static function state_key( $id ) {
		return 'cartnorm_cp_feed_run_' . $id;
	}

	/**
	 * Info about the last finished build.
	 *
	 * @param string $id Feed.
	 * @return array
	 */
	public static function info( $id ) {
		return (array) get_option( 'cartnorm_cp_feed_info_' . $id, array() );
	}

	/**
	 * Problem report of the last finished build.
	 *
	 * @param string $id Feed.
	 * @return array { counts: code => n, samples: list of [product_id, code] }
	 */
	public static function report( $id ) {
		return wp_parse_args( (array) get_option( 'cartnorm_cp_feed_report_' . $id, array() ), array( 'counts' => array(), 'samples' => array() ) );
	}

	/**
	 * Running build (or null).
	 *
	 * @param string $id Feed.
	 * @return array|null
	 */
	public static function running( $id ) {
		$s = get_option( self::state_key( $id ) );
		return is_array( $s ) && ! empty( $s['run'] ) ? $s : null;
	}

	/**
	 * Start a build. A running build is left alone unless forced; a build that stopped (no step for
	 * 10 minutes, e.g. the server killed a step) is resumed where it was.
	 *
	 * @param string $id    Feed.
	 * @param bool   $force Restart a running build.
	 * @return bool Started or resumed.
	 */
	public static function start( $id, $force = false ) {
		$feed = self::feed( $id );
		if ( ! $feed ) {
			return false;
		}
		$old = self::running( $id );
		if ( $old && ! $force ) {
			if ( (int) $old['touched'] > time() - 10 * MINUTE_IN_SECONDS ) {
				return false; // Running.
			}
			delete_option( 'cartnorm_cp_feed_lock_' . $id ); // The stopped step's lock.
			self::enqueue( $id, $old['run'] );
			return true;
		}
		$run   = substr( md5( wp_generate_uuid4() ), 0, 12 );
		$final = self::file( $feed );
		// Temp files of older runs (each run writes its own file, a step still running keeps writing to its own).
		foreach ( (array) glob( self::dir() . '/' . $id . '-*.tmp' ) as $stale ) {
			if ( (int) filemtime( $stale ) < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( $stale );
			}
		}
		$tmp = $final . '.' . $run . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- streamed feed file in our own folder.
		if ( false === file_put_contents( $tmp, Writer::header( $feed['format'], $feed['columns'], get_bloginfo( 'name' ) ) ) ) {
			update_option( 'cartnorm_cp_feed_error_' . $id, __( 'The feed file could not be written. Check that the uploads folder is writable.', 'cartnorm-catalog-pixel' ), false );
			return false;
		}
		delete_option( 'cartnorm_cp_feed_error_' . $id );
		$state = array(
			'run'     => $run,
			'tmp'     => $tmp,
			'last_id' => 0,
			'started' => time(),
			'touched' => time(),
			'items'   => 0,
			'skipped' => 0,
			'counts'  => array(),
			'samples' => array(),
			'dupes'   => Item::duplicate_skus(),
			'total'   => self::count_products(),
			'size'    => self::BATCH,
			'offset'  => (int) filesize( $tmp ),
			'in_step' => 0,
		);
		update_option( self::state_key( $id ), $state, false );
		self::enqueue( $id, $run );
		return true;
	}

	/**
	 * Queue the next step.
	 *
	 * @param string $id  Feed.
	 * @param string $run Run.
	 */
	private static function enqueue( $id, $run ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK_BATCH, array( $id, $run ), Install::AS_GROUP );
		}
	}

	/**
	 * Published products to go through (for progress).
	 *
	 * @return int
	 */
	public static function count_products() {
		$c = wp_count_posts( 'product' );
		return isset( $c->publish ) ? (int) $c->publish : 0;
	}

	/**
	 * Is this run still the current one (re-read from the database)?
	 *
	 * @param string $id  Feed.
	 * @param string $run Run.
	 * @return bool
	 */
	private static function current( $id, $run ) {
		wp_cache_delete( self::state_key( $id ), 'options' );
		$s = self::running( $id );
		return $s && $s['run'] === $run;
	}

	/**
	 * One step. Safe against overlapping runs (each run has its own file and checks it is still current
	 * before saving or publishing) and against a step that dies half-way (the file is cut back to where the
	 * step began; a product that stops the step twice is skipped and reported).
	 *
	 * @param string $id  Feed.
	 * @param string $run Run.
	 * @return string continue | done | stale | busy
	 */
	public static function batch( $id, $run ) {
		$feed = self::feed( $id );
		if ( ! $feed ) {
			return 'stale';
		}
		$lock = 'cartnorm_cp_feed_lock_' . $id;
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( (int) get_option( $lock ) > time() - 300 ) {
				// Another step (perhaps of an older run) is working: try again shortly.
				if ( function_exists( 'as_schedule_single_action' ) && self::current( $id, $run ) ) {
					as_schedule_single_action( time() + 30, self::HOOK_BATCH, array( $id, $run ), Install::AS_GROUP );
				}
				return 'busy';
			}
			update_option( $lock, time(), false );
		}
		$t0 = microtime( true );
		try {
			if ( ! self::current( $id, $run ) ) {
				return 'stale';
			}
			$state = self::running( $id );
			if ( ! is_file( $state['tmp'] ) ) {
				delete_option( self::state_key( $id ) );
				return 'stale';
			}
			$size = isset( $state['size'] ) ? max( 1, (int) $state['size'] ) : self::BATCH;
			if ( ! empty( $state['in_step'] ) ) {
				// The previous step died: retry with fewer products; skip a single product that keeps failing.
				if ( 1 === $size ) {
					global $wpdb;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- next product ID.
					$bad = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT 1", (int) $state['last_id'] ) );
					if ( $bad ) {
						self::note( $state, $bad, 'crashed' );
						++$state['skipped'];
						$state['last_id'] = $bad;
						/* translators: %d: product ID */
						update_option( 'cartnorm_cp_feed_error_' . $id, sprintf( __( 'Product #%d stopped the catalog build (memory or time limit) and was left out.', 'cartnorm-catalog-pixel' ), $bad ), false );
					}
					$size = self::BATCH;
				} else {
					$size = max( 1, (int) floor( $size / 2 ) );
				}
			}
			// Cut the file back to the end of the last finished step, then mark the step as running.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed write.
			$fh = fopen( $state['tmp'], 'r+b' );
			if ( ! $fh ) {
				throw new \RuntimeException( 'Feed file not writable.' );
			}
			ftruncate( $fh, (int) $state['offset'] );
			fseek( $fh, 0, SEEK_END );
			$state['in_step'] = 1;
			$state['size']    = $size;
			$state['touched'] = time();
			update_option( self::state_key( $id ), $state, false );

			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- ID paging of published products; cached per step below.
			$ids          = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d", (int) $state['last_id'], $size ) ) );
			$ctx          = Item::context();
			$ctx['dupes'] = (array) $state['dupes'];
			$ctx['feed']  = $feed;
			if ( $ids ) {
				_prime_post_caches( $ids, true, true );
			}
			/**
			 * Before a step of a feed (e.g. switch language for a translated feed).
			 *
			 * @param array $feed Feed.
			 */
			do_action( 'cartnorm_cp_feed_step_start', $feed );
			$stopped_early = false;
			foreach ( $ids as $pid ) {
				$product = wc_get_product( $pid );
				if ( $product ) {
					try {
						$res = is_callable( $feed['build'] ) ? call_user_func_array( $feed['build'], array( $product, &$ctx ) ) : Item::build( $product, $ctx );
					} catch ( \Throwable $e ) {
						$res = array( 'rows' => array(), 'skipped' => array( array( $pid, 'crashed' ) ) );
					}
					foreach ( (array) $res['rows'] as $r ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
						fwrite( $fh, Writer::row( $feed['format'], $feed['columns'], $r[0] ) );
						++$state['items'];
						foreach ( (array) $r[1] as $code ) {
							self::note( $state, (int) $r[2], $code );
						}
					}
					foreach ( (array) $res['skipped'] as $sk ) {
						++$state['skipped'];
						self::note( $state, (int) $sk[0], (string) $sk[1] );
					}
				}
				$state['last_id'] = $pid;
				if ( microtime( true ) - $t0 > self::TIME_LIMIT ) {
					$stopped_early = true;
					break;
				}
			}
			/**
			 * After a step of a feed.
			 *
			 * @param array $feed Feed.
			 */
			do_action( 'cartnorm_cp_feed_step_end', $feed );
			fflush( $fh );
			$state['offset'] = (int) ftell( $fh );
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( ! self::current( $id, $run ) ) {
				wp_delete_file( $state['tmp'] ); // Replaced by a newer run meanwhile.
				return 'stale';
			}
			$state['in_step'] = 0;
			$state['touched'] = time();
			if ( ! $stopped_early && count( $ids ) < $size ) {
				self::finish( $feed, $state );
				return 'done';
			}
			update_option( self::state_key( $id ), $state, false );
			self::enqueue( $id, $run );
			return 'continue';
		} catch ( \Throwable $e ) {
			update_option( 'cartnorm_cp_feed_error_' . $id, $e->getMessage(), false );
			delete_option( self::state_key( $id ) );
			return 'stale';
		} finally {
			delete_option( $lock );
			if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}
	}

	/**
	 * Count a problem and keep a sample.
	 *
	 * @param array  $state State.
	 * @param int    $pid   Product.
	 * @param string $code  Code.
	 */
	private static function note( array &$state, $pid, $code ) {
		$state['counts'][ $code ] = isset( $state['counts'][ $code ] ) ? $state['counts'][ $code ] + 1 : 1;
		// Up to 50 examples per problem, so every problem has some to open.
		if ( $state['counts'][ $code ] <= 50 && count( $state['samples'] ) < self::SAMPLES ) {
			$state['samples'][] = array( $pid, $code );
		}
	}

	/**
	 * Close the file and swap it in.
	 *
	 * @param array $feed  Feed.
	 * @param array $state State.
	 */
	private static function finish( array $feed, array $state ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $state['tmp'], Writer::footer( $feed['format'] ), FILE_APPEND );
		$final = self::file( $feed );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic swap in the same folder.
		if ( ! rename( $state['tmp'], $final ) ) {
			update_option( 'cartnorm_cp_feed_error_' . $feed['id'], __( 'The finished feed file could not replace the old one.', 'cartnorm-catalog-pixel' ), false );
			delete_option( self::state_key( $feed['id'] ) );
			return;
		}
		// Files of an older secret or format.
		foreach ( (array) glob( self::dir() . '/' . $feed['id'] . '-*' ) as $f ) {
			if ( $f !== $final && '.tmp' !== substr( $f, -4 ) ) {
				wp_delete_file( $f );
			}
		}
		if ( empty( $state['counts']['crashed'] ) ) {
			delete_option( 'cartnorm_cp_feed_error_' . $feed['id'] );
		}
		update_option(
			'cartnorm_cp_feed_info_' . $feed['id'],
			array(
				'time'     => time(),
				'items'    => (int) $state['items'],
				'skipped'  => (int) $state['skipped'],
				'seconds'  => time() - (int) $state['started'],
				'size'     => (int) filesize( $final ),
				'format'   => $feed['format'],
				'warnings' => array_sum( array_intersect_key( $state['counts'], Item::warnings() ) ),
			),
			false
		);
		update_option(
			'cartnorm_cp_feed_report_' . $feed['id'],
			array(
				'counts'  => $state['counts'],
				'samples' => $state['samples'],
			),
			false
		);
		delete_option( self::state_key( $feed['id'] ) );
		/**
		 * A feed file was rebuilt.
		 *
		 * @param array $feed  Feed.
		 * @param array $state Final counts.
		 */
		do_action( 'cartnorm_cp_feed_built', $feed, $state );
	}
}
