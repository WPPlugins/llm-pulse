<?php
/**
 * "Sign in with LLM Pulse": OAuth 2.1 with discovery (RFC 9728, RFC 8414),
 * dynamic client registration (RFC 7591) and PKCE S256. The access token
 * reaches the MCP endpoint, which serves every plan; API keys need Scale.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Api;

use LLMPulse\Support\Crypto;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- ApiError messages are never output: Errors::render() shows translated text for each error code.

/**
 * OAuth client for one WordPress site.
 */
final class OAuth {

	const SCOPE = 'mcp:read mcp:write';

	/**
	 * Where LLM Pulse sends the browser back.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin.php?page=llmpulse-setup&llmpulse_oauth=callback' );
	}

	/**
	 * Reads the protected resource and authorization server metadata.
	 *
	 * @return array { resource, authorization_endpoint, token_endpoint, registration_endpoint, issuer }
	 * @throws ApiError When discovery fails.
	 */
	public static function discover() {
		$cached = get_transient( 'llmpulse_oauth_discovery' );
		if ( is_array( $cached ) && isset( $cached['api_origin'] ) && Settings::api_origin() === $cached['api_origin'] ) {
			return $cached;
		}
		$resource = self::get_json( Settings::api_origin() . '/.well-known/oauth-protected-resource' );
		$servers  = isset( $resource['authorization_servers'] ) && is_array( $resource['authorization_servers'] ) ? $resource['authorization_servers'] : array();
		if ( empty( $servers ) ) {
			throw new ApiError( 'ERR_OAUTH_DISCOVERY', 0 );
		}
		$server = self::get_json( untrailingslashit( $servers[0] ) . '/.well-known/oauth-authorization-server' );
		foreach ( array( 'authorization_endpoint', 'token_endpoint', 'registration_endpoint' ) as $field ) {
			if ( empty( $server[ $field ] ) ) {
				throw new ApiError( 'ERR_OAUTH_DISCOVERY', 0, $field );
			}
		}
		$meta = array(
			'api_origin'             => Settings::api_origin(),
			'resource'               => isset( $resource['resource'] ) ? $resource['resource'] : Settings::api_origin(),
			'issuer'                 => isset( $server['issuer'] ) ? $server['issuer'] : $servers[0],
			'authorization_endpoint' => $server['authorization_endpoint'],
			'token_endpoint'         => $server['token_endpoint'],
			'registration_endpoint'  => $server['registration_endpoint'],
		);
		set_transient( 'llmpulse_oauth_discovery', $meta, DAY_IN_SECONDS );
		return $meta;
	}

	/**
	 * Registers this site as an OAuth client once per redirect URI.
	 *
	 * @param array $meta Discovery metadata.
	 * @return string client_id
	 * @throws ApiError On failure.
	 */
	public static function client_id( array $meta ) {
		$state = Settings::oauth();
		if ( ! empty( $state['client_id'] ) && isset( $state['redirect_uri'], $state['issuer'] ) && self::redirect_uri() === $state['redirect_uri'] && $meta['issuer'] === $state['issuer'] ) {
			return $state['client_id'];
		}
		$name     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$response = wp_remote_post(
			$meta['registration_endpoint'],
			array(
				'timeout'            => 20,
				'reject_unsafe_urls' => self::foreign( $meta['registration_endpoint'] ),
				'headers'            => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'User-Agent'   => Client::user_agent(),
				),
				'body'               => wp_json_encode(
					array(
						/* translators: %s: site name. */
						'client_name'                => sprintf( __( 'WordPress: %s', 'llm-pulse' ), $name ? $name : wp_parse_url( home_url(), PHP_URL_HOST ) ),
						'redirect_uris'              => array( self::redirect_uri() ),
						'grant_types'                => array( 'authorization_code', 'refresh_token' ),
						'response_types'             => array( 'code' ),
						'token_endpoint_auth_method' => 'none',
						'scope'                      => self::SCOPE,
					)
				),
			)
		);
		$data = self::decode( $response, 'ERR_OAUTH_REGISTRATION' );
		if ( empty( $data['client_id'] ) ) {
			throw new ApiError( 'ERR_OAUTH_REGISTRATION', 0 );
		}
		$state['client_id']    = (string) $data['client_id'];
		$state['redirect_uri'] = self::redirect_uri();
		$state['issuer']       = $meta['issuer'];
		Settings::set_oauth( $state );
		return $state['client_id'];
	}

	/**
	 * Starts the flow: returns the authorization URL to send the browser to.
	 *
	 * @return string
	 * @throws ApiError On failure.
	 */
	public static function begin() {
		$meta      = self::discover();
		$client_id = self::client_id( $meta );
		$verifier  = self::base64url( random_bytes( 48 ) );
		$state     = wp_generate_password( 32, false, false );
		set_transient(
			'llmpulse_oauth_pending_' . get_current_user_id(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
			),
			15 * MINUTE_IN_SECONDS
		);
		return add_query_arg(
			array(
				'response_type'         => 'code',
				'client_id'             => rawurlencode( $client_id ),
				'redirect_uri'          => rawurlencode( self::redirect_uri() ),
				'scope'                 => rawurlencode( self::SCOPE ),
				'state'                 => $state,
				'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
				'code_challenge_method' => 'S256',
				'resource'              => rawurlencode( $meta['resource'] ),
			),
			$meta['authorization_endpoint']
		);
	}

	/**
	 * Finishes the flow with the code LLM Pulse sent back.
	 *
	 * @param string $code  Authorization code.
	 * @param string $state State echoed back.
	 * @throws ApiError On failure.
	 */
	public static function complete( $code, $state ) {
		$key     = 'llmpulse_oauth_pending_' . get_current_user_id();
		$pending = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $pending ) || ! hash_equals( (string) $pending['state'], (string) $state ) ) {
			throw new ApiError( 'ERR_OAUTH_STATE', 0 );
		}
		$meta   = self::discover();
		$client = self::client_id( $meta );
		$tokens = self::token_request(
			$meta,
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => self::redirect_uri(),
				'client_id'     => $client,
				'code_verifier' => $pending['verifier'],
				'resource'      => $meta['resource'],
			)
		);
		self::store_tokens( $tokens );
	}

	/**
	 * A valid access token, refreshed when it is about to expire.
	 *
	 * @return string|null
	 */
	public static function access_token() {
		$state = Settings::oauth();
		if ( empty( $state['access_token'] ) ) {
			return null;
		}
		$token = Crypto::decrypt( $state['access_token'] );
		if ( null === $token ) {
			return null;
		}
		$expires = isset( $state['expires_at'] ) ? (int) $state['expires_at'] : 0;
		if ( $expires && $expires - 120 < time() && ! empty( $state['refresh_token'] ) ) {
			try {
				return self::refresh();
			} catch ( ApiError $e ) {
				return $token;
			}
		}
		return $token;
	}

	/**
	 * Uses the refresh token.
	 *
	 * @return string New access token.
	 * @throws ApiError On failure.
	 */
	public static function refresh() {
		$state   = Settings::oauth();
		$refresh = isset( $state['refresh_token'] ) ? Crypto::decrypt( $state['refresh_token'] ) : null;
		if ( ! $refresh ) {
			throw new ApiError( 'ERR_OAUTH_EXPIRED', 401 );
		}
		$meta   = self::discover();
		$tokens = self::token_request(
			$meta,
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
				'client_id'     => isset( $state['client_id'] ) ? $state['client_id'] : '',
				'resource'      => $meta['resource'],
			)
		);
		self::store_tokens( $tokens );
		return (string) $tokens['access_token'];
	}

	/**
	 * Whether the site holds an OAuth grant.
	 *
	 * @return bool
	 */
	public static function has_grant() {
		$state = Settings::oauth();
		return ! empty( $state['access_token'] );
	}

	/**
	 * Calls the token endpoint (form encoded).
	 *
	 * @param array $meta   Discovery.
	 * @param array $fields Form fields.
	 * @return array
	 * @throws ApiError On failure.
	 */
	private static function token_request( array $meta, array $fields ) {
		$response = wp_remote_post(
			$meta['token_endpoint'],
			array(
				'timeout'            => 20,
				'reject_unsafe_urls' => self::foreign( $meta['token_endpoint'] ),
				'headers'            => array(
					'Accept'     => 'application/json',
					'User-Agent' => Client::user_agent(),
				),
				'body'               => $fields,
			)
		);
		$data = self::decode( $response, 'ERR_OAUTH_TOKEN' );
		if ( empty( $data['access_token'] ) ) {
			throw new ApiError( 'ERR_OAUTH_TOKEN', 0, isset( $data['error'] ) ? (string) $data['error'] : '' );
		}
		return $data;
	}

	/**
	 * Saves tokens encrypted.
	 *
	 * @param array $tokens Token response.
	 */
	private static function store_tokens( array $tokens ) {
		$state                 = Settings::oauth();
		$state['access_token'] = Crypto::encrypt( (string) $tokens['access_token'] );
		if ( ! empty( $tokens['refresh_token'] ) ) {
			$state['refresh_token'] = Crypto::encrypt( (string) $tokens['refresh_token'] );
		}
		$state['expires_at'] = isset( $tokens['expires_in'] ) ? time() + (int) $tokens['expires_in'] : 0;
		$state['scope']      = isset( $tokens['scope'] ) ? (string) $tokens['scope'] : self::SCOPE;
		$state['granted_at'] = time();
		Settings::set_oauth( $state );
	}

	/**
	 * GET a JSON document.
	 *
	 * @param string $url URL.
	 * @return array
	 * @throws ApiError On failure.
	 */
	private static function get_json( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'            => 15,
				'reject_unsafe_urls' => self::foreign( $url ),
				'headers'            => array(
					'Accept'     => 'application/json',
					'User-Agent' => Client::user_agent(),
				),
			)
		);
		return self::decode( $response, 'ERR_OAUTH_DISCOVERY' );
	}

	/**
	 * Decodes a JSON response or throws.
	 *
	 * @param array|\WP_Error $response Response.
	 * @param string          $code     Error code on failure.
	 * @return array
	 * @throws ApiError On failure.
	 */
	private static function decode( $response, $code ) {
		if ( is_wp_error( $response ) ) {
			throw new ApiError( 'ERR_NETWORK', 0, $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
			$detail = is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : (string) $status;
			throw new ApiError( $code, $status, $detail );
		}
		return $data;
	}

	/**
	 * Whether a discovered URL is on another host than the API: those come from
	 * a server's metadata and must never reach private networks (SSRF).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function foreign( $url ) {
		return strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( Settings::api_origin(), PHP_URL_HOST ) );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	public static function base64url( $bytes ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE encoding.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
