<?php
/**
 * The single upsell surface in the free build (guideline 11). It reassures that
 * free is already a serious local toolkit, then sells the outside view, real
 * alerts, hands-off fixing, and the agency/partner story — with clear CTAs.
 *
 * @package Ravnsight\Detective
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scope view variables (included into a render method), not real globals.

$ravndet_site    = function_exists( 'ravndet_api_base' ) ? ravndet_api_base() : 'https://ravnsight.com';
$ravndet_pricing = $ravndet_site . ( ravndet_is_sv() ? '/priser' : '/pricing' );
$ravndet_more    = $ravndet_site . '/plugins/ravnsight-detective';
$card = 'background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:20px';
?>
<div class="wrap ravndet-wrap ravndet-premium">
	<h1><?php esc_html_e( 'Go further with Ravnsight Pro', 'ravnsight-detective' ); ?></h1>

	<p class="ravndet-lead" style="max-width:780px;font-size:15px">
		<?php esc_html_e( 'You already have a serious diagnostics toolkit for free — it finds the problem, proves the cause with a safe one-click test, and hands you a ready-to-send diagnosis, all locally. Pro adds the outside view, alerts that reach you before customers do, and hands-off fixing.', 'ravnsight-detective' ); ?>
	</p>

	<p style="max-width:780px;font-size:15px"><strong><?php esc_html_e( 'A new Ravnsight account gets everything in Pro for 14 days, without a card.', 'ravnsight-detective' ); ?></strong> <?php esc_html_e( 'After that the account continues on the free plan and nothing is deleted. You can connect this site during the trial with the Pro plugin from your account.', 'ravnsight-detective' ); ?></p>

	<p style="margin:18px 0 26px">
		<a class="button button-primary button-hero" href="<?php echo esc_url( $ravndet_pricing ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See Pro plans & pricing', 'ravnsight-detective' ); ?></a>
		<a class="button button-hero" href="<?php echo esc_url( $ravndet_more ); ?>" target="_blank" rel="noopener" style="margin-left:8px"><?php esc_html_e( 'See everything Ravnsight does', 'ravnsight-detective' ); ?></a>
	</p>

	<div style="background:#132240;color:#f5f1e8;border-radius:10px;padding:24px 26px;margin-bottom:22px">
		<h2 style="margin-top:0;color:#fff"><?php esc_html_e( 'Uptime tools tell you a site is down. Ravnsight tells you why.', 'ravnsight-detective' ); ?></h2>
		<p style="max-width:820px;font-size:15px;line-height:1.6;color:#e7e3d8">
			<?php esc_html_e( 'A site can answer "200 OK" all day while its checkout has been broken for hours. And when something does break, "HTTP 500" is not an answer — you still have to dig through plugins, updates, logs and cache.', 'ravnsight-detective' ); ?>
		</p>
		<p style="max-width:820px;font-size:15px;line-height:1.6;color:#e7e3d8">
			<?php esc_html_e( 'Connect this plugin to Ravnsight and the two halves finally meet: the platform confirms the outage from the outside (from another country, so a single blip never cries wolf), and Detective lines it up with the plugin update, PHP fatal or change that happened right before — on one timeline, with an honest confidence level.', 'ravnsight-detective' ); ?>
		</p>
		<p style="max-width:820px;font-size:15px;line-height:1.6;margin-bottom:0;color:#fff;font-weight:600">
			<?php esc_html_e( 'You know before your client does — and you know what changed before you start debugging. Running many sites, that is the difference between "the client told me" and "I already fixed it".', 'ravnsight-detective' ); ?>
		</p>
	</div>

	<div style="background:#f0f6fc;border:1px solid #c5d9ed;border-radius:8px;padding:18px 20px;margin-bottom:22px">
		<h2 style="margin-top:0"><?php esc_html_e( "What you already have — free", 'ravnsight-detective' ); ?></h2>
		<p class="description" style="max-width:800px"><?php esc_html_e( 'All of this runs locally, right now, and never sends anything anywhere: every detector (PHP fatals, warnings & deprecations, JavaScript errors, database errors, failed e-mails, WooCommerce problems, slow requests & slow database queries, high memory, stalled WP-cron & Action Scheduler backlog, debug output leaking, autoloaded-option bloat, a dead object cache, an end-of-life PHP version, broken links, critical pages down, mixed content, failed outbound calls, crashed database tables, and spam/registration spikes), the timeline, the "likely cause" correlator, Investigation Mode (start from the problem — slow, white screen, broke after an update — and get the likely cause with evidence and a confidence level), isolation testing — bisect plugins one by one, or test with the default theme, for your session only, without affecting visitors — a one-click “prove the cause” test straight from any error, and a copy-ready diagnosis bundle (every finding with its likely cause) you can paste into a support request.', 'ravnsight-detective' ); ?></p>
	</div>

	<div class="ravndet-premium-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:20px">

		<div style="<?php echo esc_attr( $card ); ?>">
			<h2 style="margin-top:0"><?php esc_html_e( 'Be the first to know — external monitoring & alerts', 'ravnsight-detective' ); ?></h2>
			<p class="description"><?php esc_html_e( 'The platform checks your site every minute from more than one country, so an outage reaches the right person before a customer starts complaining.', 'ravnsight-detective' ); ?></p>
			<ul class="ravndet-feature-list">
				<li><?php esc_html_e( 'Uptime & response time from multiple locations, confirmed before it alarms (no false alarms on a single blip).', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'SSL certificate & domain expiry, DNS changes, API, TCP port and heartbeat/cron monitors.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'Synthetic-flow monitors — a real browser walks a journey (home → cart → checkout) and alarms if a step breaks or the page throws JavaScript errors — plus a refreshable homepage snapshot of every site.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'Alerts via e-mail, SMS, Slack, Discord, Microsoft Teams, Telegram and webhook — routed to the right technician, with escalation so nothing is missed.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'Maintenance windows, per-site and per-client alert policies, public status pages and SLA uptime reports.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'Ravnsight AI analysis — the platform reads everything it has collected about the site, inside and out, and summarises the current state and the most likely causes with an honest confidence level, shown right here on your dashboard.', 'ravnsight-detective' ); ?></li>
			</ul>
		</div>

		<div style="<?php echo esc_attr( $card ); ?>">
			<h2 style="margin-top:0"><?php esc_html_e( 'Fix it safely — Pro plugin tools', 'ravnsight-detective' ); ?></h2>
			<ul class="ravndet-feature-list">
				<li><?php esc_html_e( 'Supervised updates of plugins, themes and WordPress core — the previous files are archived first, the site is watched for new errors afterwards, and you can go back with one click. An update sent from Ravnsight that ends in a fatal error is put back at once.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'On-site backup & restore before you change anything, with a restore point taken automatically before every update.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'Known-vulnerability detection for your installed plugins, themes and core.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'Automatic updates for the Pro plugin, delivered from Ravnsight.', 'ravnsight-detective' ); ?></li>
			</ul>
		</div>

		<div style="<?php echo esc_attr( $card ); ?>">
			<h2 style="margin-top:0"><?php esc_html_e( 'The whole picture — connect to Ravnsight', 'ravnsight-detective' ); ?></h2>
			<ul class="ravndet-feature-list">
				<li><?php esc_html_e( 'Outside-in correlation: the platform catches the outage from outside and Detective lines it up with the internal changes and errors recorded at the same time — the external half the site can never see on its own.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'Run backups and safe updates remotely from the Ravnsight dashboard — you often do not even need to log in to wp-admin.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'See the process live from the platform: what was updated, whether new errors appeared, and one-click rollback.', 'ravnsight-detective' ); ?></li>
			</ul>
		</div>

		<div style="<?php echo esc_attr( $card ); ?>">
			<h2 style="margin-top:0"><?php esc_html_e( 'For agencies', 'ravnsight-detective' ); ?></h2>
			<ul class="ravndet-feature-list">
				<li><?php esc_html_e( 'All your client sites in one place, each with its own health, alerts and encrypted login vault.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'Turn a detected problem into a paid job for your clients — every client site, its health and its login vault in one place, so you fix it and bill it your way.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'White label: your name, logo and colour — and a branded build of this plugin to hand to clients.', 'ravnsight-detective' ); ?></li>
				<li><?php esc_html_e( 'Monthly SLA reports, a read API, webhooks and embeddable status widgets.', 'ravnsight-detective' ); ?></li>
			</ul>
		</div>

	</div>

	<div style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:8px;padding:22px;margin-top:24px;text-align:center">
		<h2 style="margin-top:0"><?php esc_html_e( 'Ready to be the first to know?', 'ravnsight-detective' ); ?></h2>
		<p class="description" style="max-width:640px;margin:6px auto 16px"><?php esc_html_e( 'Connect this site to Ravnsight for outside-in monitoring, alerts that reach the right person, and hands-off fixing — with a free plan to start and paid plans as you grow.', 'ravnsight-detective' ); ?></p>
		<p>
			<a class="button button-primary button-hero" href="<?php echo esc_url( $ravndet_pricing ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See plans & pricing', 'ravnsight-detective' ); ?></a>
			<a class="button button-hero" href="<?php echo esc_url( $ravndet_more ); ?>" target="_blank" rel="noopener" style="margin-left:8px"><?php esc_html_e( 'How it works', 'ravnsight-detective' ); ?></a>
		</p>
	</div>

	<p class="description" style="margin-top:20px"><?php esc_html_e( 'The free version keeps working exactly as it does today — fully local, and it never sends anything anywhere without your say-so.', 'ravnsight-detective' ); ?></p>
</div>
