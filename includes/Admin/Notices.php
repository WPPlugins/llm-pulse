<?php
/**
 * One-shot notices shown after a redirect (post/redirect/get).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Per-user flash messages.
 */
final class Notices {

	/**
	 * Queues a notice for the current user's next page.
	 *
	 * @param string $type    success|error|warning|info.
	 * @param string $message Plain text.
	 * @param string $link    Optional URL.
	 * @param string $label   Optional link label.
	 */
	public static function flash( $type, $message, $link = '', $label = '' ) {
		$key   = self::key();
		$queue = get_transient( $key );
		$queue = is_array( $queue ) ? $queue : array();
		$queue[] = array(
			'type'    => $type,
			'message' => (string) $message,
			'link'    => (string) $link,
			'label'   => (string) $label,
		);
		set_transient( $key, $queue, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Flash for an API error.
	 *
	 * @param \LLMPulse\Api\ApiError $error Error.
	 */
	public static function flash_error( \LLMPulse\Api\ApiError $error ) {
		$d = \LLMPulse\Support\Errors::describe( $error );
		self::flash( 'plan' === $d['kind'] || 'warning' === $d['kind'] ? 'warning' : 'error', $d['message'], $d['link'], $d['link_label'] );
	}

	/**
	 * Prints and clears queued notices.
	 */
	public static function render() {
		$key   = self::key();
		$queue = get_transient( $key );
		if ( ! is_array( $queue ) || empty( $queue ) ) {
			return;
		}
		delete_transient( $key );
		foreach ( $queue as $n ) {
			$type = in_array( $n['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $n['type'] : 'info';
			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible llmpulse-flash"><p>' . esc_html( $n['message'] );
			if ( $n['link'] ) {
				echo ' <a href="' . esc_url( $n['link'] ) . '">' . esc_html( $n['label'] ? $n['label'] : __( 'Open', 'llm-pulse' ) ) . '</a>';
			}
			echo '</p></div>';
		}
	}

	/**
	 * Transient key of the current user.
	 *
	 * @return string
	 */
	private static function key() {
		return 'llmpulse_flash_' . get_current_user_id();
	}
}
