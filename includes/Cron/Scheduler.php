<?php
/**
 * Background jobs: citation sync, llms.txt sync, crawler log forwarding,
 * GEO alert checks, pruning and the weekly digest.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Cron;

use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron schedules.
 */
final class Scheduler {

	const FIVE_MIN = 'llmpulse_five_minutes';

	/**
	 * Event => recurrence.
	 *
	 * @return array
	 */
	public static function events() {
		return array(
			'llmpulse_cron_drain'  => self::FIVE_MIN,
			'llmpulse_cron_hourly' => 'hourly',
			'llmpulse_cron_daily'  => 'daily',
			'llmpulse_cron_weekly' => 'weekly',
		);
	}

	/**
	 * Hooks.
	 */
	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval -- 5 minutes is intentional for log forwarding.
		add_action( 'llmpulse_cron_drain', array( '\LLMPulse\Tracking\Drain', 'flush' ) );
		add_action( 'llmpulse_cron_hourly', array( '\LLMPulse\Notifications\Alerts', 'check_geo_alerts' ) );
		add_action( 'llmpulse_cron_daily', array( '\LLMPulse\Content\CitationSync', 'run' ) );
		add_action( 'llmpulse_cron_daily', array( '\LLMPulse\Seo\LlmsTxt', 'sync' ) );
		add_action( 'llmpulse_cron_daily', array( '\LLMPulse\Tracking\BotTracker', 'prune' ) );
		add_action( 'llmpulse_cron_daily', array( '\LLMPulse\Seo\Toolkit\Toolkit', 'daily' ) );
		add_action( 'llmpulse_cron_weekly', array( '\LLMPulse\Notifications\Digest', 'send' ) );
		add_action( 'llmpulse_citation_sync', array( '\LLMPulse\Content\CitationSync', 'run' ) );
	}

	/**
	 * Adds the 5-minute schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		$schedules[ self::FIVE_MIN ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (LLM Pulse)', 'llm-pulse' ),
		);
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Once weekly', 'llm-pulse' ),
			);
		}
		return $schedules;
	}

	/**
	 * Schedules every recurring event that is missing.
	 */
	public static function schedule() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval -- see register().
		foreach ( self::events() as $hook => $recurrence ) {
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + wp_rand( 60, 600 ), $recurrence, $hook );
			}
		}
	}

	/**
	 * Removes every event.
	 */
	public static function unschedule() {
		foreach ( array_merge( array_keys( self::events() ), array( 'llmpulse_citation_sync' ) ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Runs the citation sync soon (after connecting, on tracking_run.completed).
	 */
	public static function queue_citation_sync() {
		if ( ! wp_next_scheduled( 'llmpulse_citation_sync' ) && Settings::get( 'citation_sync', true ) ) {
			wp_schedule_single_event( time() + 5, 'llmpulse_citation_sync' );
		}
	}

	/**
	 * Next run of each event, for diagnostics.
	 *
	 * @return array hook => timestamp|false
	 */
	public static function status() {
		$out = array();
		foreach ( array_keys( self::events() ) as $hook ) {
			$out[ $hook ] = wp_next_scheduled( $hook );
		}
		return $out;
	}
}
