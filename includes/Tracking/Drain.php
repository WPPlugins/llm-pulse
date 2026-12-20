<?php
/**
 * Forwards logged AI crawler hits to an LLM Pulse Agent Analytics log drain
 * (newline-delimited JSON, the generic access-log fields the drains read:
 * timestamp, user_agent, path, host, status, bytes), so the site's crawler
 * traffic shows up in LLM Pulse next to its CDN logs.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Tracking;

use LLMPulse\Install\Installer;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Log drain forwarder.
 */
final class Drain {

	const BATCH = 500;

	/**
	 * Whether a drain URL is configured.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return '' !== self::url();
	}

	/**
	 * The ingest URL.
	 *
	 * @return string
	 */
	public static function url() {
		return (string) Settings::get( 'drain_url', '' );
	}

	/**
	 * Validates a drain URL: https, or http on localhost for development.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function valid_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' === $parts['scheme'] ) {
			return true;
		}
		return 'http' === $parts['scheme'] && in_array( $parts['host'], array( 'localhost', '127.0.0.1' ), true );
	}

	/**
	 * Sends pending hits (cron, every 5 minutes).
	 *
	 * @return array { sent, status }
	 */
	public static function flush() {
		if ( ! self::enabled() ) {
			return array(
				'sent'   => 0,
				'status' => 0,
			);
		}
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, hit_at, path, status, user_agent FROM %i WHERE forwarded = 0 ORDER BY id ASC LIMIT %d', $t['bot_hits'], self::BATCH ), ARRAY_A );
		if ( ! $rows ) {
			return array(
				'sent'   => 0,
				'status' => 0,
			);
		}
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST ) . ( wp_parse_url( home_url(), PHP_URL_PORT ) ? ':' . wp_parse_url( home_url(), PHP_URL_PORT ) : '' );
		$lines = array();
		$ids   = array();
		foreach ( $rows as $row ) {
			$ids[]   = (int) $row['id'];
			$lines[] = wp_json_encode(
				array(
					'timestamp'  => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $row['hit_at'] . ' UTC' ) ),
					'user_agent' => $row['user_agent'],
					'path'       => $row['path'],
					'host'       => $host,
					'status'     => (int) $row['status'],
					'bytes'      => 0,
				)
			);
		}
		$body     = implode( "\n", $lines ) . "\n";
		$headers  = array(
			'Content-Type' => 'application/x-ndjson',
			'User-Agent'   => \LLMPulse\Api\Client::user_agent(),
		);
		if ( function_exists( 'gzencode' ) ) {
			$body                        = gzencode( $body );
			$headers['Content-Encoding'] = 'gzip';
		}
		// Plain http on localhost is a development drain (valid_url()); anything
		// else must not reach private networks (no SSRF from a site admin's URL).
		$dev      = 'http' === wp_parse_url( self::url(), PHP_URL_SCHEME ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
		$response = wp_remote_post(
			self::url(),
			array(
				'timeout'            => 15,
				'headers'            => $headers,
				'body'               => $body,
				'reject_unsafe_urls' => ! $dev,
			)
		);
		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		update_option(
			'llmpulse_drain_last',
			array(
				'time'   => time(),
				'status' => $status,
				'count'  => count( $ids ),
				'error'  => is_wp_error( $response ) ? $response->get_error_message() : '',
			),
			false
		);
		if ( $status >= 200 && $status < 300 ) {
			$ids          = array_values( array_map( 'intval', $ids ) );
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table write.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET forwarded = 1 WHERE id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- dynamic IN () placeholders built from array count.
					array_merge( array( $t['bot_hits'] ), $ids )
				)
			);
			return array(
				'sent'   => count( $ids ),
				'status' => $status,
			);
		}
		return array(
			'sent'   => 0,
			'status' => $status,
		);
	}

	/**
	 * Last delivery result.
	 *
	 * @return array
	 */
	public static function last() {
		$last = get_option( 'llmpulse_drain_last', array() );
		return is_array( $last ) ? $last : array();
	}
}
