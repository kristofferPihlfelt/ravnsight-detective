<?php
/**
 * Environment reasoning for Investigation Mode. A real diagnostician knows the
 * site's configuration — debug visibility, PHP version, memory, object cache,
 * recent environment changes — because those are exactly what the investigated
 * problems tend to stem from. This is INTERNAL intelligence: it is never shown as
 * a panel, only woven into a report as evidence when it is relevant to the chosen
 * problem (and it explains a thin result: low traffic = little to correlate).
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation;

use Ravnsight\Detective\Core\Migrator;

defined( 'ABSPATH' ) || exit;

final class Environment {

	/** Below this much RAM, blank-page-under-load becomes plausible. */
	const LOW_MEMORY_MB = 128;

	/** Below this many observed events, correlation is thin. */
	const LOW_DATA = 5;

	/** Whether PHP errors are rendered to visitors (a frequent white-screen cause). */
	public static function debug_visible_to_visitors() {
		return ( defined( 'WP_DEBUG' ) && WP_DEBUG )
			&& ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY );
	}

	/**
	 * Effective memory limit in MB (0 = unlimited/unknown). Reads the REAL PHP
	 * `memory_limit` (ini), not the WP_MEMORY_LIMIT constant — the latter defaults
	 * to 40M and is only WordPress's front-end floor, not the ceiling PHP enforces.
	 */
	public static function memory_limit_mb() {
		return \Ravnsight\Detective\Isolation\Probe::mem_limit_mb();
	}

	/** A persistent (external) object cache in use? */
	public static function has_object_cache() {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}

	/** Known caching plugins, folder slug => human name. */
	private static function cache_plugin_map() {
		return array(
			'w3-total-cache'            => 'W3 Total Cache',
			'wp-super-cache'            => 'WP Super Cache',
			'wp-fastest-cache'          => 'WP Fastest Cache',
			'litespeed-cache'           => 'LiteSpeed Cache',
			'wp-rocket'                 => 'WP Rocket',
			'wp-optimize'               => 'WP-Optimize',
			'cache-enabler'             => 'Cache Enabler',
			'comet-cache'               => 'Comet Cache',
			'breeze'                    => 'Breeze',
			'swift-performance-lite'    => 'Swift Performance',
			'sg-cachepress'             => 'SiteGround Optimizer',
			'nitropack'                 => 'NitroPack',
			'wp-cloudflare-page-cache'  => 'Super Page Cache for Cloudflare',
			'redis-cache'               => 'Redis Object Cache',
			'hummingbird-performance'   => 'Hummingbird',
			'autoptimize'               => 'Autoptimize',
		);
	}

	/**
	 * Every caching layer we can see between an edit and a visitor: active cache
	 * plugins, a page-cache drop-in, a persistent object cache, and known managed-host
	 * caches. This is what makes "it shows for me but not for visitors" happen.
	 *
	 * @return array<int, string> human labels
	 */
	public static function cache_layers() {
		$layers = array();

		$active = \Ravnsight\Detective\Support\PluginInventory::active_basenames();
		$slugs  = array();
		foreach ( $active as $basename ) {
			$slugs[ strtok( (string) $basename, '/' ) ] = true;
		}
		foreach ( self::cache_plugin_map() as $slug => $name ) {
			if ( isset( $slugs[ $slug ] ) ) {
				$layers[] = $name;
			}
		}

		// Page-cache drop-in (WP_CACHE + advanced-cache.php) — full-page HTML cache.
		if ( defined( 'WP_CACHE' ) && WP_CACHE && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ) ) {
			$layers[] = __( 'Full-page cache (advanced-cache.php)', 'ravnsight-detective' );
		}

		// Persistent object cache drop-in.
		if ( file_exists( WP_CONTENT_DIR . '/object-cache.php' ) ) {
			$layers[] = __( 'Persistent object cache', 'ravnsight-detective' );
		}

		// Known managed-host edge caches (detected by their own constants).
		$host = null;
		if ( defined( 'WPE_APIKEY' ) || class_exists( 'WpeCommon' ) ) {
			$host = 'WP Engine';
		} elseif ( defined( 'KINSTAMU_VERSION' ) || defined( 'KINSTA_CDN_USERID' ) ) {
			$host = 'Kinsta';
		} elseif ( defined( 'SiteGround_Optimizer\VERSION' ) || defined( 'SG_CACHEPRESS_ENV' ) ) {
			$host = 'SiteGround';
		} elseif ( defined( 'PAGELYDEV' ) || defined( 'PRESSABLE_API_URL' ) ) {
			$host = 'Pressable';
		}
		if ( $host ) {
			$layers[] = sprintf( /* translators: %s: host name */ __( '%s server cache', 'ravnsight-detective' ), $host );
		}

		return array_values( array_unique( $layers ) );
	}

	/** Most recent PHP/core (server/core) change from the context, or null. */
	private static function recent_env_change( Context $context ) {
		foreach ( $context->changes as $change ) {
			if ( in_array( (string) $change->component_type, array( 'server', 'core' ), true ) ) {
				return $change;
			}
		}
		return null;
	}

	/**
	 * The "a PHP upgrade broke a plugin" diagnosis: PHP changed, and a plugin/theme
	 * then began throwing deprecations/warnings/fatals right after. That combination
	 * is not a coincidence — it is the cause. Returns the structured finding or null.
	 *
	 * @return array{version:string, when:int, component:string, comp_type:string, err_type:string, signal:object}|null
	 */
	public static function php_upgrade_diagnosis( Context $context ) {
		$php_change = null;
		foreach ( $context->changes as $c ) {
			if ( 'change.php_version' === (string) $c->type || ( 'php' === (string) $c->component_id && 'server' === (string) $c->component_type ) ) {
				$php_change = $c;
				break;
			}
		}
		if ( ! $php_change ) {
			return null;
		}
		$ctx     = json_decode( (string) $php_change->context, true );
		$version = is_array( $ctx ) ? (string) ( $ctx['to'] ?? '' ) : '';
		if ( '' === $version ) {
			$version = PHP_VERSION;
		}
		$when = (int) $php_change->last_seen;

		// A plugin/theme error that appeared at or after the PHP change (small grace).
		foreach ( $context->signals as $s ) {
			$type = (string) $s->type;
			$is_php_err = 0 === strpos( $type, 'error.php_deprecated' )
				|| 0 === strpos( $type, 'error.php_warning' )
				|| 0 === strpos( $type, 'error.php_fatal' );
			if ( ! $is_php_err ) {
				continue;
			}
			if ( ! in_array( (string) $s->component_type, array( 'plugin', 'theme' ), true ) || '' === (string) $s->component_id ) {
				continue;
			}
			if ( (int) $s->first_seen < $when - HOUR_IN_SECONDS ) {
				continue; // predates the upgrade → not caused by it
			}
			return array(
				'version'   => $version,
				'when'      => $when,
				'component' => (string) $s->component_id,
				'comp_type' => (string) $s->component_type,
				'err_type'  => $type,
				'signal'    => $s,
			);
		}
		return null;
	}

	/**
	 * How much Detective has actually observed over the correlation window.
	 *
	 * @return array{events:int}
	 */
	public static function data_volume( $window_days = 7 ) {
		global $wpdb;
		$table = Migrator::table( 'signals' );
		$since = time() - (int) $window_days * DAY_IN_SECONDS;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin-only read.
		$events = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE last_seen >= %d', $table, $since ) );
		// phpcs:enable
		return array( 'events' => $events );
	}

	/**
	 * Weave environment-aware evidence into a report — only what is relevant to the
	 * chosen problem, and only when actually present.
	 */
	public static function augment( Report $report, Context $context ) {
		$key = $report->problem_key;

		// The engine's own conclusion: a PHP upgrade that a plugin/theme can't handle.
		// This is a real cause with a real mechanism, so it becomes the headline.
		if ( in_array( $key, array( 'white_screen', 'after_update' ), true ) ) {
			$php = self::php_upgrade_diagnosis( $context );
			if ( $php ) {
				$kind = false !== strpos( $php['err_type'], 'deprecated' )
					? __( 'deprecation notices', 'ravnsight-detective' )
					: ( false !== strpos( $php['err_type'], 'fatal' ) ? __( 'fatal errors', 'ravnsight-detective' ) : __( 'errors', 'ravnsight-detective' ) );
				$report->add_evidence( '+', sprintf(
					/* translators: 1: PHP version, 2: relative time, 3: component, 4: error kind */
					__( 'PHP was updated to %1$s %2$s, and %3$s began throwing %4$s right after — it most likely does not support PHP %1$s yet. Update %3$s (or revert PHP) to fix it.', 'ravnsight-detective' ),
					$php['version'],
					self::ago( $php['when'] ),
					$php['component'],
					$kind
				) );
				// Own the conclusion unless an isolation test already proved something.
				if ( Confidence::rank( $report->confidence ) < Confidence::rank( Confidence::CONFIRMED ) ) {
					$report->hypothesis(
						sprintf(
							/* translators: 1: component, 2: PHP version */
							__( 'Likely cause: %1$s is not compatible with PHP %2$s', 'ravnsight-detective' ),
							$php['component'],
							$php['version']
						),
						$report->has_hypothesis && Confidence::rank( $report->confidence ) >= Confidence::rank( Confidence::MEDIUM ) ? $report->confidence : Confidence::MEDIUM,
						'' !== (string) $report->suspect ? $report->suspect : $php['component']
					);
				}
				if ( 'plugin' === $php['comp_type'] && empty( $report->test ) ) {
					$report->test = array(
						'kind'      => 'isolation',
						'slug'      => $php['component'],
						'signal_id' => (int) $php['signal']->id,
						'label'     => sprintf( /* translators: %s: plugin */ __( 'Test the site without %s', 'ravnsight-detective' ), $php['component'] ),
					);
				}
			}
		}

		if ( 'white_screen' === $key ) {
			if ( self::debug_visible_to_visitors() ) {
				$report->add_evidence( '+', __( 'Debug output is visible to visitors (WP_DEBUG_DISPLAY on): a PHP notice or fatal renders on the page and reads as a broken or white screen. Turn display off and log instead.', 'ravnsight-detective' ) );
			}
			$mem = self::memory_limit_mb();
			if ( $mem > 0 && $mem < self::LOW_MEMORY_MB ) {
				$report->add_evidence( '?', sprintf( /* translators: %d: MB */ __( 'Memory limit is only %d MB — under load a request can be killed mid-render and return a blank page.', 'ravnsight-detective' ), $mem ) );
			}
			// Only add the generic environment note when the sharper PHP diagnosis didn't fire.
			if ( ! self::php_upgrade_diagnosis( $context ) ) {
				$env = self::recent_env_change( $context );
				if ( $env ) {
					$report->add_evidence( '?', sprintf(
						/* translators: 1: component (php/core), 2: relative time */
						__( '%1$s changed %2$s — a plugin or theme that worked before can suddenly fatal on a new PHP or WordPress version, with no change to its own code.', 'ravnsight-detective' ),
						'php' === (string) $env->component_id ? 'PHP' : ( (string) $env->component_id ?: __( 'The environment', 'ravnsight-detective' ) ),
						self::ago( (int) $env->last_seen )
					) );
				}
			}
		}

		if ( 'after_update' === $key && array() === $context->changes ) {
			$report->add_evidence( '-', __( 'No plugin, theme, core or PHP change is recorded in the window — it does not look like an after-update regression. Try "Error or white screen" for a code-based diagnosis.', 'ravnsight-detective' ) );
		}

		if ( 'slow_page' === $key ) {
			if ( ! self::has_object_cache() ) {
				$report->add_evidence( '?', __( 'No persistent object cache: repeated queries hit the database on every load — measure the page to see if the database is the bottleneck.', 'ravnsight-detective' ) );
			}
			$mem = self::memory_limit_mb();
			if ( $mem > 0 && $mem < self::LOW_MEMORY_MB ) {
				$report->add_evidence( '?', sprintf( /* translators: %d: MB */ __( 'Memory limit is only %d MB — heavy pages can hit it and slow down or fail outright.', 'ravnsight-detective' ), $mem ) );
			}
		}

		// Universal: explain a thin result rather than looking broken.
		$vol = self::data_volume();
		if ( $vol['events'] < self::LOW_DATA ) {
			$report->add_evidence( '?', sprintf(
				/* translators: %d: number of events */
				__( 'Only %d event(s) recorded recently — on a low-traffic site there may be little to correlate. Reproduce the issue once and run this again.', 'ravnsight-detective' ),
				$vol['events']
			) );
		}
	}

	private static function ago( $ts ) {
		$ts = (int) $ts;
		if ( $ts <= 0 ) {
			return __( 'recently', 'ravnsight-detective' );
		}
		return sprintf( /* translators: %s: human time diff */ __( '%s ago', 'ravnsight-detective' ), human_time_diff( $ts, time() ) );
	}
}
