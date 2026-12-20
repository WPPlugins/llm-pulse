<?php
/**
 * Server-side log of AI crawler requests (GPTBot, ClaudeBot, PerplexityBot...).
 * Stores the bot, the path, the post and the status code: never an IP address
 * or anything about a person.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Tracking;

use LLMPulse\Install\Installer;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * AI crawler logging.
 */
final class BotTracker {

	/**
	 * Crawler matched for this request.
	 *
	 * @var array|null
	 */
	private static $bot = null;

	/**
	 * Hooks.
	 */
	public static function register() {
		if ( ! Settings::get( 'bot_tracking', true ) ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'detect' ), 0 );
	}

	/**
	 * Detects a crawler and logs the request when it ends.
	 */
	public static function detect() {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$bot = Bots::match_crawler( $ua );
		if ( ! $bot ) {
			return;
		}
		$bot['user_agent'] = substr( $ua, 0, 255 );
		self::$bot         = $bot;
		add_action( 'shutdown', array( __CLASS__, 'log' ), 0 );
	}

	/**
	 * Writes the hit (on shutdown, when the status and the post are known).
	 */
	public static function log() {
		if ( ! self::$bot ) {
			return;
		}
		$path = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw.
		$path = substr( (string) $path, 0, 500 );
		$post = 0;
		if ( function_exists( 'is_singular' ) && did_action( 'wp' ) && is_singular() ) {
			$post = (int) get_queried_object_id();
		}
		$status = (int) http_response_code();
		self::insert(
			array(
				'hit_at'     => gmdate( 'Y-m-d H:i:s' ),
				'bot'        => self::$bot['slug'],
				'company'    => self::$bot['company'],
				'category'   => self::$bot['category'],
				'path'       => $path,
				'post_id'    => $post,
				'status'     => $status ? $status : 200,
				'user_agent' => self::$bot['user_agent'],
			)
		);
		self::$bot = null;
	}

	/**
	 * Inserts one row.
	 *
	 * @param array $row Row.
	 */
	public static function insert( array $row ) {
		global $wpdb;
		$tables = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table write.
		$wpdb->insert( $tables['bot_hits'], $row, array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' ) );
	}

	/**
	 * Deletes hits and referrals older than the retention.
	 */
	public static function prune() {
		global $wpdb;
		$days   = max( 7, (int) Settings::get( 'tracking_retention', 90 ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$t      = Installer::tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE hit_at < %s', $t['bot_hits'], $cutoff ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE visit_at < %s AND order_id = 0', $t['referrals'], $cutoff ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE received_at < %s', $t['events'], gmdate( 'Y-m-d H:i:s', time() - 180 * DAY_IN_SECONDS ) ) );
		// phpcs:enable
	}

	/**
	 * Aggregates for the Traffic page.
	 *
	 * @param int $days Window.
	 * @return array { total, by_bot, by_company, by_day, top_paths, by_category }
	 */
	public static function stats( $days = 30 ) {
		global $wpdb;
		$t     = Installer::tables();
		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table reads.
		$by_bot    = $wpdb->get_results( $wpdb->prepare( 'SELECT bot, company, category, COUNT(*) AS hits, MAX(hit_at) AS last_seen FROM %i WHERE hit_at >= %s GROUP BY bot, company, category ORDER BY hits DESC', $t['bot_hits'], $since ), ARRAY_A );
		$by_day    = $wpdb->get_results( $wpdb->prepare( 'SELECT DATE(hit_at) AS day, company, COUNT(*) AS hits FROM %i WHERE hit_at >= %s GROUP BY DATE(hit_at), company ORDER BY day', $t['bot_hits'], $since ), ARRAY_A );
		$top_paths = $wpdb->get_results( $wpdb->prepare( 'SELECT path, post_id, COUNT(*) AS hits, COUNT(DISTINCT bot) AS bots, MAX(status) AS status FROM %i WHERE hit_at >= %s GROUP BY path, post_id ORDER BY hits DESC LIMIT 25', $t['bot_hits'], $since ), ARRAY_A );
		$errors    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE hit_at >= %s AND status >= 400', $t['bot_hits'], $since ) );
		// phpcs:enable
		$total = 0;
		foreach ( $by_bot as $row ) {
			$total += (int) $row['hits'];
		}
		return array(
			'total'     => $total,
			'errors'    => $errors,
			'by_bot'    => $by_bot,
			'by_day'    => $by_day,
			'top_paths' => $top_paths,
		);
	}

	/**
	 * Crawler hits on one post.
	 *
	 * @param int $post_id Post.
	 * @param int $days    Window.
	 * @return array
	 */
	public static function for_post( $post_id, $days = 30 ) {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table read.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT bot, COUNT(*) AS hits, MAX(hit_at) AS last_seen FROM %i WHERE post_id = %d AND hit_at >= %s GROUP BY bot ORDER BY hits DESC', $t['bot_hits'], (int) $post_id, gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS ) ), ARRAY_A );
	}
}
