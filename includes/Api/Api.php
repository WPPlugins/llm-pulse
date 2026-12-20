<?php
/**
 * Project-bound facade over the client with a read-through cache.
 *
 * Reads are cached in transients keyed by cache generation, transport,
 * project, path and sorted query; any successful write bumps the generation,
 * so every cached read is refetched after a change. Errors that will not fix
 * themselves soon (plan, not connected) are cached briefly too, so a page with
 * many widgets does not hammer the API with the same refusal.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Api;

use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- ApiError messages are never output: Errors::render() shows translated text for each error code.

/**
 * Static facade used by every surface of the plugin.
 */
final class Api {

	const GEN_OPTION      = 'llmpulse_cache_gen';
	const REFRESH_COOLDOWN = 60;

	/**
	 * Client override (tests, setup wizard with a key not yet saved).
	 *
	 * @var Client|null
	 */
	private static $client = null;

	/**
	 * Reads that need no project_id.
	 *
	 * @var string[]
	 */
	private static $unscoped = array( '/ping', '/account', '/dimensions/projects', '/team_members', '/team_invitations', '/api_keys', '/webhooks', '/studies', '/store_connection' );

	/**
	 * Sets (or clears) the client to use.
	 *
	 * @param Client|null $client Client.
	 */
	public static function use_client( $client ) {
		self::$client = $client;
	}

	/**
	 * The client in use.
	 *
	 * @return Client
	 * @throws ApiError When not connected.
	 */
	public static function client() {
		if ( self::$client ) {
			return self::$client;
		}
		if ( Settings::key_unreadable() ) {
			throw new ApiError( 'ERR_KEY_UNREADABLE', 0 );
		}
		$client = Client::from_settings();
		if ( ! $client ) {
			throw new ApiError( 'ERR_NOT_CONFIGURED', 0 );
		}
		return $client;
	}

	/**
	 * Connected project id.
	 *
	 * @return int
	 */
	public static function pid() {
		return Settings::project_id();
	}

	/**
	 * Whether the connection uses the MCP (OAuth) transport.
	 *
	 * @return bool
	 */
	public static function is_mcp() {
		return 'oauth' === Settings::get( 'auth_mode' );
	}

	/**
	 * Cached GET.
	 *
	 * @param string   $path  Path.
	 * @param array    $query Query (project_id added unless the path is unscoped or project_id is false).
	 * @param int|null $ttl   Seconds; null picks by path.
	 * @return array
	 * @throws ApiError On failure.
	 */
	public static function get( $path, array $query = array(), $ttl = null ) {
		$query = self::scope( $path, $query );
		if ( in_array( $path, array( '/metrics/summary', '/metrics/timeseries' ), true ) && ! empty( $query['metrics'] ) && false === strpos( ',' . $query['metrics'] . ',', ',responses,' ) ) {
			// Charts need to know which periods had a tracking run (Metrics::without_empty_periods()).
			$query['metrics'] .= ',responses';
		}
		$ttl   = null === $ttl ? self::ttl_for( $path ) : (int) $ttl;
		if ( $ttl <= 0 ) {
			return self::client()->get( $path, $query );
		}
		$key    = self::cache_key( 'GET', $path, $query );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			if ( isset( $cached['__llmpulse_error'] ) ) {
				$e = $cached['__llmpulse_error'];
				throw new ApiError( $e['code'], $e['status'], '', null, $e['request_id'], $e['meta'] );
			}
			return $cached;
		}
		try {
			$data = self::client()->get( $path, $query );
		} catch ( ApiError $e ) {
			if ( self::is_sticky( $e ) ) {
				set_transient(
					$key,
					array(
						'__llmpulse_error' => array(
							'code'       => $e->error_code,
							'status'     => $e->status,
							'request_id' => $e->request_id,
							'meta'       => $e->meta,
						),
					),
					5 * MINUTE_IN_SECONDS
				);
			}
			throw $e;
		}
		set_transient( $key, $data, $ttl );
		return $data;
	}

	/**
	 * Uncached GET.
	 *
	 * @param string $path  Path.
	 * @param array  $query Query.
	 * @return array
	 */
	public static function fresh( $path, array $query = array() ) {
		return self::get( $path, $query, 0 );
	}

	/**
	 * Cached GET that returns null instead of throwing.
	 *
	 * @param string   $path  Path.
	 * @param array    $query Query.
	 * @param int|null $ttl   TTL.
	 * @param ApiError $error Receives the error.
	 * @return array|null
	 */
	public static function try_get( $path, array $query = array(), $ttl = null, &$error = null ) {
		try {
			return self::get( $path, $query, $ttl );
		} catch ( ApiError $e ) {
			$error = $e;
			return null;
		}
	}

	/**
	 * POST (write).
	 *
	 * @param string $path  Path.
	 * @param array  $body  Body.
	 * @param array  $query Query.
	 * @return array
	 */
	public static function post( $path, array $body = array(), array $query = array() ) {
		$result = self::client()->post( $path, $body, $query );
		self::bump();
		return $result;
	}

	/**
	 * PATCH (write).
	 *
	 * @param string $path Path.
	 * @param array  $body Body.
	 * @return array
	 */
	public static function patch( $path, array $body = array() ) {
		$result = self::client()->patch( $path, $body );
		self::bump();
		return $result;
	}

	/**
	 * PUT (write).
	 *
	 * @param string $path Path.
	 * @param array  $body Body.
	 * @return array
	 */
	public static function put( $path, array $body = array() ) {
		$result = self::client()->put( $path, $body );
		self::bump();
		return $result;
	}

	/**
	 * DELETE (write).
	 *
	 * @param string $path  Path.
	 * @param array  $query Query.
	 * @return array
	 */
	public static function delete( $path, array $query = array() ) {
		$result = self::client()->delete( $path, $query );
		self::bump();
		return $result;
	}

	/**
	 * POST that is a read (web analytics query, MCP tools).
	 *
	 * @param string $path Path.
	 * @param array  $body Body.
	 * @return array
	 */
	public static function post_read( $path, array $body = array() ) {
		return self::client()->post( $path, $body );
	}

	/**
	 * Adds project_id to reads that need it.
	 *
	 * @param string $path  Path.
	 * @param array  $query Query.
	 * @return array
	 */
	private static function scope( $path, array $query ) {
		if ( array_key_exists( 'project_id', $query ) ) {
			if ( false === $query['project_id'] ) {
				unset( $query['project_id'] );
			}
			return $query;
		}
		foreach ( self::$unscoped as $prefix ) {
			if ( $path === $prefix || 0 === strpos( $path, '/dimensions/projects/' ) || 0 === strpos( $path, '/studies/' ) ) {
				return $query;
			}
		}
		$query['project_id'] = self::pid();
		return $query;
	}

	/**
	 * Default TTL per path.
	 *
	 * @param string $path Path.
	 * @return int
	 */
	public static function ttl_for( $path ) {
		$short = array( '/intelligence_tasks', '/technical_geo_reports', '/geo_audits', '/recommendations', '/prompt_generations', '/reputation/reports', '/project_drafts' );
		foreach ( $short as $prefix ) {
			if ( 0 === strpos( $path, $prefix ) ) {
				return 30;
			}
		}
		$medium = array( '/account', '/dimensions/projects', '/webhooks', '/team_', '/api_keys', '/annotations', '/suggested_prompts', '/geo_alerts', '/cms/', '/url_lists' );
		foreach ( $medium as $prefix ) {
			if ( 0 === strpos( $path, $prefix ) ) {
				return 5 * MINUTE_IN_SECONDS;
			}
		}
		$drill = array( '/answers', '/citation_intelligence/urls', '/web_analytics' );
		foreach ( $drill as $prefix ) {
			if ( 0 === strpos( $path, $prefix ) ) {
				return 10 * MINUTE_IN_SECONDS;
			}
		}
		return max( 60, (int) Settings::get( 'cache_ttl', 6 * HOUR_IN_SECONDS ) );
	}

	/**
	 * Errors worth caching for a few minutes.
	 *
	 * @param ApiError $e Error.
	 * @return bool
	 */
	private static function is_sticky( ApiError $e ) {
		return $e->is_not_connected() || in_array( $e->error_code, array( 'ERR_PLAN_REQUIRED', 'ERR_INTEGRATION_UNAVAILABLE', 'ERR_INSUFFICIENT_PERMISSION' ), true );
	}

	/**
	 * Transient key.
	 *
	 * @param string $method Method.
	 * @param string $path   Path.
	 * @param array  $query  Query.
	 * @return string
	 */
	private static function cache_key( $method, $path, array $query ) {
		ksort( $query );
		$transport = self::is_mcp() ? 'mcp' : 'rest';
		return 'llmpulse_c_' . md5( self::generation() . '|' . $transport . '|' . Settings::api_base() . '|' . $method . '|' . $path . '|' . wp_json_encode( $query ) );
	}

	/**
	 * Current cache generation.
	 *
	 * @return int
	 */
	public static function generation() {
		return (int) get_option( self::GEN_OPTION, 1 );
	}

	/**
	 * Invalidates every cached read.
	 */
	public static function bump() {
		update_option( self::GEN_OPTION, self::generation() + 1, true );
	}

	/**
	 * "Refresh data": bumps at most once a minute.
	 *
	 * @return bool Whether caches were cleared now.
	 */
	public static function refresh() {
		$last = (int) get_option( 'llmpulse_last_refresh', 0 );
		if ( time() - $last < self::REFRESH_COOLDOWN ) {
			return false;
		}
		update_option( 'llmpulse_last_refresh', time(), false );
		self::bump();
		return true;
	}

	/**
	 * Deletes every cached transient of the plugin (uninstall, tests).
	 */
	public static function purge() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk transient cleanup.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_llmpulse_c_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_llmpulse_c_' ) . '%'
			)
		);
		self::bump();
	}

	/**
	 * Whether a GEO Writer task has its result to show and use. LLM Pulse
	 * sends result_data only for a completed task: one the team moved to
	 * "review" or "in_progress" comes without it.
	 *
	 * @param mixed $task Task data.
	 * @return bool
	 */
	public static function task_ready( $task ) {
		return is_array( $task ) && ! empty( $task['result_data'] ) && isset( $task['status'] ) && 'completed' === $task['status'];
	}

	/**
	 * Reference of a GEO Writer task for URLs and storage: the numeric id,
	 * which both the REST API and the MCP tools accept (MCP tools take only
	 * the numeric one), else the public id.
	 *
	 * @param mixed $task Task data.
	 * @return string
	 */
	public static function task_ref( $task ) {
		if ( ! is_array( $task ) ) {
			return '';
		}
		if ( isset( $task['id'] ) && is_scalar( $task['id'] ) && '' !== (string) $task['id'] ) {
			return (string) $task['id'];
		}
		return isset( $task['public_id'] ) && is_scalar( $task['public_id'] ) ? (string) $task['public_id'] : '';
	}
}
