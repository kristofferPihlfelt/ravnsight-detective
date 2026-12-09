<?php
/**
 * Global helpers. Everything else is namespaced under Ravnsight\Detective\.
 *
 * @package Ravnsight\Detective
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'ravndet_cap' ) ) {
	/**
	 * Capability required for every Detective screen and action.
	 *
	 * @return string
	 */
	function ravndet_cap() {
		/**
		 * Filter the capability required to use Ravnsight Detective.
		 *
		 * @param string $capability Default 'manage_options'; 'manage_network_options' on multisite.
		 */
		// On a multisite network the plugin reads the network's shared debug log,
		// installs files in the shared wp-content and (Pro) updates network plugins
		// and backs up the database: that is the network administrator's business,
		// not a single site's.
		return apply_filters( 'ravndet_capability', is_multisite() ? 'manage_network_options' : 'manage_options' );
	}
}

if ( ! function_exists( 'ravndet_url' ) ) {
	/**
	 * Admin URL for one of the plugin's own screens.
	 *
	 * @param string $page Page suffix (dashboard|timeline|settings|premium).
	 * @param array  $args Extra query args.
	 * @return string
	 */
	function ravndet_url( $page = 'dashboard', $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=ravnsight-detective' . ( 'dashboard' === $page ? '' : '-' . $page ) ) );
	}
}

if ( ! function_exists( 'ravndet_api_base' ) ) {
	/**
	 * Ravnsight platform base URL (constant beats filter beats default).
	 * Used by the Pro connection AND by the free opt-in outcome telemetry.
	 *
	 * @return string
	 */
	function ravndet_api_base() {
		if ( defined( 'RAVNDET_API_BASE' ) ) {
			return untrailingslashit( (string) RAVNDET_API_BASE );
		}

		/** This filter is documented in src/Pro/Connection.php */
		return untrailingslashit( (string) apply_filters( 'ravndet_api_base', 'https://ravnsight.com' ) );
	}
}

if ( ! function_exists( 'ravndet_brand' ) ) {
	/**
	 * White-label branding. When a partner build defines RAVNDET_BRAND_NAME, the
	 * plugin presents itself as the partner's own tool: their name in the menu and
	 * headings, their logo/colour, their support link — and Ravnsight's own
	 * documentation / FAQ / "hire a technician" links are hidden.
	 *
	 * @return array{white_label:bool,name:string,short:string,url:string,support:string,color:string,logo:string}
	 */
	function ravndet_brand() {
		$white = defined( 'RAVNDET_BRAND_NAME' ) && '' !== trim( (string) RAVNDET_BRAND_NAME );
		$name  = $white ? trim( (string) RAVNDET_BRAND_NAME ) : __( 'Ravnsight Detective', 'ravnsight-detective' );
		$logo  = '';
		if ( defined( 'RAVNDET_BRAND_LOGO' ) && '' !== (string) RAVNDET_BRAND_LOGO ) {
			// A plugin-relative path bundled by the generator.
			$logo = ( defined( 'RAVNDET_URL' ) ? (string) RAVNDET_URL : '' ) . ltrim( (string) RAVNDET_BRAND_LOGO, '/' );
		}

		return array(
			'white_label' => $white,
			'name'        => $name,
			'short'       => $white ? $name : __( 'Ravnsight', 'ravnsight-detective' ),
			'url'         => defined( 'RAVNDET_BRAND_URL' ) ? untrailingslashit( (string) RAVNDET_BRAND_URL ) : '',
			'support'     => defined( 'RAVNDET_BRAND_SUPPORT' ) ? (string) RAVNDET_BRAND_SUPPORT : '',
			'color'       => defined( 'RAVNDET_BRAND_COLOR' ) ? (string) RAVNDET_BRAND_COLOR : '',
			'logo'        => $logo,
		);
	}
}

if ( ! function_exists( 'ravndet_is_sv' ) ) {
	/**
	 * Whether the UI is actually showing in Swedish — true only when the Swedish
	 * translation is loaded (not merely the site locale). This keeps outbound
	 * links (help, support) in the SAME language the user sees: the free build
	 * ships without a bundled .mo, so it reads English even on a Swedish site.
	 *
	 * @return bool
	 */
	function ravndet_is_sv() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();

		return 0 === strpos( (string) $locale, 'sv' ) && is_textdomain_loaded( 'ravnsight-detective' );
	}
}
