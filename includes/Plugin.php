<?php
/**
 * Bootstraps every module of the plugin.
 *
 * @package LLMPulse
 */

namespace LLMPulse;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin entry point.
 */
final class Plugin {

	/**
	 * Modules registered on every request.
	 *
	 * @var string[]
	 */
	private static $modules = array(
		'\LLMPulse\Cron\Scheduler',
		'\LLMPulse\Rest\Routes',
		'\LLMPulse\Rest\Webhooks',
		'\LLMPulse\Seo\LlmsTxt',
		'\LLMPulse\Seo\Robots',
		'\LLMPulse\Seo\Toolkit\Toolkit',
		'\LLMPulse\Tracking\BotTracker',
		'\LLMPulse\Tracking\ReferralTracker',
		'\LLMPulse\Content\AutoAnnotations',
		'\LLMPulse\Content\CitationSync',
		'\LLMPulse\Integrations\WooCommerce',
		'\LLMPulse\Integrations\SiteHealth',
		'\LLMPulse\Integrations\Privacy',
		'\LLMPulse\Blocks\Blocks',
		'\LLMPulse\Admin\AdminBar',
		'\LLMPulse\Notifications\Digest',
	);

	/**
	 * Modules registered in wp-admin only.
	 *
	 * @var string[]
	 */
	private static $admin_modules = array(
		'\LLMPulse\Admin\Admin',
		'\LLMPulse\Admin\Actions',
		'\LLMPulse\Admin\Setup',
		'\LLMPulse\Admin\PostsColumns',
		'\LLMPulse\Admin\DashboardWidget',
		'\LLMPulse\Admin\Network',
		'\LLMPulse\Editor\Editor',
	);

	/**
	 * Hooked on plugins_loaded.
	 */
	public static function boot() {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ), 1 );
		// On init, not now: scheduling a missing event reads the (translated) cron schedules,
		// which would load translations too early (a PHP notice since WordPress 6.7).
		add_action( 'init', array( '\LLMPulse\Install\Installer', 'maybe_upgrade' ), 1 );

		foreach ( self::$modules as $module ) {
			$module::register();
		}
		if ( is_admin() ) {
			foreach ( self::$admin_modules as $module ) {
				$module::register();
			}
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'llmpulse', '\LLMPulse\Cli\Command' );
		}
		add_action( 'wp_initialize_site', array( __CLASS__, 'on_new_site' ), 20 );

		/**
		 * Fires after LLM Pulse registered its modules.
		 */
		do_action( 'llmpulse_loaded' );
	}

	/**
	 * Loads the bundled translations (on init, as WordPress 6.7+ expects).
	 */
	public static function load_textdomain() {
		load_plugin_textdomain( 'llm-pulse', false, dirname( LLMPULSE_BASENAME ) . '/languages' );
	}

	/**
	 * Installs storage on a site created after network activation.
	 *
	 * @param \WP_Site $site New site.
	 */
	public static function on_new_site( $site ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_plugin_active_for_network( LLMPULSE_BASENAME ) ) {
			switch_to_blog( $site->blog_id );
			\LLMPulse\Install\Installer::install_site();
			restore_current_blog();
		}
	}
}
