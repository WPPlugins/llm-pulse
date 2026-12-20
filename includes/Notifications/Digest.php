<?php
/**
 * Weekly AI visibility email digest, in the site's language.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Notifications;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Metrics;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Digest email.
 */
final class Digest {

	/**
	 * Hooks.
	 */
	public static function register() {}

	/**
	 * Builds the digest (subject, html).
	 *
	 * @return array|null
	 */
	public static function build() {
		if ( ! Settings::is_connected() ) {
			return null;
		}
		$metrics = 'visibility,ai_visibility_score,mentions,citations';
		try {
			$now  = Api::fresh( '/metrics/summary', array( 'metrics' => $metrics, 'range' => 7, 'granularity' => \LLMPulse\Support\Metrics::granularity_for( 7 ), 'brand_kind' => 'non_brand' ) );
			$prev = Api::fresh(
				'/metrics/summary',
				array(
					'metrics'     => $metrics,
					'from'        => gmdate( 'Y-m-d', time() - 13 * DAY_IN_SECONDS ),
					'to'          => gmdate( 'Y-m-d', time() - 7 * DAY_IN_SECONDS ),
					'granularity' => \LLMPulse\Support\Metrics::granularity_for( 7 ),
					'brand_kind'  => 'non_brand',
				)
			);
			$top  = Api::fresh( '/metrics/prompt_summary', array( 'range' => 7, 'sort' => 'mentions', 'per_page' => 5 ) );
		} catch ( ApiError $e ) {
			return null;
		}
		$rows = '';
		foreach ( array( 'visibility', 'ai_visibility_score', 'mentions', 'citations' ) as $m ) {
			$a     = Metrics::total( $now, $m );
			$b     = Metrics::total( $prev, $m );
			$d     = Format::delta( $a, $b, false, 'visibility' === $m );
			$color = $d['good'] ? '#008a20' : '#d63638';
			$rows .= '<tr><td style="padding:8px 12px;border-bottom:1px solid #eee">' . esc_html( I18n::metric( $m ) ) . '</td><td style="padding:8px 12px;border-bottom:1px solid #eee;font-weight:600;text-align:right">' . esc_html( Format::metric( $m, $a ) ) . '</td><td style="padding:8px 12px;border-bottom:1px solid #eee;color:' . esc_attr( $color ) . ';text-align:right">' . esc_html( $d['text'] ) . '</td></tr>';
		}
		$prompts = '';
		foreach ( isset( $top['data'] ) ? $top['data'] : array() as $p ) {
			$prompts .= '<li>' . esc_html( $p['prompt_text'] ) . ' (' . esc_html( Format::percent( $p['mention_rate'] ) ) . ')</li>';
		}
		$name    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name. */
		$subject = sprintf( __( 'Your AI visibility this week: %s', 'llm-pulse' ), $name );
		$html    = '<div style="font-family:-apple-system,Segoe UI,Roboto,sans-serif;max-width:560px;margin:0 auto;color:#1e1e1e">'
			. '<h1 style="font-size:20px;color:#2f00ff">' . esc_html__( 'Your AI visibility this week', 'llm-pulse' ) . '</h1>'
			. '<p>' . esc_html( sprintf( /* translators: %s: project name. */ __( 'How AI assistants talked about %s in the last 7 days, compared with the week before.', 'llm-pulse' ), Settings::get( 'project_name' ) ) ) . '</p>'
			. '<table style="width:100%;border-collapse:collapse">' . $rows . '</table>'
			. ( $prompts ? '<h2 style="font-size:16px">' . esc_html__( 'Prompts with the most mentions', 'llm-pulse' ) . '</h2><ul>' . $prompts . '</ul>' : '' )
			. '<p><a href="' . esc_url( admin_url( 'admin.php?page=llmpulse' ) ) . '" style="background:#2f00ff;color:#fff;padding:10px 16px;border-radius:6px;text-decoration:none">' . esc_html__( 'Open the dashboard', 'llm-pulse' ) . '</a></p>'
			. '</div>';
		return array(
			'subject' => $subject,
			'html'    => $html,
		);
	}

	/**
	 * Sends the digest (weekly cron or "send now").
	 *
	 * @param bool $force Send even when disabled.
	 * @return bool
	 */
	public static function send( $force = false ) {
		if ( ! $force && ! Settings::get( 'digest_enabled' ) ) {
			return false;
		}
		$digest = self::build();
		if ( ! $digest ) {
			return false;
		}
		$type = static function () {
			return 'text/html';
		};
		add_filter( 'wp_mail_content_type', $type );
		$sent = wp_mail( Alerts::recipients(), $digest['subject'], $digest['html'] );
		remove_filter( 'wp_mail_content_type', $type );
		return $sent;
	}
}
