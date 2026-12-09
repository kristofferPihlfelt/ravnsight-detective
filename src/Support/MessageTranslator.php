<?php
/**
 * Display-time translation of Detective's OWN generated messages.
 *
 * Stored messages are deliberately English: the fingerprint is derived from
 * the message (SignalStore::fingerprint), the row syncs to the cloud, and a
 * site that switches language must not spawn a second row for the same
 * condition. So the data stays English and the UI re-renders it here: each
 * known template is matched with a regex and re-emitted through __() with the
 * same values. Anything that does not match (PHP's own errors, mail errors,
 * older wordings) is shown as stored.
 *
 * A WP-free test (tests/unit/message-translator-test.php) round-trips every
 * template the modules produce, so a wording change in a module that is not
 * mirrored here fails the test instead of silently showing English.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

defined( 'ABSPATH' ) || exit;

final class MessageTranslator {

	/**
	 * @param string $type    Signal type.
	 * @param string $message Stored (English) message.
	 * @return string Translated message, or the stored one when no template matches.
	 */
	/**
	 * A change row's message WITHOUT what the row already shows next to it: the
	 * type label ("Plugin updated: ") and the component id ("woocommerce ") —
	 * leaving "9.1.0 → 9.2.0". Used wherever a change is listed as label + code + detail.
	 *
	 * @param string $type         change.* type.
	 * @param string $message      Stored (English) message.
	 * @param string $component_id Component id shown beside the message, or ''.
	 * @return string
	 */
	public static function change_detail( $type, $message, $component_id = '' ) {
		$text = (string) preg_replace( '/^[^:]+: /', '', self::translate( $type, $message ) );
		$component_id = trim( (string) $component_id );
		if ( '' !== $component_id && $text === $component_id ) {
			return ''; // "Plugin activated: akismet" — the code beside the label already says akismet.
		}
		if ( '' !== $component_id && 0 === strpos( $text, $component_id . ' ' ) ) {
			$text = substr( $text, strlen( $component_id ) + 1 );
		}

		return $text;
	}

	public static function translate( $type, $message ) {
		$message = (string) $message;
		if ( '' === $message ) {
			return $message;
		}
		foreach ( self::rules( (string) $type ) as $rule ) {
			if ( 1 === preg_match( $rule[0], $message, $m ) ) {
				array_shift( $m );
				if ( ! empty( $rule[2] ) ) {
					$m = array_map( array( __CLASS__, 'page_label' ), $m );
				}
				return vsprintf( $rule[1], $m );
			}
		}
		return $message;
	}

	/** Critical-page keys used inside probe messages ("The checkout page …"); the key itself in English. */
	private static function page_label( $value ) {
		switch ( $value ) {
			case 'home':
				return _x( 'home', 'page name inside a probe message', 'ravnsight-detective' );
			case 'shop':
				return _x( 'shop', 'page name inside a probe message', 'ravnsight-detective' );
			case 'cart':
				return _x( 'cart', 'page name inside a probe message', 'ravnsight-detective' );
			case 'checkout':
				return _x( 'checkout', 'page name inside a probe message', 'ravnsight-detective' );
			case 'myaccount':
				return _x( 'myaccount', 'page name inside a probe message', 'ravnsight-detective' );
		}
		return $value;
	}

	/**
	 * Templates per type: [regex, translatable format, first capture is a page label?].
	 * The English formats below ARE the templates the modules write (kept in sync by the test).
	 *
	 * @return array<int, array{0: string, 1: string, 2?: bool}>
	 */
	private static function rules( $type ) {
		switch ( $type ) {
			case 'error.cron_stalled':
				return array(
					/* translators: 1: count, 2: minutes */
					array( '#^WP-cron is turned off \(DISABLE_WP_CRON\) and (\d+) scheduled task\(s\) are overdue, the oldest by (\d+) minutes\. With no real system cron configured, scheduled posts, e-mails and background jobs never run\.$#', __( 'WP-cron is turned off (DISABLE_WP_CRON) and %1$d scheduled task(s) are overdue, the oldest by %2$d minutes. With no real system cron configured, scheduled posts, e-mails and background jobs never run.', 'ravnsight-detective' ) ),
					/* translators: 1: count, 2: minutes */
					array( '#^(\d+) scheduled task\(s\) are overdue, the oldest by (\d+) minutes\. WordPress only runs cron when someone loads a page, so on a low-traffic site jobs wait until the next visit — set up a real system cron \(and DISABLE_WP_CRON\) so time-sensitive jobs run on schedule\.$#', __( '%1$d scheduled task(s) are overdue, the oldest by %2$d minutes. WordPress only runs cron when someone loads a page, so on a low-traffic site jobs wait until the next visit — set up a real system cron (and DISABLE_WP_CRON) so time-sensitive jobs run on schedule.', 'ravnsight-detective' ) ),
				);
			case 'error.as_failed':
				/* translators: %d: count */
				return array( array( '#^Action Scheduler: (\d+) failed background actions in the last 24 hours\. On WooCommerce shops these often carry order e-mails, webhooks and subscription renewals\.$#', __( 'Action Scheduler: %d failed background actions in the last 24 hours. On WooCommerce shops these often carry order e-mails, webhooks and subscription renewals.', 'ravnsight-detective' ) ) );
			case 'error.as_backlog':
				/* translators: 1: count, 2: minutes */
				return array( array( '#^Action Scheduler backlog: (\d+) pending actions are past due by more than (\d+) minutes — the queue is not keeping up\.$#', __( 'Action Scheduler backlog: %1$d pending actions are past due by more than %2$d minutes — the queue is not keeping up.', 'ravnsight-detective' ) ) );
			case 'db.table_crashed':
				/* translators: %s: table names */
				return array( array( '#^Database table\(s\) report errors and may be corrupted: (.+)\. A crashed table can break the pages that read it\. Ask your host to repair it \(Ravnsight never touches the database\)\.$#', __( 'Database table(s) report errors and may be corrupted: %s. A crashed table can break the pages that read it. Ask your host to repair it (Ravnsight never touches the database).', 'ravnsight-detective' ) ) );
			case 'db.table_growth':
				return array(
					/* translators: 1: table, 2: MB grown, 3: MB now */
					array( '#^Table (\S+) grew about (\d+) MB since yesterday \(now (\d+) MB\)\. Rapid growth often means runaway logs, transients or post revisions\.$#', __( 'Table %1$s grew about %2$d MB since yesterday (now %3$d MB). Rapid growth often means runaway logs, transients or post revisions.', 'ravnsight-detective' ) ),
					/* translators: 1: table, 2: MB */
					array( '#^Table (\S+) is (\d+) MB\. A single very large table can slow queries and backups; worth reviewing what fills it\.$#', __( 'Table %1$s is %2$d MB. A single very large table can slow queries and backups; worth reviewing what fills it.', 'ravnsight-detective' ) ),
				);
			case 'db.orphan_data':
				/* translators: %s: formatted count */
				return array( array( '#^About (\S+) orphaned postmeta rows \(their post was deleted\) are still in the database\. Harmless but bloats the table; a maintenance plugin or your host can clean them\.$#', __( 'About %s orphaned postmeta rows (their post was deleted) are still in the database. Harmless but bloats the table; a maintenance plugin or your host can clean them.', 'ravnsight-detective' ) ) );
			case 'db.autoload_bloat':
				/* translators: %s: MB */
				return array( array( '#^Autoloaded options are (\S+) MB — loaded on every request\. Bloat here slows the whole site and can hit the memory limit\.$#', __( 'Autoloaded options are %s MB — loaded on every request. Bloat here slows the whole site and can hit the memory limit.', 'ravnsight-detective' ) ) );
			case 'content.missed_schedule':
				/* translators: %d: count */
				return array( array( '#^(\d+) scheduled post\(s\) passed their publish time but are still "future" — a missed schedule, usually a broken WP-cron\.$#', __( '%d scheduled post(s) passed their publish time but are still "future" — a missed schedule, usually a broken WP-cron.', 'ravnsight-detective' ) ) );
			case 'config.debug_visible':
				return array( array( '#^PHP errors are being shown to visitors \(WP_DEBUG_DISPLAY / display_errors is on in production\)\. This leaks file paths and looks broken\.$#', __( 'PHP errors are being shown to visitors (WP_DEBUG_DISPLAY / display_errors is on in production). This leaks file paths and looks broken.', 'ravnsight-detective' ) ) );
			case 'config.wp_cron_broken':
				return array( array( '#^DISABLE_WP_CRON is set, but no scheduled run has been seen recently — if no real system cron is configured, scheduled posts, e-mails and background jobs never run\.$#', __( 'DISABLE_WP_CRON is set, but no scheduled run has been seen recently — if no real system cron is configured, scheduled posts, e-mails and background jobs never run.', 'ravnsight-detective' ) ) );
			case 'error.mail_failed':
				return array( array( '#^A mail was not sent: the recipient address is not valid\.$#', __( 'A mail was not sent: the recipient address is not valid.', 'ravnsight-detective' ) ) );
			case 'config.object_cache_down':
				return array(
					array( '#^A persistent object cache \(object-cache\.php\) is installed but its backend is not responding — the site falls back to the database on every request, or errors\.$#', __( 'A persistent object cache (object-cache.php) is installed but its backend is not responding — the site falls back to the database on every request, or errors.', 'ravnsight-detective' ) ),
					array( '#^An object cache drop-in \(object-cache\.php\) is installed but not in use\. If the object cache was switched off on purpose in a cache plugin this is fine; if it should be on, its backend \(Redis/Memcached\) is not connected\.$#', __( 'An object cache drop-in (object-cache.php) is installed but not in use. If the object cache was switched off on purpose in a cache plugin this is fine; if it should be on, its backend (Redis/Memcached) is not connected.', 'ravnsight-detective' ) ),
				);
			case 'config.php_eol':
				return array(
					/* translators: 1: PHP branch, 2: date */
					array( '#^PHP (\S+) reached end-of-life \((\S+)\) — it no longer gets security fixes\. Ask your host to upgrade\.$#', __( 'PHP %1$s reached end-of-life (%2$s) — it no longer gets security fixes. Ask your host to upgrade.', 'ravnsight-detective' ) ),
					/* translators: 1: PHP branch, 2: date, 3: days */
					array( '#^PHP (\S+) reaches end-of-life on (\S+) \((\d+) days\) — plan the upgrade before security support ends\.$#', __( 'PHP %1$s reaches end-of-life on %2$s (%3$d days) — plan the upgrade before security support ends.', 'ravnsight-detective' ) ),
				);
			case 'config.mixed_content':
				/* translators: 1: page, 2: count */
				return array( array( '#^The (\S+) page loads (\d+) resource\(s\) over insecure http:// on an https page — browsers block them and the padlock breaks\.$#', __( 'The %1$s page loads %2$d resource(s) over insecure http:// on an https page — browsers block them and the padlock breaks.', 'ravnsight-detective' ), true ) );
			case 'http.redirect_loop':
				/* translators: %s: page */
				return array( array( '#^The (\S+) page redirects in a loop \(too many redirects\)\.$#', __( 'The %s page redirects in a loop (too many redirects).', 'ravnsight-detective' ), true ) );
			case 'http.critical_page_down':
				return array(
					/* translators: 1: page, 2: HTTP status */
					array( '#^The (\S+) page returned HTTP (\d+)\.$#', __( 'The %1$s page returned HTTP %2$d.', 'ravnsight-detective' ), true ),
					/* translators: %s: page */
					array( '#^The (\S+) page rendered blank \(200 but no content\) — a fatal is usually being swallowed\.$#', __( 'The %s page rendered blank (200 but no content) — a fatal is usually being swallowed.', 'ravnsight-detective' ), true ),
					/* translators: 1: page, 2: error */
					array( '#^The (\S+) page could not be loaded: (.+)\.$#', __( 'The %1$s page could not be loaded: %2$s.', 'ravnsight-detective' ), true ),
				);
			case 'http.broken_link':
				return array(
					/* translators: %s: path */
					array( '#^Missing file: (.+) \(referenced from this site\)\.$#', __( 'Missing file: %s (referenced from this site).', 'ravnsight-detective' ) ),
					/* translators: %s: path */
					array( '#^Broken link: (.+) \(linked from this site\)\.$#', __( 'Broken link: %s (linked from this site).', 'ravnsight-detective' ) ),
					array( '#^Scripts on this site request URLs ending in /null or /undefined — a value is missing when the URL is built\.$#', __( 'Scripts on this site request URLs ending in /null or /undefined — a value is missing when the URL is built.', 'ravnsight-detective' ) ),
				);
			case 'http.external_failed':
				return array(
					/* translators: 1: host, 2: error */
					array( '#^A tracking/analytics beacon to (\S+) failed to send: (.+)\. Harmless to site function — usually blocked by a privacy plugin, firewall, or the vendor being unreachable\.$#', __( 'A tracking/analytics beacon to %1$s failed to send: %2$s. Harmless to site function — usually blocked by a privacy plugin, firewall, or the vendor being unreachable.', 'ravnsight-detective' ) ),
					/* translators: 1: host, 2: error */
					array( '#^The site\'s outbound request to (\S+) failed: (.+)\. A failing third-party API \(payments, shipping, sync\) breaks whatever depends on it\.$#', __( 'The site\'s outbound request to %1$s failed: %2$s. A failing third-party API (payments, shipping, sync) breaks whatever depends on it.', 'ravnsight-detective' ) ),
				);
			case 'perf.request_slow':
				/* translators: 1: ms, 2: queries, 3: MB */
				return array( array( '#^Slow request: (\d+) ms, (\d+) database queries, (\S+) MB memory$#', __( 'Slow request: %1$d ms, %2$d database queries, %3$s MB memory', 'ravnsight-detective' ) ) );
			case 'perf.memory_high':
				/* translators: 1: MB, 2: MB */
				return array( array( '#^Memory peaked at (\S+) MB of the (\S+) MB limit$#', __( 'Memory peaked at %1$s MB of the %2$s MB limit', 'ravnsight-detective' ) ) );
			case 'abuse.comment_spike':
				/* translators: %d: count */
				return array( array( '#^(\d+) comments landed in the moderation queue in the last hour — a spam flood\. Detective does not filter anything; consider a spam plugin or closing comments on old posts\.$#', __( '%d comments landed in the moderation queue in the last hour — a spam flood. Detective does not filter anything; consider a spam plugin or closing comments on old posts.', 'ravnsight-detective' ) ) );
			case 'abuse.registration_spike':
				/* translators: %d: count */
				return array( array( '#^(\d+) new user accounts were created in the last hour — likely bot registrations\. Detective never blocks signups; review registration settings or add a challenge\.$#', __( '%d new user accounts were created in the last hour — likely bot registrations. Detective never blocks signups; review registration settings or add a challenge.', 'ravnsight-detective' ) ) );
			case 'error.wc_order_failed':
				return array(
					/* translators: 1: order id, 2: gateway */
					array( '#^Order \#(\d+) failed \(gateway: (.+)\)$#', __( 'Order #%1$d failed (gateway: %2$s)', 'ravnsight-detective' ) ),
					/* translators: %d: order id */
					array( '#^Order \#(\d+) failed$#', __( 'Order #%d failed', 'ravnsight-detective' ) ),
				);
			case 'change.plugin_updated':
				/* translators: 1: plugin, 2: from, 3: to */
				return array( array( '#^Plugin updated: (\S+) (\S+) → (\S+)$#', __( 'Plugin updated: %1$s %2$s → %3$s', 'ravnsight-detective' ) ) );
			case 'change.theme_updated':
				/* translators: 1: theme, 2: from, 3: to */
				return array( array( '#^Theme updated: (\S+) (\S+) → (\S+)$#', __( 'Theme updated: %1$s %2$s → %3$s', 'ravnsight-detective' ) ) );
			case 'change.core_updated':
				/* translators: 1: from, 2: to */
				return array( array( '#^WordPress updated: (\S+) → (\S+)$#', __( 'WordPress updated: %1$s → %2$s', 'ravnsight-detective' ) ) );
			case 'change.php_version':
				/* translators: 1: from, 2: to */
				return array( array( '#^PHP version changed: (\S+) → (\S+)$#', __( 'PHP version changed: %1$s → %2$s', 'ravnsight-detective' ) ) );
			case 'change.db_version':
				/* translators: 1: from, 2: to */
				return array( array( '#^Database server changed: (\S+) → (\S+)$#', __( 'Database server changed: %1$s → %2$s', 'ravnsight-detective' ) ) );
			case 'change.plugin_activated':
				/* translators: %s: plugin */
				return array( array( '#^Plugin activated: (.+)$#', __( 'Plugin activated: %s', 'ravnsight-detective' ) ) );
			case 'change.plugin_deactivated':
				/* translators: %s: plugin */
				return array( array( '#^Plugin deactivated: (.+)$#', __( 'Plugin deactivated: %s', 'ravnsight-detective' ) ) );
			case 'change.theme_switched':
				/* translators: %s: theme */
				return array( array( '#^Theme switched to (.+)$#', __( 'Theme switched to %s', 'ravnsight-detective' ) ) );
			case 'change.option_changed':
				/* translators: %s: option */
				return array( array( '#^Option changed: (.+)$#', __( 'Option changed: %s', 'ravnsight-detective' ) ) );
			case 'change.plugin_installed':
				/* translators: 1: plugin, 2: version */
				return array( array( '#^New plugin appeared: (\S+) (.*)$#', __( 'New plugin appeared: %1$s %2$s', 'ravnsight-detective' ) ) );
			case 'change.plugin_removed':
				/* translators: %s: plugin */
				return array( array( '#^Plugin removed from the server: (.+)$#', __( 'Plugin removed from the server: %s', 'ravnsight-detective' ) ) );
			case 'change.theme_installed':
				return array(
					/* translators: 1: theme, 2: parent theme */
					array( '#^New child theme appeared: (\S+) \(child of (.+)\)$#', __( 'New child theme appeared: %1$s (child of %2$s)', 'ravnsight-detective' ) ),
					/* translators: 1: theme, 2: version */
					array( '#^New theme appeared: (\S+) (.*)$#', __( 'New theme appeared: %1$s %2$s', 'ravnsight-detective' ) ),
				);
			case 'change.theme_file_modified':
				/* translators: 1: change kind, 2: file */
				return array( array( '#^Theme file (\S+): (.+)$#', __( 'Theme file %1$s: %2$s', 'ravnsight-detective' ) ) );
		}
		return array();
	}
}
