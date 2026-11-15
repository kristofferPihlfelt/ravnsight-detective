<?php
/**
 * AbuseDetective: sudden spikes in incoming spam/abuse — a flood of pending
 * comments or a burst of new user registrations. Detection only: Ravnsight
 * never deletes, blocks or filters anything; it tells you something abnormal
 * is happening so you can act. Cheap COUNT queries, throttled hourly.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\AbuseDetective;

use Ravnsight\Detective\Core\ModuleInterface;
use Ravnsight\Detective\Core\SignalStore;

defined( 'ABSPATH' ) || exit;

final class Module implements ModuleInterface {

	/** Re-run at most hourly. */
	const CHECK_INTERVAL = HOUR_IN_SECONDS;

	/** Pending comments in the last hour above this = a spam flood. */
	const COMMENT_SPIKE = 50;

	/** New users in the last hour above this = a registration burst (bots). */
	const REGISTRATION_SPIKE = 30;

	public static function key() {
		return 'abuse_detective';
	}

	public function boot() {
		if ( wp_doing_cron() ) {
			return;
		}
		add_action( 'shutdown', array( $this, 'check' ), 96 );
	}

	/** Throttled hourly; each check fails safe. */
	public function check() {
		if ( ! \Ravnsight\Detective\Core\Schedule::due( 'abuse', self::CHECK_INTERVAL ) ) {
			return;
		}

		$this->check_comment_spike();
		$this->check_registration_spike();
	}

	/** A burst of pending (unapproved) comments in the last hour. */
	private function check_comment_spike() {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic, throttled hourly.
		$count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = '0' AND comment_date_gmt >= %s",
			$since
		) );
		// phpcs:enable
		if ( $count < self::COMMENT_SPIKE ) {
			return;
		}
		SignalStore::record(
			'abuse.comment_spike',
			'warning',
			sprintf( '%d comments landed in the moderation queue in the last hour — a spam flood. Detective does not filter anything; consider a spam plugin or closing comments on old posts.', $count ),
			array( 'type' => 'core', 'id' => 'comments' ),
			array( 'count' => $count )
		);
	}

	/** A burst of new user registrations in the last hour (bot signups). */
	private function check_registration_spike() {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic, throttled hourly.
		$count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered >= %s",
			$since
		) );
		// phpcs:enable
		if ( $count < self::REGISTRATION_SPIKE ) {
			return;
		}
		SignalStore::record(
			'abuse.registration_spike',
			'warning',
			sprintf( '%d new user accounts were created in the last hour — likely bot registrations. Detective never blocks signups; review registration settings or add a challenge.', $count ),
			array( 'type' => 'core', 'id' => 'users' ),
			array( 'count' => $count )
		);
	}
}
