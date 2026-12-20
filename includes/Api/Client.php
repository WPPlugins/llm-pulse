<?php
/**
 * HTTP client for LLM Pulse API v1, over two transports:
 *  - REST with a Bearer API key (Scale plan and above), the default;
 *  - MCP over OAuth 2.1 (every plan): each REST operation is sent as the
 *    MCP tool that returns the same data (resources/mcp-routes.json).
 *
 * Callers always speak REST paths; the transport is invisible to them.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Api;

use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- ApiError messages are never output: Errors::render() shows translated text for each error code.

/**
 * Thin wrapper over wp_remote_request with stable error codes.
 */
class Client {

	const TIMEOUT          = 20;
	const MCP_PROTOCOL     = '2025-06-18';
	const LOG_TRANSIENT    = 'llmpulse_request_log';
	const RATE_TRANSIENT   = 'llmpulse_rate_limit';
	const MAX_LOG_ENTRIES  = 60;

	/**
	 * Credential: API key or OAuth access token.
	 *
	 * @var string
	 */
	private $token;

	/**
	 * Transport: rest | mcp.
	 *
	 * @var string
	 */
	private $transport;

	/**
	 * Base URL ending in /api/v1.
	 *
	 * @var string
	 */
	private $base;

	/**
	 * Requests made during this PHP request, flushed once on shutdown.
	 *
	 * @var array
	 */
	private static $pending_log = array();

	/**
	 * Whether the shutdown flush is hooked.
	 *
	 * @var bool
	 */
	private static $flush_hooked = false;

	/**
	 * Decoded resources/mcp-routes.json.
	 *
	 * @var array|null
	 */
	private static $routes = null;

	/**
	 * Constructor.
	 *
	 * @param string      $token     API key or access token.
	 * @param string      $transport rest|mcp.
	 * @param string|null $base      Base URL.
	 */
	public function __construct( $token, $transport = 'rest', $base = null ) {
		$this->token     = (string) $token;
		$this->transport = 'mcp' === $transport ? 'mcp' : 'rest';
		$this->base      = $base ? untrailingslashit( $base ) : Settings::api_base();
	}

	/**
	 * The client for the site's stored credentials, or null when none.
	 *
	 * @return Client|null
	 */
	public static function from_settings() {
		if ( 'oauth' === Settings::get( 'auth_mode' ) ) {
			$token = OAuth::access_token();
			return $token ? new self( $token, 'mcp' ) : null;
		}
		$key = Settings::api_key();
		return $key ? new self( $key, 'rest' ) : null;
	}

	/**
	 * Transport in use.
	 *
	 * @return string
	 */
	public function transport() {
		return $this->transport;
	}

	/**
	 * Base URL.
	 *
	 * @return string
	 */
	public function base() {
		return $this->base;
	}

	/**
	 * GET.
	 *
	 * @param string $path  REST path, e.g. /metrics/summary.
	 * @param array  $query Query parameters.
	 * @return array
	 */
	public function get( $path, array $query = array() ) {
		return $this->request( 'GET', $path, $query );
	}

	/**
	 * POST.
	 *
	 * @param string $path  Path.
	 * @param array  $body  JSON body.
	 * @param array  $query Query.
	 * @return array
	 */
	public function post( $path, array $body = array(), array $query = array() ) {
		return $this->request( 'POST', $path, $query, $body );
	}

	/**
	 * PATCH.
	 *
	 * @param string $path Path.
	 * @param array  $body Body.
	 * @return array
	 */
	public function patch( $path, array $body = array() ) {
		return $this->request( 'PATCH', $path, array(), $body );
	}

	/**
	 * PUT.
	 *
	 * @param string $path Path.
	 * @param array  $body Body.
	 * @return array
	 */
	public function put( $path, array $body = array() ) {
		return $this->request( 'PUT', $path, array(), $body );
	}

	/**
	 * DELETE.
	 *
	 * @param string $path  Path.
	 * @param array  $query Query.
	 * @return array
	 */
	public function delete( $path, array $query = array() ) {
		return $this->request( 'DELETE', $path, $query );
	}

	/**
	 * Sends one operation and returns the decoded JSON.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   REST path.
	 * @param array      $query  Query.
	 * @param array|null $body   Body.
	 * @return array
	 * @throws ApiError On any failure.
	 */
	public function request( $method, $path, array $query = array(), $body = null ) {
		$method = strtoupper( $method );
		$path   = '/' . ltrim( $path, '/' );
		if ( 'mcp' === $this->transport ) {
			return $this->request_mcp( $method, $path, $query, $body );
		}
		return $this->request_rest( $method, $path, $query, $body );
	}

	/**
	 * Raw CSV export of a REST read (output=csv). REST transport only.
	 *
	 * @param string $path  Path.
	 * @param array  $query Query.
	 * @return string CSV text.
	 * @throws ApiError On failure.
	 */
	public function csv( $path, array $query = array() ) {
		if ( 'mcp' === $this->transport ) {
			throw new ApiError( 'ERR_REST_ONLY', 0 );
		}
		$query['output'] = 'csv';
		$response        = $this->send( 'GET', $this->base . $path . self::query_string( $query ), null, 'text/csv' );
		$status          = (int) wp_remote_retrieve_response_code( $response['raw'] );
		if ( $status < 200 || $status >= 300 ) {
			throw $this->error_from( $response['raw'], $status );
		}
		return (string) wp_remote_retrieve_body( $response['raw'] );
	}

	/**
	 * REST transport.
	 *
	 * @param string     $method Method.
	 * @param string     $path   Path.
	 * @param array      $query  Query.
	 * @param array|null $body   Body.
	 * @return array
	 * @throws ApiError On failure.
	 */
	private function request_rest( $method, $path, array $query, $body ) {
		$url      = $this->base . $path . self::query_string( $query );
		$response = $this->send( $method, $url, null === $body ? null : wp_json_encode( (object) $body ) );
		$raw      = $response['raw'];
		$status   = (int) wp_remote_retrieve_response_code( $raw );
		$this->track_rate_limit( $raw );
		self::log( $method, $path, $status, $response['ms'], (string) wp_remote_retrieve_header( $raw, 'x-request-id' ), 'rest' );

		if ( $status < 200 || $status >= 300 ) {
			throw $this->error_from( $raw, $status );
		}
		$text = (string) wp_remote_retrieve_body( $raw );
		if ( '' === $text ) {
			return array();
		}
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			throw new ApiError( 'ERR_UNEXPECTED_RESPONSE', $status );
		}
		return $data;
	}

	/**
	 * MCP transport: REST operation => tools/call.
	 *
	 * @param string     $method Method.
	 * @param string     $path   Path.
	 * @param array      $query  Query.
	 * @param array|null $body   Body.
	 * @return array
	 * @throws ApiError On failure.
	 */
	private function request_mcp( $method, $path, array $query, $body ) {
		$route = self::route_for( $method, $path );
		if ( ! $route ) {
			throw new ApiError( 'ERR_REST_ONLY', 0, $method . ' ' . $path );
		}
		$arguments = array_merge( $query, is_array( $body ) ? $body : array(), $route['args'] );
		foreach ( $arguments as $name => $value ) {
			// Ids the MCP tools declare as strings keep their type even when all digits.
			$string_ids = array( 'audit_id', 'report_id', 'draft_id', 'generation_id' );
			if ( is_string( $value ) && ctype_digit( $value ) && ! in_array( $name, $string_ids, true ) && ( 'project_id' === $name || '_id' === substr( $name, -3 ) || in_array( $name, array( 'id', 'page', 'per_page', 'range', 'sequence', 'prompt' ), true ) ) ) {
				$arguments[ $name ] = (int) $value;
			}
		}
		$result = $this->mcp_call( 'tools/call', array( 'name' => $route['tool'], 'arguments' => (object) $arguments ), $path );
		if ( ! empty( $result['isError'] ) ) {
			$payload = array();
			if ( isset( $result['content'][0]['text'] ) ) {
				$decoded = json_decode( (string) $result['content'][0]['text'], true );
				$payload = is_array( $decoded ) ? $decoded : array( 'error' => $result['content'][0]['text'] );
			}
			$code = isset( $payload['code'] ) ? (string) $payload['code'] : 'ERR_UNEXPECTED_RESPONSE';
			$meta = array();
			if ( isset( $payload['connect_url'] ) ) {
				$meta['connect_url'] = $payload['connect_url'];
			}
			throw new ApiError( $code, 200, isset( $payload['error'] ) ? (string) $payload['error'] : $code, null, '', $meta );
		}
		if ( isset( $result['structuredContent'] ) && is_array( $result['structuredContent'] ) ) {
			return $result['structuredContent'];
		}
		if ( isset( $result['content'][0]['text'] ) ) {
			$decoded = json_decode( (string) $result['content'][0]['text'], true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}
		throw new ApiError( 'ERR_UNEXPECTED_RESPONSE', 200 );
	}

	/**
	 * One JSON-RPC call to the MCP endpoint (works with an API key too).
	 *
	 * @param string $rpc_method JSON-RPC method.
	 * @param array  $params     Params.
	 * @param string $label      Label for the request log.
	 * @return array The JSON-RPC result.
	 * @throws ApiError On failure.
	 */
	public function mcp_call( $rpc_method, array $params = array(), $label = '' ) {
		static $id = 0;
		++$id;
		$payload  = array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'method'  => $rpc_method,
			'params'  => (object) $params,
		);
		$response = $this->send( 'POST', $this->base . '/mcp', wp_json_encode( $payload ), 'application/json, text/event-stream', array( 'MCP-Protocol-Version' => self::MCP_PROTOCOL ) );
		$raw      = $response['raw'];
		$status   = (int) wp_remote_retrieve_response_code( $raw );
		$this->track_rate_limit( $raw );
		$tool = isset( $params['name'] ) ? ' ' . $params['name'] : '';
		self::log( 'MCP', $rpc_method . $tool . ( $label ? ' (' . $label . ')' : '' ), $status, $response['ms'], (string) wp_remote_retrieve_header( $raw, 'x-request-id' ), 'mcp' );

		if ( 401 === $status && 'mcp' === $this->transport ) {
			throw new ApiError( 'ERR_OAUTH_EXPIRED', 401 );
		}
		if ( $status < 200 || $status >= 300 ) {
			throw $this->error_from( $raw, $status );
		}
		$text = (string) wp_remote_retrieve_body( $raw );
		// Streamable HTTP may answer as an SSE stream with one data: line.
		if ( 0 === strpos( ltrim( $text ), 'event:' ) || 0 === strpos( ltrim( $text ), 'data:' ) ) {
			if ( preg_match( '/^data:\s*(.+)$/m', $text, $m ) ) {
				$text = $m[1];
			}
		}
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			throw new ApiError( 'ERR_UNEXPECTED_RESPONSE', $status );
		}
		if ( isset( $data['error'] ) ) {
			$message = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : 'rpc_error';
			throw new ApiError( 'ERR_MCP_PROTOCOL', $status, $message );
		}
		return isset( $data['result'] ) && is_array( $data['result'] ) ? $data['result'] : array();
	}

	/**
	 * Calls an MCP-only tool such as ask_support, and returns its JSON or text.
	 *
	 * @param string $tool      Tool name.
	 * @param array  $arguments Arguments.
	 * @return array
	 * @throws ApiError On failure.
	 */
	public function tool( $tool, array $arguments ) {
		$result = $this->mcp_call( 'tools/call', array( 'name' => $tool, 'arguments' => (object) $arguments ) );
		$text   = isset( $result['content'][0]['text'] ) ? (string) $result['content'][0]['text'] : '';
		$json   = json_decode( $text, true );
		if ( ! empty( $result['isError'] ) ) {
			$code = is_array( $json ) && isset( $json['code'] ) ? $json['code'] : 'ERR_UNEXPECTED_RESPONSE';
			throw new ApiError( $code, 200, is_array( $json ) && isset( $json['error'] ) ? $json['error'] : $text );
		}
		if ( isset( $result['structuredContent'] ) && is_array( $result['structuredContent'] ) ) {
			return $result['structuredContent'];
		}
		return is_array( $json ) ? $json : array( 'text' => $text );
	}

	/**
	 * The MCP route of a REST operation.
	 *
	 * @param string $method Method.
	 * @param string $path   Concrete path, e.g. /answers/12.
	 * @return array|null { tool, args } with path values filled in.
	 */
	public static function route_for( $method, $path ) {
		if ( null === self::$routes ) {
			$file         = LLMPULSE_DIR . 'resources/mcp-routes.json';
			$json         = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			self::$routes = is_array( $json ) && isset( $json['routes'] ) ? $json['routes'] : array();
		}
		$best = null;
		foreach ( self::$routes as $key => $route ) {
			list( $route_method, $template ) = explode( ' ', $key, 2 );
			if ( $route_method !== $method ) {
				continue;
			}
			$names   = array();
			$pattern = preg_replace_callback(
				'/\\\{(\w+)\\\}/',
				static function ( $m ) use ( &$names ) {
					$names[] = $m[1];
					return '([^/]+)';
				},
				preg_quote( $template, '#' )
			);
			if ( ! preg_match( '#^' . $pattern . '$#', $path, $values ) ) {
				continue;
			}
			array_shift( $values );
			$args = array();
			foreach ( $names as $i => $name ) {
				$arg          = isset( $route['args'][ $name ] ) ? $route['args'][ $name ] : $name;
				$args[ $arg ] = rawurldecode( $values[ $i ] );
			}
			// Prefer the most literal template.
			if ( null === $best || count( $names ) < $best['params'] ) {
				$best = array(
					'tool'   => $route['tool'],
					'args'   => $args,
					'params' => count( $names ),
				);
			}
		}
		return $best;
	}

	/**
	 * Builds a sorted query string; arrays become comma lists.
	 *
	 * @param array $query Query.
	 * @return string
	 */
	public static function query_string( array $query ) {
		$clean = array();
		foreach ( $query as $key => $value ) {
			if ( null === $value || '' === $value || ( is_array( $value ) && empty( $value ) ) ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			}
			if ( is_array( $value ) ) {
				$value = implode( ',', $value );
			}
			$clean[ $key ] = (string) $value;
		}
		ksort( $clean );
		return $clean ? '?' . http_build_query( $clean, '', '&', PHP_QUERY_RFC3986 ) : '';
	}

	/**
	 * Performs the HTTP call.
	 *
	 * @param string      $method  Method.
	 * @param string      $url     URL.
	 * @param string|null $body    Body.
	 * @param string      $accept  Accept header.
	 * @param array       $headers Extra headers.
	 * @return array { raw, ms }
	 * @throws ApiError On transport failure.
	 */
	private function send( $method, $url, $body = null, $accept = 'application/json', array $headers = array() ) {
		$args = array(
			'method'      => $method,
			'timeout'     => (int) apply_filters( 'llmpulse_http_timeout', self::TIMEOUT ),
			'redirection' => 0,
			'headers'     => array_merge(
				array(
					'Authorization' => 'Bearer ' . $this->token,
					'Accept'        => $accept,
					'User-Agent'    => self::user_agent(),
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = $body;
		}
		$start    = microtime( true );
		$response = wp_remote_request( $url, $args );
		$ms       = (int) round( ( microtime( true ) - $start ) * 1000 );
		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			$code    = false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'timeout' ) ? 'ERR_TIMEOUT' : 'ERR_NETWORK';
			self::log( $method, (string) wp_parse_url( $url, PHP_URL_PATH ), 0, $ms, '', $this->transport, $code );
			throw new ApiError( $code, 0, $message );
		}
		return array(
			'raw' => $response,
			'ms'  => $ms,
		);
	}

	/**
	 * Builds the ApiError of a non-2xx answer.
	 *
	 * @param array $raw    Response.
	 * @param int   $status Status.
	 * @return ApiError
	 */
	private function error_from( $raw, $status ) {
		$payload = json_decode( (string) wp_remote_retrieve_body( $raw ), true );
		$code    = null;
		$message = '';
		$meta    = array();
		$request = '';
		if ( is_array( $payload ) ) {
			if ( isset( $payload['error'] ) && is_array( $payload['error'] ) ) {
				$code    = isset( $payload['error']['code'] ) ? (string) $payload['error']['code'] : null;
				$message = isset( $payload['error']['message'] ) ? (string) $payload['error']['message'] : '';
				$meta    = isset( $payload['error']['meta'] ) && is_array( $payload['error']['meta'] ) ? $payload['error']['meta'] : array();
			} elseif ( isset( $payload['error'] ) && is_string( $payload['error'] ) && 0 === strpos( $payload['error'], 'ERR_' ) ) {
				$code = $payload['error'];
			}
			$request = isset( $payload['request_id'] ) ? (string) $payload['request_id'] : '';
		}
		if ( ! $code ) {
			if ( 401 === $status ) {
				$code = 'ERR_INVALID_API_KEY';
			} elseif ( 404 === $status ) {
				$code = 'ERR_NOT_FOUND';
			} elseif ( 429 === $status ) {
				$code = 'ERR_RATE_LIMITED';
			} elseif ( $status >= 500 ) {
				$code = 'ERR_SERVER';
			} else {
				$code = 'ERR_UNEXPECTED_RESPONSE';
			}
		}
		return new ApiError( $code, $status, $message, self::parse_retry_after( wp_remote_retrieve_header( $raw, 'retry-after' ) ), $request, $meta );
	}

	/**
	 * Parses Retry-After (seconds or HTTP date).
	 *
	 * @param string $header Header value.
	 * @return int|null
	 */
	public static function parse_retry_after( $header ) {
		$header = trim( (string) $header );
		if ( '' === $header ) {
			return null;
		}
		if ( is_numeric( $header ) ) {
			return max( 0, (int) ceil( (float) $header ) );
		}
		$time = strtotime( $header );
		return false === $time ? null : max( 0, $time - time() );
	}

	/**
	 * Remembers the global rate-limit budget the API reports.
	 *
	 * @param array $raw Response.
	 */
	private function track_rate_limit( $raw ) {
		$limit = wp_remote_retrieve_header( $raw, 'x-ratelimit-limit' );
		if ( '' === $limit ) {
			return;
		}
		set_transient(
			self::RATE_TRANSIENT,
			array(
				'limit'     => (int) $limit,
				'remaining' => (int) wp_remote_retrieve_header( $raw, 'x-ratelimit-remaining' ),
				'reset'     => (int) wp_remote_retrieve_header( $raw, 'x-ratelimit-reset' ),
				'seen'      => time(),
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * The plugin's User-Agent.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return 'LLMPulse-WordPress/' . LLMPULSE_VERSION . ' (+https://llmpulse.ai; WordPress/' . get_bloginfo( 'version' ) . '; PHP/' . PHP_VERSION . ')';
	}

	/**
	 * Adds one line to the diagnostics log (never the key or bodies).
	 *
	 * @param string $method     Method.
	 * @param string $path       Path.
	 * @param int    $status     Status.
	 * @param int    $ms         Duration.
	 * @param string $request_id Request id.
	 * @param string $transport  Transport.
	 * @param string $error      Error code.
	 */
	private static function log( $method, $path, $status, $ms, $request_id, $transport, $error = '' ) {
		self::$pending_log[] = array(
			'time'       => time(),
			'method'     => $method,
			'path'       => $path,
			'status'     => $status,
			'ms'         => $ms,
			'request_id' => $request_id,
			'transport'  => $transport,
			'error'      => $error,
		);
		if ( ! self::$flush_hooked ) {
			self::$flush_hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush_log' ) );
		}
	}

	/**
	 * Writes the pending log lines once per PHP request.
	 */
	public static function flush_log() {
		if ( empty( self::$pending_log ) ) {
			return;
		}
		$log = get_transient( self::LOG_TRANSIENT );
		$log = is_array( $log ) ? $log : array();
		$log = array_slice( array_merge( array_reverse( self::$pending_log ), $log ), 0, self::MAX_LOG_ENTRIES );
		set_transient( self::LOG_TRANSIENT, $log, DAY_IN_SECONDS );
		self::$pending_log = array();
	}

	/**
	 * Recent requests, newest first.
	 *
	 * @return array
	 */
	public static function recent_requests() {
		self::flush_log();
		$log = get_transient( self::LOG_TRANSIENT );
		return is_array( $log ) ? $log : array();
	}
}
