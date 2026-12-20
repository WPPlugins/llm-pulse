<?php
/**
 * Plugin settings: one autoloaded option for preferences, separate
 * non-autoloaded options for secrets.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to the plugin options.
 */
final class Settings {

	const OPTION        = 'llmpulse_settings';
	const KEY_OPTION    = 'llmpulse_api_key';
	const OAUTH_OPTION  = 'llmpulse_oauth';
	const ACCOUNT_CACHE = 'llmpulse_account_snapshot';

	/**
	 * In-request copy.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default values of every preference.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'project_id'           => 0,
			'project_name'         => '',
			'project_domain'       => '',
			'project_language'     => '',
			'project_country'      => '',
			'auth_mode'            => 'api_key', // api_key | oauth.
			'connected_at'         => 0,
			'default_range'        => 30,
			'default_brand_kind'   => 'non_brand',
			'cache_ttl'            => 6 * HOUR_IN_SECONDS,
			'auto_annotations'     => array( 'publish' => true, 'update' => false, 'theme' => true, 'plugins' => true, 'woocommerce' => true, 'llms_txt' => true ),
			'citation_sync'        => true,
			'post_types'           => array( 'post', 'page', 'product' ),
			'llms_txt_mode'        => 'off', // off | llmpulse | local.
			'llms_txt_report_id'   => 0,
			'llms_txt_auto_sync'   => true,
			'robots_rules'         => array(), // bot slug => allow|disallow.
			'bot_tracking'         => true,
			'referral_tracking'    => false,
			'tracking_retention'   => 90,
			'drain_url'            => '',
			'digest_enabled'       => false,
			'digest_recipients'    => '',
			'email_alerts'         => array( 'sentiment.negative_detected' => true, 'geo_audit_alert.triggered' => true, 'intelligence_task.completed' => false ),
			'auto_import_tasks'    => false,
			'public_blocks'        => false,
			'admin_bar'            => true,
			'dashboard_widget'     => true,
			'woocommerce'          => true,
			'language_filter_sync' => true,
		);
	}

	/**
	 * All preferences merged over the defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	/**
	 * One preference.
	 *
	 * @param string $key      Name.
	 * @param mixed  $fallback Value when unset.
	 * @return mixed
	 */
	public static function get( $key, $fallback = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Saves several preferences at once.
	 *
	 * @param array $values Name => value.
	 */
	public static function update( array $values ) {
		$all = array_merge( self::all(), $values );
		update_option( self::OPTION, $all, true );
		self::$cache = $all;
	}

	/**
	 * Clears the in-request copy (tests and multisite switches).
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * The configured project id.
	 *
	 * @return int
	 */
	public static function project_id() {
		return (int) self::get( 'project_id', 0 );
	}

	/**
	 * Whether the key comes from wp-config.php.
	 *
	 * @return bool
	 */
	public static function key_from_constant() {
		return defined( 'LLMPULSE_API_KEY' ) && '' !== (string) LLMPULSE_API_KEY;
	}

	/**
	 * The API key in clear, or null when missing or unreadable.
	 *
	 * @return string|null
	 */
	public static function api_key() {
		if ( self::key_from_constant() ) {
			return (string) LLMPULSE_API_KEY;
		}
		$sealed = get_option( self::KEY_OPTION, '' );
		return Crypto::decrypt( $sealed );
	}

	/**
	 * Whether a stored key exists but cannot be decrypted (salts changed).
	 *
	 * @return bool
	 */
	public static function key_unreadable() {
		if ( self::key_from_constant() ) {
			return false;
		}
		$sealed = (string) get_option( self::KEY_OPTION, '' );
		return '' !== $sealed && null === Crypto::decrypt( $sealed );
	}

	/**
	 * Stores the API key encrypted.
	 *
	 * @param string $key API key.
	 */
	public static function set_api_key( $key ) {
		update_option( self::KEY_OPTION, Crypto::encrypt( trim( (string) $key ) ), false );
	}

	/**
	 * OAuth state: client registration and tokens (tokens encrypted).
	 *
	 * @return array
	 */
	public static function oauth() {
		$stored = get_option( self::OAUTH_OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Saves OAuth state.
	 *
	 * @param array $state State.
	 */
	public static function set_oauth( array $state ) {
		update_option( self::OAUTH_OPTION, $state, false );
	}

	/**
	 * Whether the plugin has credentials and a project.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		if ( self::project_id() <= 0 ) {
			return false;
		}
		if ( 'oauth' === self::get( 'auth_mode' ) ) {
			$oauth = self::oauth();
			return ! empty( $oauth['access_token'] );
		}
		return null !== self::api_key();
	}

	/**
	 * Forgets credentials, project and caches.
	 */
	public static function disconnect() {
		delete_option( self::KEY_OPTION );
		delete_option( self::OAUTH_OPTION );
		delete_option( self::ACCOUNT_CACHE );
		self::update(
			array(
				'project_id'     => 0,
				'project_name'   => '',
				'project_domain' => '',
				'connected_at'   => 0,
				'auth_mode'      => 'api_key',
			)
		);
	}

	/**
	 * Base URL of the REST API (no trailing slash).
	 *
	 * @return string
	 */
	public static function api_base() {
		$base = defined( 'LLMPULSE_API_BASE' ) && LLMPULSE_API_BASE ? (string) LLMPULSE_API_BASE : 'https://api.llmpulse.ai/api/v1';
		/**
		 * Filters the LLM Pulse API base URL.
		 *
		 * @param string $base Base URL ending in /api/v1.
		 */
		return untrailingslashit( apply_filters( 'llmpulse_api_base', $base ) );
	}

	/**
	 * Origin of the API host (scheme://host[:port]), for OAuth discovery.
	 *
	 * @return string
	 */
	public static function api_origin() {
		$parts = wp_parse_url( self::api_base() );
		$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . ( isset( $parts['host'] ) ? $parts['host'] : 'api.llmpulse.ai' ) . $port;
	}

	/**
	 * Base URL of the LLM Pulse web app, for deep links.
	 *
	 * @return string
	 */
	public static function app_base() {
		$base = defined( 'LLMPULSE_APP_BASE' ) && LLMPULSE_APP_BASE ? (string) LLMPULSE_APP_BASE : 'https://llmpulse.ai';
		return untrailingslashit( apply_filters( 'llmpulse_app_base', $base ) );
	}

	/**
	 * A deep link into the LLM Pulse app for the connected project.
	 *
	 * @param string $path  Path starting with /app.
	 * @param array  $query Extra query args.
	 * @return string
	 */
	public static function app_url( $path, array $query = array() ) {
		$query = array_merge( array( 'project_id' => self::project_id() ), $query );
		return add_query_arg( array_filter( $query, static function ( $v ) { return null !== $v && '' !== $v; } ), self::app_base() . $path );
	}
}
