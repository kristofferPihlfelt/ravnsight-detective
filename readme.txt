=== Ravnsight Detective – Diagnose Errors & Changes ===
Contributors: pihlfelt
Tags: error monitoring, debug, troubleshooting, change tracking, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.3.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Site broke after an update? See the PHP error, the plugin behind it, and every change on one timeline — not just that something broke.

== Description ==

When a WordPress site breaks, the question is never just "what is the error?" — it is "**what changed right before it started?**". Ravnsight Detective answers both, locally, on your own site:

* **Error Detective** — catches PHP warnings, deprecations and fatal errors, groups identical errors into one row (a hundred thousand repeats is one line, not a flooded log), and attributes each one to the **plugin, theme or core** it comes from.
* **Change Detective** — records every plugin/theme/core install, update, activation and switch, changes to important options, and takes a daily environment snapshot so even manual FTP changes and host-side PHP upgrades are noticed.
* **Timeline** — errors and changes on one axis. The debut of an error right after an update stops being a mystery.
* **Investigation Mode** — name the problem ("slow", "white screen", "broke after an update") and get the most probable cause, its evidence, a confidence level, and a safe test to confirm it.
* **Spike detection** — a dashboard warning when the last 24 hours carry more errors than the rest of the week.

Everything is stored in your own database and pruned automatically. Sensitive data (e-mail addresses, phone numbers, card-like numbers, query-string values, full server paths) is redacted **before** it is stored.

= What Detective checks for =

Detective is a suite of local detectors. Each can be turned on or off in settings. In plain terms, this is exactly what they look for:

* **Error Detective** — PHP fatal errors, warnings and deprecation notices, database (SQL) errors, and failed e-mail sends (`wp_mail`). Identical errors are grouped into one row and attributed to the plugin, theme or core responsible.
* **Change Detective** — every plugin/theme/core install, update, activation, deactivation, switch or removal; direct edits to theme files; the WordPress, PHP and database versions; changes to important options and constants; and a daily environment snapshot so even manual FTP changes and host-side upgrades are caught.
* **JavaScript Detective** — real front-end JavaScript errors happening in your visitors' browsers, attributed to the script they come from, so a broken block editor or checkout script does not stay invisible. The report goes to your own site, nowhere else, and the detector can be switched off in settings like every other.
* **Performance Detective** — slow front-end requests (with the slowest pages listed) and requests that use too much memory. Slow and duplicated database queries are measured when you run a supervised test of a page, not on every visit.
* **Database Detective** — crashed or corrupt database tables (via CHECK TABLE), tables that are very large or grew unusually fast since yesterday, and orphaned data (e.g. postmeta whose post was deleted). Detection only — it never modifies your database.
* **Mail Detective** — outgoing e-mails that fail to send, so a broken SMTP setup or a mail plugin regression surfaces before customers report missing receipts. A mistyped recipient address is noted as information, not as a fault.
* **WooCommerce Detective** — orders that end as failed, with the payment method they failed on. PHP errors and JavaScript errors in the checkout, failed e-mails and failed background jobs (Action Scheduler) are caught by the detectives above and below. The home, shop, cart, checkout and account pages are loaded regularly to see that they answer. No customer personal data is stored.
* **Cron Detective** — WP-cron overdue or stalled (scheduled tasks not running), Action Scheduler failed actions and past-due backlog, and individual scheduled jobs caught throwing errors on a supervised test run.
* **Health Detective** — PHP errors being shown to visitors in production (leaking paths), a broken WP-cron configuration, an object cache drop-in that does not answer or is installed but not in use, a PHP version at or near end-of-life, autoloaded options that have grown too large, and scheduled posts that missed their publish time.
* **HTTP Detective** — broken internal links (404s reached from your own pages), critical pages down (home/shop/cart/checkout/account returning a 5xx, not answering, or rendering blank; loaded hourly in the background and reported only when two attempts a minute apart both fail), redirect loops on those pages, mixed content (an https page loading http:// resources), and outbound HTTP calls from your site that fail (no answer, or a server error).
* **Abuse Detective** — sudden spikes in pending comments (spam floods) and in new user registrations (bot signups). Detection only.

Beyond the detectors:

* **Investigation Mode** — start from the problem, not the log. Pick "Something broke after an update", "A page is slow", or "Error or white screen", and Detective proposes the most probable cause with its evidence and an honest confidence level, then offers a safe test to confirm it. Export the finding as Markdown or JSON.
* **Timeline & likely cause** — every error and every change on one axis, with an automatic "likely cause" that ties an error that just appeared to the change that landed just before it. Confidence is shown as LOW/MEDIUM/HIGH — never a made-up percentage, and never the word "caused" unless an isolation test actually reproduced it.
* **Isolation testing** — safely test the site *without* a suspect plugin, or with the default theme, for your own admin session only and in memory only. Visitors always see the site exactly as normal, sessions never touch the database, expire after 60 minutes, and can always be ended instantly. Bisect one plugin at a time to pin down the culprit.
* **Spike detection** — a dashboard warning when the last 24 hours carry more errors than the rest of the week combined.

= Ravnsight (Pro): add outside-in monitoring =

Detective is complete and free on its own — everything above runs locally, with no account and no external requests. There is one thing it cannot do alone: watch your site from the **outside**. If you want that, connect the site to **Ravnsight**, the cloud monitoring platform, from **Detective → Settings**. That connection adds:

* **Uptime, SSL, domain, DNS and API monitoring** from multiple countries — a failure is re-checked and confirmed from a second location in another country before you are alerted, so a single blip never wakes you.
* **Alerts** by e-mail, SMS, Slack, Discord, Microsoft Teams, Telegram and webhook.
* **The outage lined up with its cause** — the errors and changes Detective records appear next to the outage on the platform, so "the site went down" arrives with "and here is the PHP error, or the plugin update, that explains it".
* **Synthetic WooCommerce checkout flows** in a real browser — cart → payment → order — so you know the checkout itself works, not just that the homepage loads.
* **Status pages and uptime/SLA reports** you can share with clients.
* **Safe remote updates** with automatic rollback, plus on-site backup and restore — supervised, and opt-in per site.
* **Longer history** — up to 90 days on-site and 13 months on the platform.
* **White-label** for agencies: your own brand on the plugin and the reports.

Ravnsight has a free plan too (one site, no card) for standalone outside-in monitoring. The plugin-to-Ravnsight connection above — your inside-WordPress errors flowing into Ravnsight, and the remote actions — is a Pro feature; a free Ravnsight account does not connect to the plugin. Prices: https://ravnsight.com/pricing?utm_source=wordpress.org&utm_medium=readme — what the plugin and the connection do, with screenshots: https://ravnsight.com/plugins/ravnsight-detective?utm_source=wordpress.org&utm_medium=readme

= Privacy =

The free plugin makes **no external requests on its own** — no phone-home, no tracking, no automatic telemetry. The **only** thing it can send is an anonymized *resolution outcome*, and **only** when you explicitly opt in (see External Services below). All error and change data always stays in your database.

== Installation ==

1. Install from **Plugins → Add New** in wp-admin (search for "Ravnsight Detective"), or upload the `ravnsight-detective` folder to `/wp-content/plugins/`.
2. Activate **Ravnsight Detective** through the **Plugins** menu.
3. Open **Detective** in the admin menu. Every detector is on by default; turn any of them on or off under **Detective → Settings**.
4. That's it — everything runs locally, with no account and no external requests. To add outside-in uptime monitoring and alerts (e-mail, SMS, Slack, Teams, Telegram, webhook), connect the site to Ravnsight (Pro) from **Detective → Settings**.

== Frequently Asked Questions ==

= How do I find which plugin caused a fatal error? =

Error Detective catches each PHP fatal error, warning and deprecation and attributes it to the exact plugin, theme or core file it originates from — so instead of a wall of log text you see "this error comes from Plugin X". Identical errors are grouped into a single row.

= My WordPress site broke after a plugin (or core) update — how do I find out why? =

Open the Timeline: your errors and every plugin/theme/core update, activation and option change sit on one axis. When a fatal error first appears right after an update, the cause stops being a guess. Investigation Mode takes it further — pick "Something broke after an update" and Detective proposes the most probable cause with its evidence, a confidence level, and a safe isolation test to confirm it.

= Does it work with WooCommerce? =

Yes. Orders that end as failed are recorded with the payment method they failed on, PHP and JavaScript errors in the checkout are caught like everywhere else on the site, and the shop, cart, checkout and account pages are loaded regularly to see that they answer — so a broken checkout does not stay invisible while the homepage still loads. No customer personal data is stored.

= Can it monitor my site from the outside, or alert me when it goes down? =

The free plugin works locally, inside WordPress. Connect it to Ravnsight (Pro) to add outside-in monitoring: uptime/SSL/domain/DNS/API checks from multiple countries (a failure is confirmed from a second location in another country before it alerts you), alerts by e-mail, SMS, Slack, Teams, Telegram or webhook, synthetic checkout flows in a real browser, and — the point — your outages lined up with the internal changes and errors that explain them. You can see what a check from outside finds on your own site, without an account: https://ravnsight.com/website-test?utm_source=wordpress.org&utm_medium=readme

= Does this plugin send any data anywhere? =

Not unless you ask it to. By default the free version performs no external requests and everything stays in your database. If — and only if — you tick "share this outcome" when you mark an issue resolved (or turn on sharing in settings), it sends one anonymized resolution outcome to ravnsight.com to improve error diagnosis for everyone. See "External Services" below for exactly what that contains.

= Will it slow down my site? =

The error handler only does work when an error actually occurs, and repeated identical errors are a single database update. Change recording runs on admin actions, not on visitor requests.

= How long is history kept? =

14 days locally by default (configurable up to 90), pruned daily. Connect to Ravnsight (Pro) to keep up to 90 days of history on-site, plus 13 months on the platform with uptime and incident history.

= What does it cost? =

The plugin is free, and everything described under "What Detective checks for" works without an account. Ravnsight Pro, which adds the monitoring from outside and the connection between the two, costs 9 euro or 10 US dollars a month for up to three sites, less when paid yearly. A new Ravnsight account gets everything in Pro for 14 days without a card, and continues on the free plan after that. The current prices are at https://ravnsight.com/pricing?utm_source=wordpress.org&utm_medium=readme

= Can it fix the errors it finds? =

No, by design. Detective observes, groups and attributes — it never changes your site, never auto-updates anything and never "optimises" anything.

== External Services ==

This plugin can connect to one external service, in two cases, and only on your explicit action:

**Ravnsight resolution learning** (https://ravnsight.com) — when you mark a recorded issue as resolved and tick "share this outcome" (or enable outcome sharing in the settings), the plugin sends a single, anonymized *resolution outcome* to `https://ravnsight.com/api/v1/telemetry/resolution`. This helps improve how errors are diagnosed and attributed for all users.

* **What is sent:** the error's *type* and severity (for example a PHP fatal or a deprecation — the category, never the error message text), the diagnosis confidence level, which plugin/theme/core was suspected versus the one that actually resolved it and its version (for example "woocommerce 3.2.1"), the fix type (deactivated / updated / rolled back / a config change / other), and the outcome (resolved / wrong track). This is what lets shared outcomes improve diagnosis — the error *category* plus the component and version, not the raw message. It does NOT include your site URL, domain, account, IP, any user data, or the raw error messages.
* **When:** only at the moment you explicitly share a resolved issue. Never automatically, never in the background.
**A voluntary answer when you deactivate the plugin** (https://ravnsight.com) — when you deactivate the plugin on the Plugins screen, a box asks why. It is optional.

* **What is sent:** only if you press "Send and deactivate": the answer you chose (one of five fixed choices), the comment you wrote if any, and the version numbers of the plugin and of WordPress, to `https://ravnsight.com/api/v1/telemetry/deactivation`. No site address, no user name, no e-mail address; the service does not store your IP address.
* **When:** only at the moment you press "Send and deactivate". "Skip and deactivate" and "Cancel" send nothing. The plugin is deactivated either way, after at most a few seconds.

* **Nothing else is transmitted** by the free plugin.

Service terms and privacy policy: https://ravnsight.com/privacy

== Screenshots ==

1. Dashboard — fatal errors, errors and changes at a glance, with the components generating the most errors attributed to the exact plugin, theme or core.
2. Timeline — every error and every change on one axis, so an error that appears right after an update stops being a mystery.
3. Investigation Mode — start from the problem ("something broke after an update", "a page is slow", "checkout is failing") and get the most probable cause with its evidence and a safe test to confirm it.
4. Settings — turn each of the eleven detectors on or off. Nothing leaves your site unless you explicitly opt in.
5. Connect to Ravnsight (Pro) — add outside-in uptime monitoring and alerts, lined up with the internal change or error that explains an outage.

== Changelog ==

= 1.3.2 =
A reliability release after a review of the whole plugin.

Fewer false alarms:
* The home, shop, cart, checkout and account pages are loaded in the background once an hour, and a page is reported as down only when two attempts a minute apart both fail. They used to be loaded at the end of a logged-in user's page view, where one slow answer from the site's own server was enough for a "critical page down".
* An outgoing request that does not wait for an answer (an asynchronous webhook or tracker) is no longer reported as "failed: HTTP 0".
* Overdue WP-cron tasks are reported when a second check still finds them, not on the first visit to a quiet site.
* A WP-cron that is run by the server through WP-CLI is recognised as running.
* An object cache drop-in that is installed but switched off is shown as information, not as a backend that does not respond.
* A mail refused for a mistyped recipient address is information, not a critical mail failure, and the address is not stored.

Things that were missed:
* Slow page loads and high memory use were never stored, because they were recorded after the last write of the request. They are now.
* JavaScript errors from logged-in visitors (administrators, customers, members) were refused and never stored.
* Addresses with å, ä, ö or any percent-encoded character were stored without those characters, so the link back to the page was wrong and a broken link to such a page was never confirmed.
* Two broken links that differ only in a number (/blog/2023/… and /blog/2024/…) shared one row that kept pointing at the first of them. Each broken link has its own row. Existing rows start over.
* A fatal error was counted twice when the early-fatal handler is installed.
* Errors under the @ operator are recognised at any error-reporting level. A site with error reporting switched off in wp-config.php now gets its warnings recorded.
* With WP-cron not running at all, old rows were never pruned and nothing was ever resolved automatically. An administrator's visit to wp-admin now carries that work.

Lighter on the site:
* One PHP notice on a page no longer makes the plugin read the header of every installed plugin. The daily database checks run in the background, not at the end of a visitor's page view, and look at this site's tables only.

Safer:
* Deleting the free plugin after switching to Pro (or the other way round) removes nothing while the other edition is installed.
* With "delete all data" switched on, deleting the plugin now also removes its temporary settings, and on a multisite network the data of every site.
* On a multisite network the plugin is for network administrators.
* The subject of a failed e-mail stays on your site.
* Out-of-memory errors keep their numbers ("Allowed memory size of … bytes"); they were masked as if they were phone numbers.

New:
* When you deactivate the plugin, an optional box asks why. Nothing is sent unless you press "Send and deactivate"; what is sent is described under External Services.
* The Ravnsight Pro page says that a new Ravnsight account gets 14 days of Pro without a card.

= 1.3.1 =
* Fixes a race in the database upgrade: the first page load after an update also spawns WP-Cron, and when both ran the schema upgrade at once the second one logged "Duplicate column name" as critical database errors blamed on Detective itself. The upgrade now runs in exactly one request; the other waits for it. If your timeline shows those rows from the 1.3.0 update, mark them resolved — the schema itself was always correct.
* Far fewer false "Database error" alarms. WordPress hands Detective every failed query, including the ones a plugin expected and handled itself. Two kinds carry no information and are no longer stored (they are counted under "filtered out"): existence probes like the DESCRIBE WordPress runs on every plugin activation, and schema changes whose goal already holds ("Duplicate column name", "already exists"). An INSERT that hits an existing row is usually a plugin's deliberate insert-or-update, but it could be a real bug, so it stays visible as a warning with a "Probably handled by the plugin" badge instead of a critical error. Everything else (a query against a missing table, an unknown column, a deadlock) is still critical.

= 1.3.0 =
Fewer false alarms, one tidy row per change, and a dashboard that agrees with the timeline.

Broken links:
* A broken link is VERIFIED before it counts: Detective fetches the page it was reported from, confirms the page really links to the target and that the target still returns 404. Until then it is a quiet "unverified" candidate, hidden by default; links that cannot be reproduced are closed automatically.
* Bot probes, scanner hits, self-referring 404s and missing media no longer appear as broken links. Missing files get a "Missing file" badge; scripts building /null or /undefined URLs are one row per site. The dashboard shows how much was filtered out in the last 24 hours.

JavaScript errors:
* "Script error." without a source, network-only failures and in-app-browser bridge errors are dropped and counted instead of listed. Elementor and Safari chunk-loading wordings collapse into one row per plugin.

Changes:
* One row per plugin, theme or core update, with its history: a plugin updated three times is one row reading the latest transition.
* PHP, database and WordPress versions are read from the web runtime only, so a different command-line PHP no longer shows up as a "PHP version changed".

Ongoing conditions:
* A stalled cron, visible debug mode or end-of-life PHP shows "ongoing since … / last checked …" instead of counting up to ×116.

Timeline and dashboard:
* The timeline shows the problems within a period (24 h, 7 days, 30 days or everything; the default is a setting), with a dated Changes log below.
* The dashboard counts only problems that are still open, the same rule as the timeline. The error-spike banner reacts to NEW problems, not an old one that keeps recurring.
* "Problems by type, 7 days" is one table with the main source per type; "Current problems" and "Latest changes" are the first rows of the timeline.
* Detective's own check messages are shown in your language, and every problem has a stable link.

Investigation:
* No confidence badge without an actual hypothesis; measured conditions say "Observed directly".
* "Something broke after an update" names the real problems that began after each change, and never blames a change that came after the error.
* Scheduled tasks, missing pages and failing e-mails get status panels with the named hooks, links and recipients, plus a link to the matching test tool.

Housekeeping:
* History is kept for 14 days by default (up to 90); the settings explain storage versus view. Dates are no longer redacted out of messages. Small Plugin Check fixes.

= 1.2.2 =
A quieter, cleaner look — and changes that show their current value.

* New timeline and dashboard design: every problem sits in one tidy list, severity is a small coloured dot, and an opened problem shows its details in clear, evenly spaced sections. A crisper typeface (Inter) now ships with the plugin itself — no external font requests.
* The "Needs attention" card turns red only when something is critical; warnings alone show amber.
* Repeated changes now show the LATEST value: a plugin updated 1.0 → 1.1 and later 1.1 → 1.2 reads "1.1 → 1.2" instead of keeping the first transition while the count climbs. The same goes for PHP version changes.
* Resolving a problem is more compact: the note and Save sit on one row.
* "External — safe to ignore" errors get a neutral badge, so they no longer look like warnings.
* The page probe form on the isolation screen keeps its own neutral style.
* Small code-quality fixes from WordPress Plugin Check.


= 1.2.1 =
A calmer, clearer view — and a few fixes.

Cleaner timeline & dashboard:
* Resolved problems are hidden from the timeline by default, so it shows what is CURRENT. A "Show resolved" toggle brings them back, and there's a setting for the default.
* The dashboard now splits the last 24 hours by severity — Critical, Warnings, Notices & info — with a single "needs attention" number, so a pile of harmless notices no longer looks alarming.
* "Hide from timeline" on any row tucks away a known-benign signal; it reappears on its own if it happens again.
* Plugin/theme updates and other changes are labelled as changes, never "problems".
* Repeated "Loading chunk failed" (dynamic import) errors now collapse into one row per plugin instead of one per chunk.

Better signals:
* Action Scheduler failures now show WHICH background actions (hooks) are failing, not just a count.
* A failed tracking/analytics beacon (e.g. pixel.wp.com) is marked as info — harmless to your site — instead of a scary "third-party API" warning.
* When you resolve a problem you can add a short "what happened / how you fixed it" note. It stays on your site.


= 1.2.0 =
Every problem now names the plugin behind it — and the noise is gone.

Sharper attribution:
* Database errors are now traced to the plugin that owns the table in the failing query, so a cryptic SQL error becomes "this is <plugin>, its <table>" instead of a guess.
* JavaScript errors: the flood of browser noise (autoplay/media messages, ResizeObserver, browser-extension and in-app-browser errors) is filtered out, and the real ones now carry the file, line, column and stack — attributed to the script that failed, even for promise rejections. Cross-origin and extension errors are clearly marked "safe to ignore".
* Mixed-content warnings list the exact insecure http:// URLs and name the plugin or theme that loads each one.
* Failed and backlogged background actions (Action Scheduler) now name the hooks behind the count.
* Slow-request reports keep a top list of the slowest pages, so you can see WHICH pages are slow, not just that some are.

Less noise, clearer dashboard:
* Broken internal links are only reported for real page visits now — background scripts, prefetch, analytics and chat widgets hitting a 404 no longer raise false "broken link" alarms, and a dead link is no longer blamed on core.
* A new "By type" overview on the dashboard shows how many of each kind of problem you have (fatals, database, JavaScript, performance, links, config …), colour-coded so urgent stands apart from harmless notices.
* Config and health issues now clear themselves automatically as soon as the condition is fixed, instead of lingering until you mark them resolved; broken-link, config and abuse signals also auto-resolve once they stop.
* A "Re-check now" button re-runs the polled checks on demand and clears anything that has gone quiet.

More in the site report:
* The environment summary now includes database size, PHP post max size and max input vars.


= 1.1.0 =
Stronger on its own, and friendlier when you need a hand.

New in the free plugin:
* Prove it on the spot: every error now has a one-click "Prove it with an isolation test" shortcut. It disables the suspected plugin for your session only (visitors are never affected) so you can reproduce the problem and get an automatic verdict.
* Copy a diagnosis bundle: one button copies everything Detective has found — each error together with its likely cause — as plain text, ready to paste into a support request so a technician sees exactly what is happening, and why.

Better diagnoses:
* An update is now treated as a possible fix only once the error actually stops occurring, not the moment it is installed — so "resolved" means resolved.
* Debug-visibility reporting is now precise and consistent everywhere: Detective flags "errors shown to visitors" only when PHP errors genuinely reach your visitors.
* Multisite: plugins activated for the whole network are now correctly recognised in environment, stack detection and error attribution.

Tighter grouping and a lighter touch:
* Repeated errors group into a single entry with an accurate count even on high-traffic sites and non-standard installs (such as Bedrock).
* The dashboard counts distinct errors rather than every repeat, and separates deprecation notices from real errors, so the headline number reflects reality.
* Fewer database reads on every front-end page load.
* File paths in messages are trimmed on non-standard installs too, so nothing more than needed ever leaves the site.


= 1.0.0 =
* First public release. Local WordPress diagnostics: Error, Change, JavaScript, Performance, Database, Mail, WooCommerce, Cron, Health, HTTP and Abuse detectors; the timeline; Investigation Mode (start from the problem, get the likely cause with evidence and a confidence level, confirm with a safe test); isolation testing. Optional cloud connection (Pro) adds outside-in monitoring from a second country, alerts (e-mail, SMS, Slack, Teams, Discord, Telegram, webhook), the Ravnsight AI analysis on your dashboard, safe updates with rollback and on-site backup/restore.

