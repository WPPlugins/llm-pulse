<?php
/**
 * Privacy policy suggestion. The plugin stores no personal data: crawler and
 * referral logs keep no IP address, cookie values are only the AI source.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Privacy policy text.
 */
final class Privacy {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'policy' ) );
	}

	/**
	 * Adds suggested privacy policy content.
	 */
	public static function policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p class="privacy-policy-tutorial">' . esc_html__( 'LLM Pulse measures how AI assistants talk about this site. It sends no visitor data to LLM Pulse.', 'llm-pulse' ) . '</p>';
		$text .= '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'llm-pulse' ) . '</strong> ';
		$text .= esc_html__( 'When you arrive on this site from an AI assistant (such as ChatGPT or Perplexity), we record which assistant sent you and the page you landed on, without your IP address or any identifier. If you then place an order, we store which assistant referred the visit with the order. A first-party cookie named llmpulse_ai_src keeps only the assistant\'s name for up to 30 days.', 'llm-pulse' ) . '</p>';
		wp_add_privacy_policy_content( 'LLM Pulse', wp_kses_post( $text ) );
	}
}
