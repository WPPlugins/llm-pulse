<?php
/**
 * Activation, deactivation, database tables and upgrades.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Install;

use LLMPulse\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Lifecycle of the plugin's own storage.
 */
final class Installer {

	const DB_VERSION        = '4';
	const DB_VERSION_OPTION = 'llmpulse_db_version';

	/**
	 * Activation hook (network-wide aware).
	 *
	 * @param bool $network_wide Network activation.
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 500 ) ) as $site_id ) {
				switch_to_blog( $site_id );
				self::install_site();
				restore_current_blog();
			}
			return;
		}
		self::install_site();
	}

	/**
	 * Installs storage, capabilities, schedules and rewrites for the current site.
	 */
	public static function install_site() {
		self::create_tables();
		Capabilities::grant();
		\LLMPulse\Cron\Scheduler::schedule();
		\LLMPulse\Seo\LlmsTxt::add_rewrite_rules();
		flush_rewrite_rules( false );
		if ( ! get_option( 'llmpulse_installed_at' ) ) {
			add_option( 'llmpulse_installed_at', time(), '', false );
			set_transient( 'llmpulse_activation_redirect', 1, 60 );
		}
	}

	/**
	 * Deactivation hook (network-wide aware): stop schedules, keep data.
	 *
	 * @param bool $network_wide Network deactivation.
	 */
	public static function deactivate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( $site_id );
				self::deactivate_site();
				// Rebuilt by the site itself on its next request, without the plugin's rules.
				delete_option( 'rewrite_rules' );
				restore_current_blog();
			}
			return;
		}
		self::deactivate_site();
		flush_rewrite_rules( false );
	}

	/**
	 * Removes the current site's scheduled events.
	 */
	private static function deactivate_site() {
		\LLMPulse\Cron\Scheduler::unschedule();
		foreach ( array( 'llmpulse_create_annotation', 'llmpulse_indexnow_flush' ) as $hook ) {
			wp_unschedule_hook( $hook ); // One-off jobs queued before deactivation.
		}
	}

	/**
	 * Runs table upgrades when the schema version changed.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::create_tables();
			Capabilities::grant();
			\LLMPulse\Cron\Scheduler::schedule();
		}
	}

	/**
	 * Table names.
	 *
	 * @return array
	 */
	public static function tables() {
		global $wpdb;
		return array(
			'bot_hits'  => $wpdb->prefix . 'llmpulse_bot_hits',
			'referrals' => $wpdb->prefix . 'llmpulse_referrals',
			'events'    => $wpdb->prefix . 'llmpulse_events',
			'redirects' => $wpdb->prefix . 'llmpulse_redirects',
			'not_found' => $wpdb->prefix . 'llmpulse_404s',
		);
	}

	/**
	 * Creates or upgrades the tables with dbDelta.
	 */
	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$t       = self::tables();

		// AI crawler hits seen by this site (no IP, no personal data).
		dbDelta(
			"CREATE TABLE {$t['bot_hits']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			hit_at datetime NOT NULL,
			bot varchar(40) NOT NULL,
			company varchar(40) NOT NULL DEFAULT '',
			category varchar(30) NOT NULL DEFAULT '',
			path varchar(500) NOT NULL DEFAULT '',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status smallint(5) unsigned NOT NULL DEFAULT 200,
			user_agent varchar(255) NOT NULL DEFAULT '',
			forwarded tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY hit_at (hit_at),
			KEY bot (bot),
			KEY forwarded (forwarded)
		) $charset;"
		);

		// Visits referred by AI assistants (no IP, no personal data).
		dbDelta(
			"CREATE TABLE {$t['referrals']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			visit_at datetime NOT NULL,
			source varchar(40) NOT NULL,
			referrer_host varchar(120) NOT NULL DEFAULT '',
			landing varchar(500) NOT NULL DEFAULT '',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			revenue decimal(14,2) NOT NULL DEFAULT 0,
			currency varchar(3) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY visit_at (visit_at),
			KEY source (source),
			KEY order_id (order_id)
		) $charset;"
		);

		// Webhook deliveries received from LLM Pulse (activity feed).
		dbDelta(
			"CREATE TABLE {$t['events']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			received_at datetime NOT NULL,
			event_type varchar(60) NOT NULL,
			delivery_id varchar(80) NOT NULL DEFAULT '',
			project_id bigint(20) unsigned NOT NULL DEFAULT 0,
			summary varchar(255) NOT NULL DEFAULT '',
			payload longtext NOT NULL,
			is_read tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY delivery_id (delivery_id),
			KEY event_type (event_type),
			KEY received_at (received_at)
		) $charset;"
		);

		// Redirects of the SEO toolkit (only used when that feature is on).
		dbDelta(
			"CREATE TABLE {$t['redirects']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source varchar(255) NOT NULL,
			match_type varchar(10) NOT NULL DEFAULT 'exact',
			target varchar(500) NOT NULL DEFAULT '',
			code smallint(5) unsigned NOT NULL DEFAULT 301,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			last_hit datetime NULL DEFAULT NULL,
			origin varchar(20) NOT NULL DEFAULT 'manual',
			note varchar(190) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY source (source(191)),
			KEY match_type (match_type)
		) $charset;"
		);

		// Pages not found (path only: no IP, no personal data).
		dbDelta(
			"CREATE TABLE {$t['not_found']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			path_hash char(40) NOT NULL,
			path varchar(500) NOT NULL,
			hits bigint(20) unsigned NOT NULL DEFAULT 1,
			bot_hits bigint(20) unsigned NOT NULL DEFAULT 0,
			last_bot varchar(40) NOT NULL DEFAULT '',
			referrer_host varchar(120) NOT NULL DEFAULT '',
			first_seen datetime NOT NULL,
			last_seen datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY path_hash (path_hash),
			KEY last_seen (last_seen)
		) $charset;"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Drops the tables (uninstall).
	 */
	public static function drop_tables() {
		global $wpdb;
		foreach ( self::tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- plugin uninstall table drop.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
		delete_option( self::DB_VERSION_OPTION );
	}
}
