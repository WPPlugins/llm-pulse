<?php
/**
 * Site Health tests and debug information.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Integrations;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Api\Client;
use LLMPulse\Cron\Scheduler;
use LLMPulse\Seo\LlmsTxt;
use LLMPulse\Seo\Robots;
use LLMPulse\Support\Errors;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Site Health integration.
 */
final class SiteHealth {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_filter( 'site_status_tests', array( __CLASS__, 'tests' ) );
		add_filter( 'debug_information', array( __CLASS__, 'debug' ) );
	}

	/**
	 * Registers tests.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public static function tests( $tests ) {
		$tests['direct']['llmpulse_connection'] = array(
			'label' => __( 'LLM Pulse connection', 'llm-pulse' ),
			'test'  => array( __CLASS__, 'test_connection' ),
		);
		$tests['direct']['llmpulse_ai_crawlers'] = array(
			'label' => __( 'AI crawlers can read the site', 'llm-pulse' ),
			'test'  => array( __CLASS__, 'test_crawlers' ),
		);
		$tests['direct']['llmpulse_llms_txt'] = array(
			'label' => __( 'llms.txt', 'llm-pulse' ),
			'test'  => array( __CLASS__, 'test_llms_txt' ),
		);
		$tests['direct']['llmpulse_cron'] = array(
			'label' => __( 'LLM Pulse background jobs', 'llm-pulse' ),
			'test'  => array( __CLASS__, 'test_cron' ),
		);
		return $tests;
	}

	/**
	 * Result skeleton.
	 *
	 * @param string $test        Test id.
	 * @param string $status      good|recommended|critical.
	 * @param string $label       Label.
	 * @param string $description Description.
	 * @param string $actions     Actions HTML.
	 * @return array
	 */
	private static function result( $test, $status, $label, $description, $actions = '' ) {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => 'LLM Pulse',
				'color' => 'good' === $status ? 'blue' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => $actions,
			'test'        => $test,
		);
	}

	/**
	 * Key valid, project reachable.
	 *
	 * @return array
	 */
	public static function test_connection() {
		$link = '<a href="' . esc_url( admin_url( 'admin.php?page=llmpulse-setup' ) ) . '">' . esc_html__( 'Connect LLM Pulse', 'llm-pulse' ) . '</a>';
		if ( ! Settings::is_connected() ) {
			return self::result( 'llmpulse_connection', 'recommended', __( 'LLM Pulse is not connected', 'llm-pulse' ), __( 'Connect LLM Pulse to track how AI assistants mention your brand.', 'llm-pulse' ), $link );
		}
		try {
			Api::fresh( '/ping', array( 'project_id' => Api::pid() ) );
		} catch ( ApiError $e ) {
			return self::result( 'llmpulse_connection', 'critical', __( 'LLM Pulse cannot reach your project', 'llm-pulse' ), Errors::describe( $e )['message'], $link );
		}
		return self::result( 'llmpulse_connection', 'good', __( 'LLM Pulse is connected', 'llm-pulse' ), __( 'The connection to LLM Pulse works and the project is reachable.', 'llm-pulse' ) );
	}

	/**
	 * AI crawlers not blocked by the site.
	 *
	 * @return array
	 */
	public static function test_crawlers() {
		if ( ! get_option( 'blog_public' ) ) {
			return self::result( 'llmpulse_ai_crawlers', 'critical', __( 'Search engines and AI crawlers are discouraged', 'llm-pulse' ), __( 'Settings > Reading asks crawlers not to index the site, so AI assistants cannot learn from it or cite it.', 'llm-pulse' ), '<a href="' . esc_url( admin_url( 'options-reading.php' ) ) . '">' . esc_html__( 'Reading settings', 'llm-pulse' ) . '</a>' );
		}
		$blocked = Robots::blocked();
		if ( $blocked ) {
			/* translators: %s: list of bots. */
			return self::result( 'llmpulse_ai_crawlers', 'recommended', __( 'Some AI crawlers are blocked', 'llm-pulse' ), sprintf( __( 'robots.txt blocks: %s. Blocked assistants cannot cite your pages.', 'llm-pulse' ), implode( ', ', $blocked ) ), '<a href="' . esc_url( admin_url( 'admin.php?page=llmpulse-seo&tab=robots' ) ) . '">' . esc_html__( 'AI crawler rules', 'llm-pulse' ) . '</a>' );
		}
		return self::result( 'llmpulse_ai_crawlers', 'good', __( 'AI crawlers can read the site', 'llm-pulse' ), __( 'No AI crawler is blocked by the rules LLM Pulse manages.', 'llm-pulse' ) );
	}

	/**
	 * llms.txt served.
	 *
	 * @return array
	 */
	public static function test_llms_txt() {
		$link = '<a href="' . esc_url( admin_url( 'admin.php?page=llmpulse-seo&tab=llms' ) ) . '">' . esc_html__( 'llms.txt settings', 'llm-pulse' ) . '</a>';
		if ( LlmsTxt::physical_file_exists() ) {
			return self::result( 'llmpulse_llms_txt', 'recommended', __( 'A static llms.txt file overrides LLM Pulse', 'llm-pulse' ), __( 'A llms.txt file exists in the WordPress folder, so the web server serves it instead of the one managed by LLM Pulse.', 'llm-pulse' ), $link );
		}
		if ( 'off' === Settings::get( 'llms_txt_mode', 'off' ) ) {
			return self::result( 'llmpulse_llms_txt', 'recommended', __( 'The site has no llms.txt', 'llm-pulse' ), __( 'An llms.txt file gives AI assistants a clean map of your most important pages.', 'llm-pulse' ), $link );
		}
		return self::result( 'llmpulse_llms_txt', 'good', __( 'llms.txt is served', 'llm-pulse' ), __( 'AI assistants can read /llms.txt and /llms-full.txt.', 'llm-pulse' ) );
	}

	/**
	 * Cron scheduled.
	 *
	 * @return array
	 */
	public static function test_cron() {
		foreach ( Scheduler::status() as $hook => $next ) {
			if ( ! $next ) {
				/* translators: %s: cron hook. */
				return self::result( 'llmpulse_cron', 'recommended', __( 'LLM Pulse background jobs are not scheduled', 'llm-pulse' ), sprintf( __( 'The job %s is missing. Deactivate and activate the plugin to schedule it again.', 'llm-pulse' ), $hook ) );
			}
		}
		return self::result( 'llmpulse_cron', 'good', __( 'LLM Pulse background jobs are scheduled', 'llm-pulse' ), __( 'Citation sync, llms.txt sync, crawler log forwarding and alerts run on schedule.', 'llm-pulse' ) );
	}

	/**
	 * Debug information (never the key).
	 *
	 * @param array $info Info.
	 * @return array
	 */
	public static function debug( $info ) {
		$rate   = get_transient( Client::RATE_TRANSIENT );
		$fields = array(
			'connected'  => array(
				'label' => __( 'Connected', 'llm-pulse' ),
				'value' => Settings::is_connected() ? __( 'Yes', 'llm-pulse' ) : __( 'No', 'llm-pulse' ),
			),
			'auth_mode'  => array(
				'label' => __( 'Connection method', 'llm-pulse' ),
				'value' => Settings::get( 'auth_mode' ),
			),
			'project'    => array(
				'label' => __( 'Project', 'llm-pulse' ),
				'value' => Settings::project_id() . ' ' . Settings::get( 'project_name' ),
			),
			'api_base'   => array(
				'label' => __( 'API base URL', 'llm-pulse' ),
				'value' => Settings::api_base(),
			),
			'key_source' => array(
				'label' => __( 'API key source', 'llm-pulse' ),
				'value' => Settings::key_from_constant() ? 'wp-config.php' : 'database (encrypted)',
				'private' => true,
			),
			'rate'       => array(
				'label' => __( 'Rate limit remaining', 'llm-pulse' ),
				'value' => is_array( $rate ) ? $rate['remaining'] . ' / ' . $rate['limit'] : '–',
			),
			'llms_txt'   => array(
				'label' => __( 'llms.txt mode', 'llm-pulse' ),
				'value' => Settings::get( 'llms_txt_mode' ) . ' (' . LlmsTxt::source() . ')',
			),
			'tracking'   => array(
				'label' => __( 'AI crawler and referral tracking', 'llm-pulse' ),
				'value' => ( Settings::get( 'bot_tracking' ) ? 'bots ' : '' ) . ( Settings::get( 'referral_tracking' ) ? 'referrals' : '' ),
			),
			'version'    => array(
				'label' => __( 'Plugin version', 'llm-pulse' ),
				'value' => LLMPULSE_VERSION,
			),
		);
		$info['llm-pulse'] = array(
			'label'  => 'LLM Pulse',
			'fields' => $fields,
		);
		return $info;
	}
}
