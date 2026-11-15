<?php
/**
 * Which plugins are active right now — correct on multisite too.
 *
 * get_option('active_plugins') only lists plugins activated on the CURRENT
 * site. On a multisite network, plugins activated for the whole network live
 * in the 'active_sitewide_plugins' site option instead, so reporting, stack
 * detection and attribution that read only active_plugins silently miss every
 * network-activated plugin. This helper merges both.
 *
 * Read-only: isolation has its own (safety-critical) handling of active
 * plugins and does NOT use this.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

defined( 'ABSPATH' ) || exit;

final class PluginInventory {

	/**
	 * Active plugin basenames (e.g. 'woocommerce/woocommerce.php'), including
	 * network-activated plugins on multisite. De-duplicated.
	 *
	 * @return array<int, string>
	 */
	public static function active_basenames() {
		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			// active_sitewide_plugins is keyed by basename => activation timestamp.
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			$active  = array_merge( $active, array_keys( $network ) );
		}

		return array_values( array_unique( array_map( 'strval', $active ) ) );
	}
}
