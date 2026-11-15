<?php
/**
 * Plugin Name:       Ravnsight Detective – Diagnose Errors & Changes
 * Plugin URI:        https://ravnsight.com/plugins/ravnsight-detective
 * Description:       See your WordPress site from the inside: PHP errors grouped and attributed to the plugin that caused them, and a timeline of every plugin, theme and core change. Local-first — sends nothing anywhere.
 * Version:           1.3.1
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Ravnsight
 * Author URI:        https://ravnsight.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ravnsight-detective
 *
 * Build: free (2026-11-09 12:28:48)

 * @package Ravnsight\Detective
 */

defined( 'ABSPATH' ) || exit;

/*
 * Another copy (Free vs Pro, or a leftover folder) is already loaded.
 * Bail before declaring anything — this file must never contain
 * unconditional named function/class declarations (compile-time binding
 * would fatal before this guard runs).
 */
if ( defined( 'RAVNDET_VERSION' ) ) {
	

	// This copy is Free and another copy already loaded first. If that other
	// copy is Pro, Free must step aside so Pro always wins — regardless of the
	// order WordPress happened to load them in. Deactivate THIS free copy.
	if ( defined( 'RAVNDET_IS_PRO' ) ) {
		add_action(
			'admin_init',
			function () {
				if ( function_exists( 'deactivate_plugins' ) ) {
					deactivate_plugins( plugin_basename( __FILE__ ) );
				}
			}
		);
		add_action(
			'admin_notices',
			function () {
				echo '<div class="notice notice-success is-dismissible"><p>';
				esc_html_e( 'The free version of Ravnsight Detective was deactivated automatically — Ravnsight Detective Pro supersedes it and keeps all your data and settings.', 'ravnsight-detective' );
				echo '</p></div>';
			}
		);
		return;
	}

	// Otherwise this is a duplicate/leftover folder of the SAME edition.
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-warning"><p>';
			esc_html_e( 'Two copies of Ravnsight Detective are active. Only one can run — deactivate the other copy.', 'ravnsight-detective' );
			echo '</p></div>';
		}
	);
	return;
}

/*
 * Single source of truth for version, slug and paths.
 */
define( 'RAVNDET_VERSION', '1.3.1' );
define( 'RAVNDET_SLUG', 'ravnsight-detective' );

define( 'RAVNDET_PATH', plugin_dir_path( __FILE__ ) );
define( 'RAVNDET_URL', plugin_dir_url( __FILE__ ) );
define( 'RAVNDET_BASENAME', plugin_basename( __FILE__ ) );

/*
 * PSR-4 autoloader for Ravnsight\Detective\* in src/.
 * Ravnsight\Detective\Modules\ErrorDetective\Handler → src/Modules/ErrorDetective/Handler.php
 */
spl_autoload_register(
	function ( $class_name ) {
		$prefix = 'Ravnsight\\Detective\\';

		if ( strncmp( $prefix, $class_name, strlen( $prefix ) ) !== 0 ) {
			return;
		}

		$file = RAVNDET_PATH . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

		if ( file_exists( $file ) ) {
			require $file;
		}
	}
);

// Global helper functions (ravndet_cap, ravndet_url …).
require_once RAVNDET_PATH . 'src/Support/functions.php';

/*
 * Deep query profiling (opt-in in Settings): WordPress's own SAVEQUERIES
 * switch, defined as early as a plugin can. Queries from here on are
 * captured; wp-config.php remains untouched.
 */
if ( ! defined( 'SAVEQUERIES' ) && get_option( 'ravndet_savequeries' ) ) {
	define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- SAVEQUERIES is WordPress core's own profiling switch; defining it is the entire point of the opt-in.
}



/*
 * The error handler must be armed as early as possible — before other
 * plugins run their init code — but everything else waits for plugins_loaded.
 * Closures only (see the duplicate-copy guard above).
 */
add_action(
	'plugins_loaded',
	function () {
		Ravnsight\Detective\Core\Plugin::instance();

		
	},
	1
);



register_activation_hook(
	__FILE__,
	function () {
		require_once RAVNDET_PATH . 'src/Core/Migrator.php';
		require_once RAVNDET_PATH . 'src/Support/functions.php';
		Ravnsight\Detective\Core\Migrator::migrate();
	}
);
