<?php
/**
 * admin-post.php dispatcher for every write action of the admin pages.
 *
 * Each page class may declare `public static function actions()` returning
 * name => [capability, callable, field types]. The nonce (llmpulse_<name>,
 * field _llmpulse_nonce) and the capability are checked first; the handler
 * then receives the sanitized POST array (see handle()) and returns the URL
 * to go back to (or null for the referer).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Seo\Toolkit\Verification;
use LLMPulse\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Action router.
 */
final class Actions {

	/**
	 * Registry cache.
	 *
	 * @var array|null
	 */
	private static $registry = null;

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'admin_post_llmpulse', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Fields every action may send, and how they are sanitized.
	 */
	const COMMON_FIELDS = array(
		'back'           => 'url',
		'_llmpulse_back' => 'url',
	);

	/**
	 * Every action name => [cap, callable, field types].
	 *
	 * @return array
	 */
	public static function registry() {
		if ( null !== self::$registry ) {
			return self::$registry;
		}
		self::$registry = array(
			'refresh' => array( Capabilities::VIEW, array( __CLASS__, 'refresh' ) ),
		);
		$classes = array_merge( Admin::page_classes(), array( '\LLMPulse\Admin\Setup', '\LLMPulse\Integrations\WooCommerce', '\LLMPulse\Admin\PostsColumns', '\LLMPulse\Admin\Network' ) );
		foreach ( $classes as $class ) {
			if ( method_exists( $class, 'actions' ) ) {
				self::$registry = array_merge( self::$registry, $class::actions() );
			}
		}
		return self::$registry;
	}

	/**
	 * Handles admin-post.php?action=llmpulse.
	 */
	public static function handle() {
		$action = isset( $_POST['llmpulse_action'] ) ? sanitize_key( wp_unslash( $_POST['llmpulse_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below per action.
		$all    = self::registry();
		if ( ! isset( $all[ $action ] ) ) {
			wp_die( esc_html__( 'Unknown action.', 'llm-pulse' ), 400 );
		}
		check_admin_referer( 'llmpulse_' . $action, '_llmpulse_nonce' );
		$cap      = $all[ $action ][0];
		$callback = $all[ $action ][1];
		if ( ! current_user_can( $cap ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'llm-pulse' ), 403 );
		}
		// Every field is plain text by default (sanitize_textarea_field(): no
		// markup, line breaks kept). That deletes percent-encoded octets
		// ("/caf%C3%A9/" becomes "/caf/") and markup, so an action declares the
		// fields that need another sanitizer:
		// - url: esc_url_raw();
		// - plain: wp_strip_all_tags(), for paths, patterns and text files
		//   (llms.txt, robots.txt, ads.txt, CSV, JSON) that keep "%" and "&";
		// - html: wp_kses_post();
		// - verification: Verification::clean(), which keeps only the code of a
		//   pasted verification meta tag (letters, digits and _-.=+/:).
		// Handlers then validate each value (allowed values, formats, lengths).
		$post  = map_deep( wp_unslash( $_POST ), 'sanitize_textarea_field' );
		$types = array_merge( self::COMMON_FIELDS, isset( $all[ $action ][2] ) ? (array) $all[ $action ][2] : array() );
		foreach ( $types as $name => $type ) {
			if ( ! isset( $_POST[ $name ] ) ) {
				continue;
			}
			if ( 'url' === $type ) {
				$post[ $name ] = map_deep( wp_unslash( $_POST[ $name ] ), 'esc_url_raw' );
			} elseif ( 'plain' === $type ) {
				$post[ $name ] = map_deep( wp_unslash( $_POST[ $name ] ), 'wp_strip_all_tags' );
			} elseif ( 'html' === $type ) {
				$post[ $name ] = map_deep( wp_unslash( $_POST[ $name ] ), 'wp_kses_post' );
			} elseif ( 'verification' === $type ) {
				$post[ $name ] = map_deep( wp_unslash( $_POST[ $name ] ), array( Verification::class, 'clean' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verification::clean() keeps only letters, digits and _-.=+/:.
			}
		}
		$back = self::back_url( $post );
		try {
			$result = call_user_func( $callback, $post );
			if ( is_string( $result ) && '' !== $result ) {
				$back = $result;
			}
		} catch ( ApiError $e ) {
			Notices::flash_error( $e );
		}
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Where to go after an action.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	private static function back_url( array $post ) {
		foreach ( array( 'back', '_llmpulse_back' ) as $field ) {
			if ( ! empty( $post[ $field ] ) && is_string( $post[ $field ] ) ) {
				$url = esc_url_raw( $post[ $field ] );
				if ( '' === $url ) {
					// A disallowed scheme (javascript:...) sanitizes to nothing: go back to the referer instead of a blank page.
					continue;
				}
				if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
					// An absolute path from REQUEST_URI: add only scheme and host, since
					// home_url() would repeat the folder of sites installed in a subdirectory.
					$parts = wp_parse_url( admin_url() );
					$url   = ( is_ssl() ? 'https' : 'http' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $url;
				}
				return wp_validate_redirect( $url, admin_url( 'admin.php?page=llmpulse' ) );
			}
		}
		$ref = wp_get_referer();
		return $ref ? $ref : admin_url( 'admin.php?page=llmpulse' );
	}

	/**
	 * "Refresh data".
	 *
	 * @return null
	 */
	public static function refresh() {
		if ( Api::refresh() ) {
			Notices::flash( 'success', __( 'Data refreshed from LLM Pulse.', 'llm-pulse' ) );
		} else {
			Notices::flash( 'info', __( 'Data was refreshed less than a minute ago.', 'llm-pulse' ) );
		}
		return null;
	}

	/**
	 * Sanitized text field from POST.
	 *
	 * @param array  $post POST.
	 * @param string $name Field.
	 * @return string
	 */
	public static function text( array $post, $name ) {
		return isset( $post[ $name ] ) && is_scalar( $post[ $name ] ) ? sanitize_text_field( (string) $post[ $name ] ) : '';
	}

	/**
	 * Sanitized textarea field from POST.
	 *
	 * @param array  $post POST.
	 * @param string $name Field.
	 * @return string
	 */
	public static function textarea( array $post, $name ) {
		// Browsers submit CRLF line endings: send LLM Pulse plain "\n".
		return isset( $post[ $name ] ) && is_scalar( $post[ $name ] ) ? sanitize_textarea_field( str_replace( array( "\r\n", "\r" ), "\n", (string) $post[ $name ] ) ) : '';
	}

	/**
	 * Positive integer from POST.
	 *
	 * @param array  $post POST.
	 * @param string $name Field.
	 * @return int
	 */
	public static function int( array $post, $name ) {
		return isset( $post[ $name ] ) && is_scalar( $post[ $name ] ) ? max( 0, (int) $post[ $name ] ) : 0;
	}

	/**
	 * List of positive integers from POST.
	 *
	 * @param array  $post POST.
	 * @param string $name Field.
	 * @return int[]
	 */
	public static function ids( array $post, $name ) {
		if ( empty( $post[ $name ] ) ) {
			return array();
		}
		$values = is_array( $post[ $name ] ) ? $post[ $name ] : explode( ',', (string) $post[ $name ] );
		return array_values( array_filter( array_map( 'absint', $values ) ) );
	}

	/**
	 * Lines of a textarea as a cleaned list.
	 *
	 * @param array  $post POST.
	 * @param string $name Field.
	 * @return string[]
	 */
	public static function lines( array $post, $name ) {
		$text = self::textarea( $post, $name );
		return array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', $text ) ) ) );
	}
}
