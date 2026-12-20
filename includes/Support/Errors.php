<?php
/**
 * Error code => translated, actionable copy. Raw API messages are never shown.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Support;

use LLMPulse\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Maps ApiError codes to UI copy.
 */
final class Errors {

	/**
	 * Copy for an error.
	 *
	 * @param ApiError $error Error.
	 * @return array { message, link, link_label, kind: error|warning|info|plan|connect }
	 */
	public static function describe( ApiError $error ) {
		$code = $error->error_code;
		$link = '';
		$label = '';
		$kind  = 'error';
		switch ( $code ) {
			case 'ERR_NOT_CONFIGURED':
				$message = __( 'Connect LLM Pulse to see this.', 'llm-pulse' );
				$link    = admin_url( 'admin.php?page=llmpulse-setup' );
				$label   = __( 'Connect', 'llm-pulse' );
				$kind    = 'connect';
				break;
			case 'ERR_MISSING_AUTH':
			case 'ERR_INVALID_API_KEY':
			case 'ERR_REVOKED_API_KEY':
				$message = __( 'LLM Pulse did not accept the API key. It may have been revoked: create a new key and connect again.', 'llm-pulse' );
				$link    = admin_url( 'admin.php?page=llmpulse-setup' );
				$label   = __( 'Connect again', 'llm-pulse' );
				break;
			case 'ERR_KEY_UNREADABLE':
				$message = __( 'The stored API key can no longer be read (the site security keys changed). Paste your key again.', 'llm-pulse' );
				$link    = admin_url( 'admin.php?page=llmpulse-setup' );
				$label   = __( 'Connect again', 'llm-pulse' );
				break;
			case 'ERR_OAUTH_EXPIRED':
				$message = __( 'Your LLM Pulse sign-in expired. Sign in again to keep your data flowing.', 'llm-pulse' );
				$link    = admin_url( 'admin.php?page=llmpulse-setup' );
				$label   = __( 'Sign in again', 'llm-pulse' );
				break;
			case 'ERR_PLAN_REQUIRED':
				$message = __( 'Your LLM Pulse plan does not include this. Upgrade to unlock it.', 'llm-pulse' );
				$link    = Settings::app_base() . '/app/plans';
				$label   = __( 'See plans', 'llm-pulse' );
				$kind    = 'plan';
				break;
			case 'ERR_ACCOUNT_INACTIVE':
				$message = __( 'Your LLM Pulse account is not active. Renew your subscription to see new data.', 'llm-pulse' );
				$link    = Settings::app_base() . '/app/plans';
				$label   = __( 'Manage subscription', 'llm-pulse' );
				break;
			case 'ERR_INSUFFICIENT_SCOPE':
				$message = __( 'This API key is read only. Create a read and write key to make changes from WordPress.', 'llm-pulse' );
				$link    = Settings::app_base() . '/app/api_keys';
				$label   = __( 'API keys', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_INSUFFICIENT_PERMISSION':
				$message = __( 'Your LLM Pulse team role does not allow this action. Ask the account owner for access.', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_KEY_PROJECT_SCOPED':
				$message = __( 'This API key is limited to some projects, so it cannot act on the whole account.', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_PROJECT_NOT_FOUND':
				$message = __( 'The connected project no longer exists or this key cannot see it. Choose a project again.', 'llm-pulse' );
				$link    = admin_url( 'admin.php?page=llmpulse-setup' );
				$label   = __( 'Choose project', 'llm-pulse' );
				break;
			case 'ERR_NOT_FOUND':
			case 'ERR_DRAFT_NOT_FOUND':
				$message = __( 'Not found. It may have been deleted in LLM Pulse.', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_LIMIT_REACHED':
				$message = __( 'You reached a limit of your LLM Pulse plan for this action. Try again after it resets or upgrade.', 'llm-pulse' );
				$link    = admin_url( 'admin.php?page=llmpulse-account' );
				$label   = __( 'See usage', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_QUOTA_EXCEEDED':
				$message = __( 'You used all of this quota for the period. Try again after it resets or upgrade.', 'llm-pulse' );
				$link    = admin_url( 'admin.php?page=llmpulse-account' );
				$label   = __( 'See usage', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_RATE_LIMITED':
				$message = $error->retry_after
					/* translators: %d: seconds. */
					? sprintf( _n( 'LLM Pulse is busy. Try again in %d second.', 'LLM Pulse is busy. Try again in %d seconds.', $error->retry_after, 'llm-pulse' ), $error->retry_after )
					: __( 'LLM Pulse is busy. Try again in a minute.', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_INVALID_PARAM':
			case 'ERR_INVALID_RANGE':
				$message = __( 'LLM Pulse could not accept these values. Check them and try again; an item created a moment ago may need a few minutes first.', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_STALE_CONTENT':
				$message = __( 'This content changed in LLM Pulse since you opened it. Reload and apply your edits again.', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_GENERATION_FAILED':
				$message = __( 'The AI generation failed. Try again.', 'llm-pulse' );
				break;
			case 'ERR_INTEGRATION_UNAVAILABLE':
				$message = __( 'This integration is not available for your account.', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_DRAFT_STATE':
				$message = __( 'This project draft cannot take that step now.', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_SEARCH_CONSOLE_NOT_CONNECTED':
				$message = __( 'Google Search Console is not connected to this project yet.', 'llm-pulse' );
				$kind    = 'connect';
				$label   = __( 'Connect Search Console', 'llm-pulse' );
				break;
			case 'ERR_SEARCH_CONSOLE_ACCESS_REVOKED':
				$message = __( 'Google Search Console refused the stored access. Reconnect it in LLM Pulse.', 'llm-pulse' );
				$kind    = 'connect';
				$label   = __( 'Reconnect', 'llm-pulse' );
				break;
			case 'ERR_SEARCH_CONSOLE_UPSTREAM':
			case 'ERR_WEB_ANALYTICS_UPSTREAM':
			case 'ERR_CMS_UPSTREAM':
				$message = __( 'The connected service is not answering right now. Try again later.', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_BING_WEBMASTER_NOT_CONNECTED':
				$message = __( 'Bing Webmaster Tools is not connected to this project yet.', 'llm-pulse' );
				$kind    = 'connect';
				$label   = __( 'Connect Bing Webmaster Tools', 'llm-pulse' );
				break;
			case 'ERR_AI_TRAFFIC_NOT_CONNECTED':
			case 'ERR_WEB_ANALYTICS_NOT_CONNECTED':
				$message = __( 'No web analytics provider (Google Analytics 4, Matomo, Plausible...) is connected to this project yet.', 'llm-pulse' );
				$kind    = 'connect';
				$label   = __( 'Connect analytics', 'llm-pulse' );
				break;
			case 'ERR_WEB_ANALYTICS_ACCESS_REVOKED':
				$message = __( 'Your analytics provider refused the stored access. Reconnect it in LLM Pulse.', 'llm-pulse' );
				$kind    = 'connect';
				$label   = __( 'Reconnect', 'llm-pulse' );
				break;
			case 'ERR_WEB_ANALYTICS_INVALID_QUERY':
				$message = __( 'Your analytics provider rejected this query.', 'llm-pulse' );
				$kind    = 'warning';
				break;
			case 'ERR_AGENT_TRAFFIC_NOT_CONNECTED':
				$message = __( 'No AI crawler log source (Cloudflare, log drain or import) is connected in LLM Pulse. This site\'s own crawler log is shown instead.', 'llm-pulse' );
				$kind    = 'connect';
				$label   = __( 'Connect Agent Analytics', 'llm-pulse' );
				break;
			case 'ERR_CMS_NOT_CONNECTED':
				$message = __( 'LLM Pulse is not connected to a WordPress site for this project yet.', 'llm-pulse' );
				$kind    = 'connect';
				$label   = __( 'Connect this site', 'llm-pulse' );
				break;
			case 'ERR_CMS_ACCESS_REVOKED':
			case 'ERR_CMS_REJECTED':
				$message = __( 'This site refused LLM Pulse\'s access. Run the connection check below and reconnect.', 'llm-pulse' );
				$kind    = 'connect';
				$label   = __( 'Reconnect', 'llm-pulse' );
				break;
			case 'ERR_REST_ONLY':
				$message = __( 'This feature needs an API key connection (Scale plan). Sign-in connections cannot use it.', 'llm-pulse' );
				$kind    = 'plan';
				break;
			case 'ERR_OAUTH_DISCOVERY':
			case 'ERR_OAUTH_REGISTRATION':
			case 'ERR_OAUTH_TOKEN':
			case 'ERR_OAUTH_STATE':
				$message = __( 'Signing in with LLM Pulse did not complete. Try again.', 'llm-pulse' );
				break;
			case 'ERR_TIMEOUT':
			case 'ERR_NETWORK':
				$message = __( 'Could not reach LLM Pulse from this server. Check that outgoing HTTPS requests are allowed.', 'llm-pulse' );
				break;
			default:
				$message = __( 'LLM Pulse could not complete the request. Try again in a moment.', 'llm-pulse' );
		}
		if ( 'connect' === $kind && $error->connect_url() ) {
			$link = $error->connect_url();
		}
		if ( 'connect' === $kind && ! $link ) {
			$link = Settings::app_url( '/app/project_settings', array( 'tab' => 'data_connections' ) );
		}
		return array(
			'code'       => $code,
			'message'    => $message,
			'link'       => $link,
			'link_label' => $label ? $label : ( $link ? __( 'Open', 'llm-pulse' ) : '' ),
			'kind'       => $kind,
			'request_id' => $error->request_id,
		);
	}

	/**
	 * Renders an inline notice for an error.
	 *
	 * @param ApiError $error   Error.
	 * @param bool     $compact Smaller block inside cards.
	 */
	public static function render( ApiError $error, $compact = false ) {
		$d       = self::describe( $error );
		$classes = 'llmpulse-error llmpulse-error--' . $d['kind'] . ( $compact ? ' is-compact' : '' );
		echo '<div class="' . esc_attr( $classes ) . '" data-error-code="' . esc_attr( $d['code'] ) . '">';
		echo '<p>' . esc_html( $d['message'] );
		if ( $d['link'] ) {
			$external = 0 !== strpos( $d['link'], admin_url() );
			echo ' <a href="' . esc_url( $d['link'] ) . '"' . ( $external ? ' target="_blank" rel="noopener noreferrer"' : '' ) . '>' . esc_html( $d['link_label'] ) . '</a>';
		}
		echo '</p>';
		if ( $d['request_id'] && ! $compact ) {
			/* translators: %s: request id for support. */
			echo '<p class="llmpulse-error__id">' . esc_html( sprintf( __( 'Request ID: %s', 'llm-pulse' ), $d['request_id'] ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Message string for JSON responses.
	 *
	 * @param ApiError $error Error.
	 * @return array
	 */
	public static function for_json( ApiError $error ) {
		return self::describe( $error );
	}
}
