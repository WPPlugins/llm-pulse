<?php
/**
 * Alerts: GEO audit alerts as admin notices (from webhooks or the hourly
 * check of /geo_alerts) and email notifications for webhook events.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Notifications;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin notices and emails.
 */
final class Alerts {

	const OPTION = 'llmpulse_open_alerts';

	/**
	 * Hourly: pulls new GEO audit alerts.
	 */
	public static function check_geo_alerts() {
		if ( ! Settings::is_connected() ) {
			return;
		}
		try {
			$data = Api::fresh( '/geo_alerts', array( 'per_page' => 10 ) );
		} catch ( ApiError $e ) {
			return;
		}
		$seen = (int) get_option( 'llmpulse_last_geo_alert', 0 );
		$max  = $seen;
		foreach ( isset( $data['data'] ) ? $data['data'] : array() as $alert ) {
			$ts = isset( $alert['created_at'] ) ? strtotime( $alert['created_at'] ) : 0;
			if ( $ts > $seen ) {
				self::remember_geo_alert( $alert );
				$max = max( $max, $ts );
			}
		}
		update_option( 'llmpulse_last_geo_alert', $max, false );
	}

	/**
	 * Keeps an alert to show as an admin notice until dismissed.
	 *
	 * @param array $alert Alert data.
	 */
	public static function remember_geo_alert( array $alert ) {
		$open = get_option( self::OPTION, array() );
		$open = is_array( $open ) ? $open : array();
		$messages = array();
		foreach ( isset( $alert['events'] ) && is_array( $alert['events'] ) ? $alert['events'] : array() as $event ) {
			if ( ! empty( $event['message'] ) ) {
				$messages[] = wp_strip_all_tags( (string) $event['message'] );
			}
		}
		// The same alert arrives by webhook and by the hourly check, in different shapes: key it by id.
		$key          = ! empty( $alert['id'] ) && is_scalar( $alert['id'] ) ? 'alert-' . sanitize_key( (string) $alert['id'] ) : md5( wp_json_encode( $alert ) );
		$open[ $key ] = array(
			'target'   => isset( $alert['target'] ) ? wp_strip_all_tags( (string) $alert['target'] ) : '',
			'severity' => isset( $alert['severity'] ) ? sanitize_key( $alert['severity'] ) : '',
			'messages' => array_slice( $messages, 0, 3 ),
			'app_url'  => isset( $alert['app_url'] ) ? esc_url_raw( (string) $alert['app_url'] ) : '',
			'time'     => time(),
		);
		update_option( self::OPTION, array_slice( $open, -10, 10, true ), false );
	}

	/**
	 * Open alerts as one notice on the WordPress Dashboard (managers only), the
	 * same message once however often it arrived. The Activity page lists them all.
	 */
	public static function render_admin_notices() {
		$open   = get_option( self::OPTION, array() );
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! is_array( $open ) || ! $open || ! $screen || 'dashboard' !== $screen->id || ! Capabilities::can_manage() ) {
			return;
		}
		$lines = array();
		foreach ( array_reverse( $open ) as $alert ) {
			$line = trim( ( isset( $alert['target'] ) ? $alert['target'] : '' ) . ': ' . implode( ' · ', isset( $alert['messages'] ) ? (array) $alert['messages'] : array() ), ': ' );
			if ( '' !== $line ) {
				$lines[ $line ] = true;
			}
		}
		$lines = array_keys( $lines );
		$count = count( $lines );
		if ( ! $count ) {
			return;
		}
		echo '<div class="notice notice-warning llmpulse-geo-alert"><p><strong>' . esc_html( sprintf( /* translators: %d: number of alerts. */ _n( 'LLM Pulse: %d new GEO audit alert', 'LLM Pulse: %d new GEO audit alerts', $count, 'llm-pulse' ), $count ) ) . '</strong></p><ul class="ul-disc">';
		foreach ( array_slice( $lines, 0, 3 ) as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		if ( $count > 3 ) {
			echo '<li>' . esc_html( sprintf( /* translators: %d: number of further alerts. */ _n( 'and %d more', 'and %d more', $count - 3, 'llm-pulse' ), $count - 3 ) ) . '</li>';
		}
		echo '</ul><p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=llmpulse-geo-audits' ) ) . '">' . esc_html__( 'Review audits', 'llm-pulse' ) . '</a> ';
		\LLMPulse\Admin\View::render_action_form( 'dismiss_alert', array( 'key' => 'all' ), __( 'Dismiss all', 'llm-pulse' ), array( 'class' => 'button-link', 'inline' => true ) );
		echo '</p></div>';
	}

	/**
	 * Dismisses one alert, or all with "all".
	 *
	 * @param string $key Key.
	 */
	public static function dismiss( $key ) {
		if ( 'all' === $key ) {
			delete_option( self::OPTION );
			return;
		}
		$open = get_option( self::OPTION, array() );
		if ( is_array( $open ) ) {
			unset( $open[ $key ] );
			update_option( self::OPTION, $open, false );
		}
	}

	/**
	 * Emails the admins about an event when enabled.
	 *
	 * @param string $event   Event.
	 * @param string $summary Summary.
	 */
	public static function email_for_event( $event, $summary ) {
		$enabled = (array) Settings::get( 'email_alerts', array() );
		if ( empty( $enabled[ $event ] ) ) {
			return;
		}
		$to = self::recipients();
		if ( ! $to ) {
			return;
		}
		// Webhook payloads carry no link to the app: the email points to the Activity page.
		$link = admin_url( 'admin.php?page=llmpulse-activity' );
		/* translators: 1: site name, 2: event summary. */
		$subject = sprintf( __( '[%1$s] LLM Pulse: %2$s', 'llm-pulse' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $summary );
		$body    = $summary . "\n\n" . $link . "\n\n" . __( 'You receive this because LLM Pulse email alerts are on in WordPress (LLM Pulse > Settings > Notifications).', 'llm-pulse' );
		wp_mail( $to, $subject, $body );
	}

	/**
	 * Alert and digest recipients.
	 *
	 * @return string[]
	 */
	public static function recipients() {
		$list = array_filter( array_map( 'trim', explode( ',', (string) Settings::get( 'digest_recipients', '' ) ) ), 'is_email' );
		if ( ! $list ) {
			$list = array( get_option( 'admin_email' ) );
		}
		return array_values( $list );
	}
}
