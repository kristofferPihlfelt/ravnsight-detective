<?php
/**
 * Human knowledge per signal type: what it is, why it matters, what to do.
 * The difference between a log viewer and a detective.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

defined( 'ABSPATH' ) || exit;

final class SignalInfo {

	/**
	 * Short human label for a signal type.
	 *
	 * @param string $type Signal type.
	 * @return string
	 */
	public static function label( $type ) {
		switch ( $type ) {
			case 'error.php_fatal':
				return __( 'Fatal error', 'ravnsight-detective' );
			case 'error.php_warning':
				return __( 'PHP warning', 'ravnsight-detective' );
			case 'error.php_deprecated':
				return __( 'Deprecation', 'ravnsight-detective' );
			case 'change.plugin_updated':
				return __( 'Plugin updated', 'ravnsight-detective' );
			case 'change.plugin_activated':
				return __( 'Plugin activated', 'ravnsight-detective' );
			case 'change.plugin_deactivated':
				return __( 'Plugin deactivated', 'ravnsight-detective' );
			case 'change.theme_switched':
				return __( 'Theme switched', 'ravnsight-detective' );
			case 'change.theme_updated':
				return __( 'Theme updated', 'ravnsight-detective' );
			case 'change.core_updated':
				return __( 'WordPress updated', 'ravnsight-detective' );
			case 'change.option_changed':
				return __( 'Setting changed', 'ravnsight-detective' );
			case 'change.php_version':
				return __( 'PHP version changed', 'ravnsight-detective' );
			case 'change.plugin_installed':
				return __( 'New plugin appeared', 'ravnsight-detective' );
			case 'change.plugin_removed':
				return __( 'Plugin removed', 'ravnsight-detective' );
			case 'change.theme_installed':
				return __( 'New theme appeared', 'ravnsight-detective' );
			case 'change.theme_file_modified':
				return __( 'Theme file changed', 'ravnsight-detective' );
			case 'perf.request_slow':
				return __( 'Slow request', 'ravnsight-detective' );
			case 'perf.memory_high':
				return __( 'High memory use', 'ravnsight-detective' );
			case 'error.db_error':
				return __( 'Database error', 'ravnsight-detective' );
			case 'error.js_error':
				return __( 'JavaScript error', 'ravnsight-detective' );
			case 'error.mail_failed':
				return __( 'E-mail failed', 'ravnsight-detective' );
			case 'error.wc_order_failed':
				return __( 'WooCommerce order failed', 'ravnsight-detective' );
			case 'error.cron_stalled':
				return __( 'WP-cron stalled', 'ravnsight-detective' );
			case 'error.as_failed':
				return __( 'Failed background actions', 'ravnsight-detective' );
			case 'error.as_backlog':
				return __( 'Background queue backlog', 'ravnsight-detective' );
			case 'http.broken_link':
				return __( 'Broken internal link (404)', 'ravnsight-detective' );
			case 'http.critical_page_down':
				return __( 'Critical page down', 'ravnsight-detective' );
			case 'http.redirect_loop':
				return __( 'Redirect loop', 'ravnsight-detective' );
			case 'config.mixed_content':
				return __( 'Mixed content on HTTPS', 'ravnsight-detective' );
			case 'http.external_failed':
				return __( 'Outbound API call failed', 'ravnsight-detective' );
			case 'config.debug_visible':
				return __( 'Debug output visible to visitors', 'ravnsight-detective' );
			case 'db.autoload_bloat':
				return __( 'Autoloaded options bloat', 'ravnsight-detective' );
			case 'content.missed_schedule':
				return __( 'Missed scheduled post', 'ravnsight-detective' );
			case 'config.wp_cron_broken':
				return __( 'WP-cron not running', 'ravnsight-detective' );
			case 'config.object_cache_down':
				return __( 'Object cache unreachable', 'ravnsight-detective' );
			case 'config.php_eol':
				return __( 'PHP nearing end-of-life', 'ravnsight-detective' );
			case 'db.table_crashed':
				return __( 'Crashed database table', 'ravnsight-detective' );
			case 'db.table_growth':
				return __( 'Database table growing large', 'ravnsight-detective' );
			case 'db.orphan_data':
				return __( 'Orphaned database rows', 'ravnsight-detective' );
			case 'abuse.comment_spike':
				return __( 'Comment spam spike', 'ravnsight-detective' );
			case 'abuse.registration_spike':
				return __( 'Registration spike', 'ravnsight-detective' );
			case 'isolation.session_started':
				return __( 'Isolation test started', 'ravnsight-detective' );
			case 'isolation.session_ended':
				return __( 'Isolation test ended', 'ravnsight-detective' );
			default:
				return $type;
		}
	}

	/**
	 * What does this mean, and what should I do?
	 *
	 * @param string $type Signal type.
	 * @return array{what: string, action: string}
	 */
	public static function guidance( $type ) {
		switch ( $type ) {
			case 'error.php_fatal':
				return array(
					'what'   => __( 'The code stopped completely at this point — whatever the visitor or WordPress was doing was aborted. Fatal errors in a plugin usually mean a broken update, a PHP version mismatch, or a conflict with another plugin.', 'ravnsight-detective' ),
					'action' => __( 'Check the timeline: did this start right after an update or activation? If the component below is a plugin you can spare, deactivate it and see if the error stops. Report the full message, file and line to the developer — that is exactly what they need.', 'ravnsight-detective' ),
				);
			case 'error.php_warning':
				return array(
					'what'   => __( 'The code hit something unexpected but kept running. Individual warnings are usually harmless; the same warning thousands of times, or warnings that start suddenly, point at a real defect or a bad interaction.', 'ravnsight-detective' ),
					'action' => __( 'Look at when it first appeared and what changed around then. A warning that appears right after an update is the update\'s fault until proven otherwise. A rising count deserves attention.', 'ravnsight-detective' ),
				);
			case 'error.php_deprecated':
				return array(
					'what'   => __( 'The component uses a PHP or WordPress feature that is on its way out. Nothing is broken today, but this code will fail on a future PHP or WordPress upgrade.', 'ravnsight-detective' ),
					'action' => __( 'No urgency — but many deprecations from a component without recent updates is a sign it has been abandoned. Plan a replacement before your next PHP upgrade.', 'ravnsight-detective' ),
				);
			case 'change.option_changed':
				return array(
					'what'   => __( 'A core WordPress setting changed. The component listed is our best guess at who changed it, based on the code that made the call.', 'ravnsight-detective' ),
					'action' => __( 'If you did not make this change yourself, find out what did — settings that change "by themselves" are how a site ends up suddenly noindexed or redirected.', 'ravnsight-detective' ),
				);
			case 'change.php_version':
				return array(
					'what'   => __( 'The server PHP version changed — usually your host upgrading. New PHP versions break old code; errors that start today often trace back to this.', 'ravnsight-detective' ),
					'action' => __( 'Watch the error columns for the next few days. Deprecations recorded before the upgrade were the warning signs.', 'ravnsight-detective' ),
				);
			case 'perf.request_slow':
				return array(
					'what'   => __( 'A visitor request took longer than the threshold. The detail shows how much of it was database work (query count, and the exact slow query shapes when SAVEQUERIES is enabled in wp-config.php).', 'ravnsight-detective' ),
					'action' => __( 'Many queries (hundreds) usually means a plugin doing N+1 lookups — check which plugins run on this page. High memory with few queries points at heavy page builders or image work. If slowness started on a specific date, check the timeline for what changed.', 'ravnsight-detective' ),
				);
			case 'perf.memory_high':
				return array(
					'what'   => __( 'The request came close to the PHP memory limit. When the limit is actually hit, the visitor gets a white screen and a fatal appears here instead.', 'ravnsight-detective' ),
					'action' => __( 'Recurring on the same page: something on it loads too much at once. Everywhere at once: the limit may simply be low — see the memory limit under Needs attention on the dashboard.', 'ravnsight-detective' ),
				);
			case 'error.db_error':
				return array(
					'what'   => __( 'A database query failed. The component is identified from the TABLE in the query — a table almost always belongs to the plugin that created it — shown together with the query shape (values stripped).', 'ravnsight-detective' ),
					'action' => __( 'A duplicate-key error on a plugin\'s own table is usually that plugin writing a row that already exists (a harmless race) — low priority; keep it updated. A missing-table error right after activating a plugin means its installer failed — deactivate and reactivate it. Syntax errors are bugs for the developer; connection errors are your host.', 'ravnsight-detective' ),
				);
			case 'change.theme_file_modified':
				return array(
					'what'   => __( 'A PHP file in the active theme changed WITHOUT a theme update — someone edited it by hand, a deployment touched it, or in the worst case malware modified it. Theme updates that change many files at once are reported as updates, not as file edits.', 'ravnsight-detective' ),
					'action' => __( 'If nobody on your team edited this file today, treat it seriously: open the file and look at what changed, and compare against a clean copy of the theme. functions.php is the most common target for both hurried developers and malware.', 'ravnsight-detective' ),
				);
			case 'error.mail_failed':
				return array(
					'what'   => __( 'WordPress tried to send an e-mail and the transport refused. This is the silent failure class: order confirmations, password resets and contact forms just stop arriving, and nothing in WordPress tells you. The message above is the mail server\'s actual reason.', 'ravnsight-detective' ),
					'action' => __( '"Could not instantiate mail function" or connection errors mean the host blocks PHP mail — install an SMTP plugin. Authentication errors mean the SMTP plugin\'s credentials or API key expired. "Sender address rejected" points at a From address that does not match the domain (DMARC). The component shows which plugin tried to send.', 'ravnsight-detective' ),
				);
			case 'error.js_error':
				return array(
					'what'   => __( 'JavaScript failed in a visitor\'s browser. Broken JS is invisible in server logs but very visible to visitors: dead buttons, forms that do nothing, carts that will not update.', 'ravnsight-detective' ),
					'action' => __( 'The source file shows which plugin or theme shipped the broken script. Errors from browser extensions and external scripts are attributed as external — those you can usually ignore.', 'ravnsight-detective' ),
				);
			case 'error.cron_stalled':
				return array(
					'what'   => __( 'Scheduled background tasks are not running. Scheduled posts stay unpublished, order e-mails and renewals stop — while the site looks fine to visitors.', 'ravnsight-detective' ),
					'action' => __( 'Visit the site once to kick cron. If it keeps happening, ask your host to run wp-cron.php via a real system cron and set DISABLE_WP_CRON.', 'ravnsight-detective' ),
				);
			case 'error.as_failed':
				return array(
					'what'   => __( 'Background actions (Action Scheduler) are failing. On WooCommerce shops these often carry order e-mails, webhooks and subscription renewals.', 'ravnsight-detective' ),
					'action' => __( 'Open WooCommerce → Status → Scheduled actions, filter on Failed, and read the error of the latest failures.', 'ravnsight-detective' ),
				);
			case 'error.as_backlog':
				return array(
					'what'   => __( 'The background queue is not keeping up — pending actions are past due.', 'ravnsight-detective' ),
					'action' => __( 'Usually a stalled or too-infrequent cron. Fix cron first; if the backlog persists, look for one action type flooding the queue.', 'ravnsight-detective' ),
				);
			case 'error.wc_order_failed':
				return array(
					'what'   => __( 'An order reached the Failed status — almost always the payment step.', 'ravnsight-detective' ),
					'action' => __( 'Check the payment gateway settings and its log (expired API keys and gateway downtime are the usual culprits).', 'ravnsight-detective' ),
				);
			case 'isolation.session_started':
			case 'isolation.session_ended':
				return array(
					'what'   => __( 'Bookkeeping for an isolation test: who was disabled, when, and how the session ended. Visitors were never affected.', 'ravnsight-detective' ),
					'action' => __( 'Nothing to do — this row exists so the history shows WHY an error suddenly stopped or a change appeared during a test window.', 'ravnsight-detective' ),
				);
			case 'http.broken_link':
				return array(
					'what'   => __( 'A page or file on your own site is referenced from another of your pages but returns 404. Usually a page/post was deleted or its permalink changed while a menu, a content link or an image still points at the old address. Scanner/bot requests are filtered out, and every candidate is verified in the referring page before it counts ("Verified").', 'ravnsight-detective' ),
					'action' => __( 'Open the page under "Linked from", fix or remove the link (or re-upload the missing file), or add a redirect from the old address to the new one. "Script builds broken URLs" (…/null) means a script on the page builds a link from a missing value — a theme/plugin JavaScript bug.', 'ravnsight-detective' ),
				);
			case 'http.critical_page_down':
				return array(
					'what'   => __( 'A key page (home, shop, cart, checkout or account) did not load cleanly on a supervised request — a 500, a timeout, or a blank 200 where a fatal is being swallowed. Uptime checks on the home page alone would miss this.', 'ravnsight-detective' ),
					'action' => __( 'Open that page yourself and check the timeline for a fatal at the same time. If it started after an update, use an isolation test to find the plugin. A blank checkout costs sales — treat it as urgent.', 'ravnsight-detective' ),
				);
			case 'http.redirect_loop':
				return array(
					'what'   => __( 'A key page keeps redirecting to itself (or back and forth) until the browser gives up. Common causes: an http/https or www mismatch in site settings, or an SEO/redirect plugin misconfigured.', 'ravnsight-detective' ),
					'action' => __( 'Check WordPress Address and Site Address under Settings → General (both should be your canonical https URL), then any redirect/SSL plugin. Server-level redirects (.htaccess / nginx) can also cause it.', 'ravnsight-detective' ),
				);
			case 'config.mixed_content':
				return array(
					'what'   => __( 'A page served over https loads scripts or images over insecure http. Browsers block those requests and show a broken padlock, so parts of the page silently fail to load.', 'ravnsight-detective' ),
					'action' => __( 'Update the hard-coded http:// URLs (often in theme options, a slider, or old post content) to https, or use a search-replace on the database. New content added over http after a move to https is the usual source.', 'ravnsight-detective' ),
				);
			case 'http.external_failed':
				return array(
					'what'   => __( 'Your site tried to reach a third-party service (a payment gateway, shipping API, license server or sync) and the call failed or timed out. Whatever depends on that service is now broken for visitors.', 'ravnsight-detective' ),
					'action' => __( 'Check whether that service is down or changed (status page / API keys), and whether your server can reach it (firewall, DNS, outbound blocks). Repeated failures to a payment host mean orders are failing right now.', 'ravnsight-detective' ),
				);
			case 'config.debug_visible':
				return array(
					'what'   => __( 'PHP errors are being printed on the front end. Visitors see raw error text and server file paths, the site looks broken, and it hands attackers a map of your setup.', 'ravnsight-detective' ),
					'action' => __( 'In wp-config.php set WP_DEBUG_DISPLAY to false (keep WP_DEBUG_LOG on to keep logging privately), or turn WP_DEBUG off in production. On a staging/local site this is expected and no signal is raised.', 'ravnsight-detective' ),
				);
			case 'db.autoload_bloat':
				return array(
					'what'   => __( 'Options marked "autoload" are read from the database on EVERY request. When they grow to megabytes — usually a plugin caching too much in wp_options — every page gets slower and can hit the memory limit.', 'ravnsight-detective' ),
					'action' => __( 'Find the largest autoloaded options (a query on wp_options ordered by LENGTH(option_value), or a tool like WP-CLI). Old/uninstalled plugins are common offenders; set the big ones to not autoload or remove them.', 'ravnsight-detective' ),
				);
			case 'content.missed_schedule':
				return array(
					'what'   => __( 'A post scheduled for the past is still marked "future" — it never published. Almost always a WP-cron that is not running, so time-based tasks stall.', 'ravnsight-detective' ),
					'action' => __( 'Re-save the post to publish it now, then fix the cause: check that WP-cron runs (see WP-cron below) or set up a real system cron. If it keeps happening, a "missed schedule" plugin is a stopgap, not a fix.', 'ravnsight-detective' ),
				);
			case 'config.wp_cron_broken':
				return array(
					'what'   => __( 'DISABLE_WP_CRON is set in wp-config.php, which means WordPress will not run scheduled tasks on page loads — it expects a real system cron instead. We have not seen a scheduled run recently, so that system cron may be missing.', 'ravnsight-detective' ),
					'action' => __( 'Add a server cron that hits wp-cron.php every few minutes (your host or control panel can do this), or remove DISABLE_WP_CRON so WordPress handles it on visits. Otherwise scheduled posts, e-mails and renewals never run.', 'ravnsight-detective' ),
				);
			case 'config.object_cache_down':
				return array(
					'what'   => __( 'A persistent object cache drop-in (object-cache.php) is installed, but its backend — Redis or Memcached — is not responding. The site falls back to the database for every lookup, which is slow, or throws cache errors.', 'ravnsight-detective' ),
					'action' => __( 'Check that the Redis/Memcached service is running and reachable with the configured host/port/password. If you removed that caching service on purpose, delete wp-content/object-cache.php so WordPress stops expecting it.', 'ravnsight-detective' ),
				);
			case 'config.php_eol':
				return array(
					'what'   => __( 'The PHP version this site runs on is at or near end-of-life: it stops receiving security fixes. Newer plugin/WordPress releases also drop support for old PHP, so updates start failing.', 'ravnsight-detective' ),
					'action' => __( 'Ask your host to move the site to a supported PHP version (test on staging first — old code may need fixing). The deprecation warnings on the timeline are your preview of what will break.', 'ravnsight-detective' ),
				);
			case 'db.table_crashed':
				return array(
					'what'   => __( 'A database table reports errors when checked and may be corrupted. Any page that reads that table can break or return partial data. Ravnsight never touches the database — this is detection only.', 'ravnsight-detective' ),
					'action' => __( 'Ask your host to repair the table (a corrupt-table repair) or restore from a recent backup. If it keeps recurring, the disk or MySQL server may be failing.', 'ravnsight-detective' ),
				);
			case 'db.table_growth':
				return array(
					'what'   => __( 'One database table is very large or grew fast. Big tables slow queries and make backups heavier. Common causes: runaway logs, expired transients, post revisions, or an Action Scheduler backlog.', 'ravnsight-detective' ),
					'action' => __( 'Look at what fills the table. Limit post revisions, clear expired transients, or trim plugin logs — with a maintenance plugin or your host. Ravnsight does not clean the database for you.', 'ravnsight-detective' ),
				);
			case 'db.orphan_data':
				return array(
					'what'   => __( 'Many rows of orphaned metadata remain after their parent posts were deleted. Harmless, but they bloat the table and slow some queries.', 'ravnsight-detective' ),
					'action' => __( 'Clean orphaned data with a maintenance plugin or your host, after a backup. Detection only — Ravnsight never deletes database rows.', 'ravnsight-detective' ),
				);
			case 'abuse.comment_spike':
				return array(
					'what'   => __( 'A sudden flood of comments hit the moderation queue in the last hour — almost always spam bots targeting the site.', 'ravnsight-detective' ),
					'action' => __( 'Add or tune an anti-spam plugin, require moderation, or close comments on old posts. Ravnsight only reports the spike; it never filters or deletes comments.', 'ravnsight-detective' ),
				);
			case 'abuse.registration_spike':
				return array(
					'what'   => __( 'A burst of new user accounts was created in the last hour — typically automated bot signups, which can be a prelude to spam or abuse.', 'ravnsight-detective' ),
					'action' => __( 'Review your registration settings, add a challenge (CAPTCHA) or approval step, and check the new accounts. Ravnsight never blocks signups; it only flags the surge.', 'ravnsight-detective' ),
				);
			default:
				if ( 0 === strpos( $type, 'change.' ) ) {
					return array(
						'what'   => __( 'A change to the site software. Changes are not problems — but when an error starts, the change right before it is the first suspect.', 'ravnsight-detective' ),
						'action' => __( 'Nothing to do by itself. If errors appear after this point in the timeline, this change is where to start looking.', 'ravnsight-detective' ),
					);
				}

				return array(
					'what'   => '',
					'action' => '',
				);
		}
	}
}
