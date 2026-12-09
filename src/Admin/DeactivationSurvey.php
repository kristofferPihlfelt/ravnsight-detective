<?php
/**
 * A voluntary question when the FREE plugin is switched off on the Plugins
 * screen: why? Five fixed answers and an optional comment.
 *
 * Nothing leaves the site unless the person presses "Send and deactivate".
 * "Skip" deactivates at once with no request anywhere. What is sent is the answer,
 * the comment, and the plugin's and WordPress' version numbers: no site address,
 * no user, no e-mail address. The plugin is deactivated whatever happens to the
 * request, which is given three seconds.
 *
 * Free build only (booted between FREE markers in Admin). Pro customers are
 * reached another way.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Admin;

defined( 'ABSPATH' ) || exit;

final class DeactivationSurvey {

	const ACTION = 'ravndet_deactivation_answer';

	/** Seconds the answer may take before the plugin is deactivated anyway. */
	const TIMEOUT = 3;

	/** The answers the platform accepts. */
	const REASONS = array( 'not_needed', 'too_much_noise', 'broke_something', 'only_testing', 'other' );

	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'send' ) );
	}

	/**
	 * The answers with their labels, in the order they are shown.
	 *
	 * @return array<string, string>
	 */
	public static function labels() {
		return array(
			'not_needed'      => __( 'I did not need it after all', 'ravnsight-detective' ),
			'too_much_noise'  => __( 'Too many rows, or I could not tell what mattered', 'ravnsight-detective' ),
			'broke_something' => __( 'Something stopped working', 'ravnsight-detective' ),
			'only_testing'    => __( 'I was only testing, or it is switched off for now', 'ravnsight-detective' ),
			'other'           => __( 'Something else', 'ravnsight-detective' ),
		);
	}

	/**
	 * Load the box on the Plugins screen only.
	 *
	 * @param string $hook Current admin page.
	 */
	public function enqueue( $hook ) {
		if ( 'plugins.php' !== $hook || is_network_admin() || ! current_user_can( 'deactivate_plugin', RAVNDET_BASENAME ) ) {
			return;
		}
		$file = RAVNDET_PATH . 'assets/js/deactivation.js';
		wp_enqueue_script( 'ravndet-deactivation', RAVNDET_URL . 'assets/js/deactivation.js', array(), RAVNDET_VERSION . '-' . (string) filemtime( $file ), true );
		wp_localize_script(
			'ravndet-deactivation',
			'ravndetDeactivation',
			array(
				'plugin'  => RAVNDET_BASENAME,
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'action'  => self::ACTION,
				'nonce'   => wp_create_nonce( self::ACTION ),
				'timeout' => ( self::TIMEOUT + 1 ) * 1000,
				'reasons' => self::labels(),
				'text'    => array(
					'title'       => __( 'Before you go: why are you switching Ravnsight Detective off?', 'ravnsight-detective' ),
					'intro'       => __( 'Answering is optional. If you press Send, your answer, your comment and the version numbers of the plugin and WordPress are sent to ravnsight.com. Nothing about your site or you is sent. Skip sends nothing.', 'ravnsight-detective' ),
					'placeholder' => __( 'Anything you want to add (optional)', 'ravnsight-detective' ),
					'send'        => __( 'Send and deactivate', 'ravnsight-detective' ),
					'skip'        => __( 'Skip and deactivate', 'ravnsight-detective' ),
					'cancel'      => __( 'Cancel', 'ravnsight-detective' ),
				),
			)
		);
	}

	/**
	 * Send one answer. Called only by the Send button.
	 */
	public function send() {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! current_user_can( 'deactivate_plugin', RAVNDET_BASENAME ) ) {
			wp_send_json_error( null, 403 );
		}
		$payload = self::payload(
			isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '',
			isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '',
			RAVNDET_VERSION,
			(string) get_bloginfo( 'version' )
		);
		if ( null === $payload ) {
			wp_send_json_error( null, 400 );
		}
		wp_remote_post(
			ravndet_api_base() . '/api/v1/telemetry/deactivation',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $payload ),
			)
		);
		// Whatever the platform said, the answer is done with: the plugin is switched off next.
		wp_send_json_success();
	}

	/**
	 * Exactly what is sent, and nothing else. Pure, so it can be tested without WordPress.
	 *
	 * @param string $reason         One of REASONS.
	 * @param string $note           Optional comment.
	 * @param string $plugin_version Plugin version.
	 * @param string $wp_version     WordPress version.
	 * @return array<string, string>|null Null when the reason is not one of ours.
	 */
	public static function payload( $reason, $note, $plugin_version, $wp_version ) {
		if ( ! in_array( (string) $reason, self::REASONS, true ) ) {
			return null;
		}
		$out  = array(
			'reason'         => (string) $reason,
			'plugin_version' => substr( (string) $plugin_version, 0, 20 ),
			'wp_version'     => substr( (string) $wp_version, 0, 20 ),
		);
		$note = trim( (string) $note );
		if ( '' !== $note ) {
			$out['note'] = function_exists( 'mb_substr' ) ? mb_substr( $note, 0, 500 ) : substr( $note, 0, 500 );
		}

		return $out;
	}
}
