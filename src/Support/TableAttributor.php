<?php
/**
 * Database-error attribution via the TABLE name.
 *
 * A failing SQL query is recorded at shutdown ($EZSQL_ERROR), where a backtrace
 * is the shutdown stack — useless for attribution. But the query itself names the
 * table, and a table almost always belongs to the plugin that created it. So we
 * attribute from the table: parse the table, strip the site's $wpdb prefix, and
 * map the bare token to the owning plugin via an index BUILT FROM THE INSTALLED
 * PLUGINS (scan their source for the tables they declare), with a small known-map
 * fallback and finally the raw token. This is the core diagnostic value of the
 * plugin: not "a database error happened" but WHICH plugin and WHY.
 *
 * Split so the mapping logic is pure (unit-testable without WordPress) and only
 * index-building + option caching touch WP. Index building runs off the hot path
 * (activation/upgrade + a throttled admin rebuild), never inline at shutdown.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

defined( 'ABSPATH' ) || exit;

final class TableAttributor {

	/** Cached {bare-token => plugin-slug} index, built from installed plugins. */
	const OPTION = 'ravndet_table_index';

	/** Max files + bytes to scan per plugin when building the index (off hot path). */
	const MAX_FILES_PER_PLUGIN = 400;
	const MAX_BYTES_PER_FILE   = 262144;

	/* ---------------------------------------------------------------------
	 * PURE logic (no WordPress) — unit-tested in tests/unit/db-attribution-test.php
	 * ------------------------------------------------------------------- */

	/**
	 * First table token in a SQL statement (still carrying the site prefix),
	 * or '' when none can be found.
	 *
	 * @param string $query Raw SQL.
	 * @return string
	 */
	public static function table_from_query( $query ) {
		// Drop backticks so `db`.`table` and `table` parse the same, then match the
		// token after the first table-introducing keyword.
		$q = str_replace( '`', '', (string) $query );
		if ( ! preg_match( '/\b(?:FROM|INTO|UPDATE|TABLE|REPLACE\s+INTO|DESCRIBE|DESC|JOIN)\s+([A-Za-z0-9_$.]+)/i', $q, $m ) ) {
			return '';
		}
		$table = $m[1];
		// Schema-qualified (db.table) → keep the table part only.
		if ( str_contains( $table, '.' ) ) {
			$table = (string) substr( strrchr( $table, '.' ), 1 );
		}
		// A bare placeholder like IF (from "DESCRIBE IF ...") is not a table.
		return $table;
	}

	/**
	 * Strip any of the site's $wpdb prefixes from a table token, longest first.
	 *
	 * @param string             $table    Table token (e.g. 'wp_2_wfconfig').
	 * @param array<int, string> $prefixes Candidate prefixes (prefix, base_prefix).
	 * @return string Bare token (e.g. 'wfconfig'), or the input unchanged.
	 */
	public static function strip_prefix( $table, array $prefixes ) {
		$prefixes = array_values( array_filter( array_unique( $prefixes ) ) );
		usort( $prefixes, static fn( $a, $b ) => strlen( $b ) - strlen( $a ) );
		foreach ( $prefixes as $p ) {
			if ( '' !== $p && str_starts_with( $table, $p ) ) {
				return substr( $table, strlen( $p ) );
			}
		}
		return $table;
	}

	/**
	 * Bare table tokens a plugin's source DECLARES: the string that follows a
	 * $wpdb->prefix / $wpdb->base_prefix marker, in either concatenation or
	 * interpolation form.
	 *
	 * @param string $code PHP source.
	 * @return array<int, string> Unique lowercase tokens.
	 */
	public static function tokens_in_source( $code ) {
		$code   = (string) $code;
		$tokens = array();

		// $wpdb->prefix . 'token'   /   $wpdb->base_prefix . "token"
		if ( preg_match_all( '/\$wpdb->(?:base_)?prefix\s*\.\s*[\'"]([a-z0-9_]+)/i', $code, $m ) ) {
			$tokens = array_merge( $tokens, $m[1] );
		}
		// "{$wpdb->prefix}token"   (interpolation)
		if ( preg_match_all( '/\{\$wpdb->(?:base_)?prefix\}([a-z0-9_]+)/i', $code, $m ) ) {
			$tokens = array_merge( $tokens, $m[1] );
		}

		$tokens = array_map( 'strtolower', $tokens );

		return array_values( array_unique( array_filter( $tokens ) ) );
	}

	/**
	 * Last-resort token-prefix → owning plugin, for common plugins whose source
	 * scan was inconclusive (bundled libraries, must-use, odd declarations).
	 * Keyed by the start of the bare token; longest key wins at match time.
	 *
	 * @return array<string, array{name: string, slug: string}>
	 */
	public static function known_map() {
		return array(
			'wfls_'            => array( 'name' => 'Wordfence Login Security', 'slug' => 'wordfence-login-security' ),
			'wf'               => array( 'name' => 'Wordfence', 'slug' => 'wordfence' ),
			'woocommerce_'     => array( 'name' => 'WooCommerce', 'slug' => 'woocommerce' ),
			'wc_'              => array( 'name' => 'WooCommerce', 'slug' => 'woocommerce' ),
			'actionscheduler_' => array( 'name' => 'Action Scheduler', 'slug' => 'woocommerce' ),
			'yoast_'           => array( 'name' => 'Yoast SEO', 'slug' => 'wordpress-seo' ),
			'wpseo'            => array( 'name' => 'Yoast SEO', 'slug' => 'wordpress-seo' ),
			'gf_'              => array( 'name' => 'Gravity Forms', 'slug' => 'gravityforms' ),
			'rg_'              => array( 'name' => 'Gravity Forms', 'slug' => 'gravityforms' ),
			'frm_'             => array( 'name' => 'Formidable Forms', 'slug' => 'formidable' ),
			'nf3_'             => array( 'name' => 'Ninja Forms', 'slug' => 'ninja-forms' ),
			'wpforms_'         => array( 'name' => 'WPForms', 'slug' => 'wpforms-lite' ),
			'redirection_'     => array( 'name' => 'Redirection', 'slug' => 'redirection' ),
			'itsec_'           => array( 'name' => 'Solid Security', 'slug' => 'better-wp-security' ),
			'aiowps_'          => array( 'name' => 'All-In-One WP Security', 'slug' => 'all-in-one-wp-security-and-firewall' ),
			'jetpack_'         => array( 'name' => 'Jetpack', 'slug' => 'jetpack' ),
			'mailchimp_'       => array( 'name' => 'Mailchimp for WP', 'slug' => 'mailchimp-for-wp' ),
			'ewww'             => array( 'name' => 'EWWW Image Optimizer', 'slug' => 'ewww-image-optimizer' ),
			'duplicator_'      => array( 'name' => 'Duplicator', 'slug' => 'duplicator' ),
		);
	}

	/**
	 * Map a bare token to an owning plugin using the installed-plugin index first,
	 * then the known-map fallback.
	 *
	 * @param string                                             $token     Bare table token.
	 * @param array<string, string>                              $index     {token => slug} from installed plugins.
	 * @param array<string, array{name: string, slug: string}>  $known_map Fallback.
	 * @return array{slug: string, source: string} slug '' when unknown; source is 'index'|'known'|''.
	 */
	public static function match_token( $token, array $index, array $known_map ) {
		$token = strtolower( (string) $token );
		if ( '' === $token ) {
			return array( 'slug' => '', 'source' => '' );
		}
		if ( isset( $index[ $token ] ) && '' !== $index[ $token ] ) {
			return array( 'slug' => (string) $index[ $token ], 'source' => 'index' );
		}
		// Known-map: exact token or longest prefix key that the token starts with.
		$keys = array_keys( $known_map );
		usort( $keys, static fn( $a, $b ) => strlen( $b ) - strlen( $a ) );
		foreach ( $keys as $key ) {
			if ( $token === $key || str_starts_with( $token, $key ) ) {
				return array( 'slug' => (string) $known_map[ $key ]['slug'], 'source' => 'known' );
			}
		}
		return array( 'slug' => '', 'source' => '' );
	}

	/* ---------------------------------------------------------------------
	 * WordPress-dependent: index cache + build + resolve
	 * ------------------------------------------------------------------- */

	/**
	 * Cached {token => slug} index. Never builds inline (callers run at shutdown);
	 * returns an empty array until a scheduled/admin build populates it.
	 *
	 * @return array<string, string>
	 */
	public static function index() {
		$idx = get_option( self::OPTION, null );

		return is_array( $idx ) ? $idx : array();
	}

	/** Drop the cached index so it is rebuilt off the hot path. */
	public static function flush() {
		delete_option( self::OPTION );
	}

	/**
	 * Register index maintenance. Admin/cron only — the front end never builds,
	 * it only reads the (non-autoloaded) cached option when a db error occurs.
	 */
	public static function register_maintenance() {
		add_action( 'activated_plugin', array( self::class, 'flush' ) );
		add_action( 'deactivated_plugin', array( self::class, 'flush' ) );
		add_action( 'upgrader_process_complete', array( self::class, 'flush' ) );
		add_action( 'admin_init', array( self::class, 'maybe_build' ) );
	}

	/** Build the index when missing, or at most once a day, on admin page loads. */
	public static function maybe_build() {
		if ( is_array( get_option( self::OPTION, null ) ) && get_transient( 'ravndet_table_index_fresh' ) ) {
			return;
		}
		self::build_index();
		set_transient( 'ravndet_table_index_fresh', 1, DAY_IN_SECONDS );
	}

	/**
	 * Build the {token => slug} index by scanning each active plugin's source for
	 * the tables it declares. Off the hot path only (activation/upgrade/admin).
	 *
	 * @return array<string, string>
	 */
	public static function build_index() {
		$index = array();
		try {
			$plugins_dir = wp_normalize_path( WP_PLUGIN_DIR );
			foreach ( PluginInventory::active_basenames() as $basename ) {
				$slug = strtok( (string) $basename, '/' );
				if ( ! $slug || str_contains( $basename, '/' ) === false ) {
					// Single-file plugin (no own directory → no own tables to scan).
					continue;
				}
				$dir = $plugins_dir . '/' . $slug;
				foreach ( self::scan_tokens( $dir ) as $token ) {
					// First active plugin to claim a token wins (a plugin writing to
					// its OWN table is the overwhelming common case).
					if ( ! isset( $index[ $token ] ) ) {
						$index[ $token ] = (string) $slug;
					}
				}
			}
			update_option( self::OPTION, $index, false );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- best-effort, never fatal.
			// Leave whatever index exists; attribution falls back to the known-map.
		}

		return $index;
	}

	/**
	 * Tokens declared anywhere under a plugin directory (bounded scan).
	 *
	 * @param string $dir Absolute plugin directory.
	 * @return array<int, string>
	 */
	private static function scan_tokens( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$tokens = array();
		$count  = 0;
		try {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
					static function ( $current ) {
						$name = $current->getFilename();
						if ( $current->isDir() ) {
							return ! in_array( $name, array( 'node_modules', 'vendor', 'assets', 'tests', 'languages', 'build', 'dist' ), true );
						}
						return str_ends_with( $name, '.php' );
					}
				)
			);
			foreach ( $it as $file ) {
				if ( $count >= self::MAX_FILES_PER_PLUGIN ) {
					break;
				}
				++$count;
				$code = (string) @file_get_contents( $file->getPathname(), false, null, 0, self::MAX_BYTES_PER_FILE );
				if ( '' === $code || ! str_contains( $code, 'prefix' ) ) {
					continue; // Cheap reject: no prefix marker, no table declaration.
				}
				$tokens = array_merge( $tokens, self::tokens_in_source( $code ) );
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- bounded best-effort.
			return array_values( array_unique( $tokens ) );
		}

		return array_values( array_unique( $tokens ) );
	}

	/**
	 * Attribute a failing query to a component via its table.
	 *
	 * @param string $query Raw SQL that failed.
	 * @return array{component: array{type: string, id: string, version: string}, table: string}
	 */
	public static function resolve_db( $query ) {
		global $wpdb;

		$full = self::table_from_query( $query );
		if ( '' === $full ) {
			return array( 'component' => array( 'type' => 'server', 'id' => '', 'version' => '' ), 'table' => '' );
		}

		$prefixes = array();
		if ( isset( $wpdb ) && is_object( $wpdb ) ) {
			$prefixes[] = (string) ( $wpdb->prefix ?? '' );
			$prefixes[] = (string) ( $wpdb->base_prefix ?? '' );
		}
		$token = strtolower( self::strip_prefix( $full, $prefixes ) );

		$match = self::match_token( $token, self::index(), self::known_map() );
		if ( '' !== $match['slug'] ) {
			return array(
				'component' => array(
					'type'    => 'plugin',
					'id'      => $match['slug'],
					'version' => ComponentResolver::current_version( $match['slug'] ),
				),
				'table'     => $token,
			);
		}

		// Unknown owner: we still name the table (far better than a shutdown-stack guess).
		return array( 'component' => array( 'type' => 'server', 'id' => '', 'version' => '' ), 'table' => $token );
	}
}
