<?php
/**
 * wp-admin menu, page registry, assets and global notices.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin;

use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the LLM Pulse menu.
 */
final class Admin {

	/**
	 * Page instances keyed by page slug.
	 *
	 * @var Page[]
	 */
	private static $pages = array();

	/**
	 * Hook suffixes of the plugin pages.
	 *
	 * @var string[]
	 */
	private static $hooks = array();

	/**
	 * Hooks.
	 */
	public static function register() {
		// Before the menu: roles created after activation (WooCommerce's shop_manager) get their capabilities.
		add_action( 'admin_menu', array( '\LLMPulse\Support\Capabilities', 'grant_new_roles' ), 1 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'activation_redirect' ) );
		add_action( 'admin_notices', array( __CLASS__, 'global_notices' ) );
		add_filter( 'plugin_action_links_' . LLMPULSE_BASENAME, array( __CLASS__, 'action_links' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
	}

	/**
	 * Page classes in menu order.
	 *
	 * @return string[]
	 */
	public static function page_classes() {
		return array(
			'\LLMPulse\Admin\Pages\Overview',
			'\LLMPulse\Admin\Pages\Prompts',
			'\LLMPulse\Admin\Pages\Answers',
			'\LLMPulse\Admin\Pages\Competitors',
			'\LLMPulse\Admin\Pages\Sources',
			'\LLMPulse\Admin\Pages\Content',
			'\LLMPulse\Admin\Pages\GeoWriter',
			'\LLMPulse\Admin\Pages\Recommendations',
			'\LLMPulse\Admin\Pages\TechnicalGeo',
			'\LLMPulse\Admin\Pages\SeoToolkit',
			'\LLMPulse\Admin\Pages\GeoAudits',
			'\LLMPulse\Admin\Pages\Traffic',
			'\LLMPulse\Admin\Pages\Search',
			'\LLMPulse\Admin\Pages\Sentiment',
			'\LLMPulse\Admin\Pages\Commerce',
			'\LLMPulse\Admin\Pages\Insights',
			'\LLMPulse\Admin\Pages\Annotations',
			'\LLMPulse\Admin\Pages\Activity',
			'\LLMPulse\Admin\Pages\Account',
			'\LLMPulse\Admin\Pages\SettingsPage',
			'\LLMPulse\Admin\Pages\Help',
			'\LLMPulse\Admin\Pages\SetupPage',
		);
	}

	/**
	 * Page instances.
	 *
	 * @return Page[]
	 */
	public static function pages() {
		if ( ! self::$pages ) {
			foreach ( self::page_classes() as $class ) {
				if ( ! class_exists( $class ) ) {
					continue;
				}
				$page                               = new $class();
				self::$pages[ $page->page_slug() ] = $page;
			}
		}
		return self::$pages;
	}

	/**
	 * Builds the menu.
	 */
	public static function menu() {
		$pages = self::pages();
		$first = $pages['llmpulse'];
		$cap   = current_user_can( Capabilities::VIEW ) ? Capabilities::VIEW : 'manage_options';
		$unread = \LLMPulse\Rest\Webhooks::unread_count();
		$bubble = $unread ? ' <span class="awaiting-mod count-' . (int) $unread . '"><span class="pending-count">' . (int) $unread . '</span></span>' : '';
		add_menu_page( 'LLM Pulse', 'LLM Pulse' . $bubble, $cap, 'llmpulse', array( $first, 'render' ), self::menu_icon() );
		foreach ( $pages as $slug => $page ) {
			$parent = $page->in_menu() ? 'llmpulse' : '';
			$pcap   = current_user_can( $page->capability() ) ? $page->capability() : 'manage_options';
			$title  = $page->menu_title();
			if ( 'llmpulse-activity' === $slug && $unread ) {
				$title .= $bubble;
			}
			$hook          = add_submenu_page( $parent, $page->title() . ' ‹ LLM Pulse', $title, $pcap, $slug, array( $page, 'render' ) );
			self::$hooks[] = $hook;
			if ( ! $page->in_menu() && $hook ) {
				// Hidden pages have no menu title for admin-header.php; give them one.
				add_action(
					'load-' . $hook,
					static function () use ( $page ) {
						$GLOBALS['title'] = $page->title(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin page title.
					}
				);
			}
		}
	}

	/**
	 * Monochrome SVG of the LLM Pulse mark for the admin menu.
	 *
	 * @return string
	 */
	public static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" fill-rule="evenodd" d="M3 1h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V3a2 2 0 0 1 2-2Zm8.05 3.2L7.9 12.2l-1.66-2.6H1.5v1.8h3.75l2.95 4.6 3.12-7.75 1.35 1.95h5.83v-1.8h-4.9z"/></svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- menu icon data URI.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * Whether the current screen is a plugin page.
	 *
	 * @param string $hook Hook suffix.
	 * @return bool
	 */
	public static function is_plugin_screen( $hook ) {
		return in_array( $hook, self::$hooks, true ) || false !== strpos( (string) $hook, 'llmpulse' );
	}

	/**
	 * Enqueues CSS and JS on plugin pages, and the small shared CSS elsewhere.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		wp_register_style( 'llmpulse-admin', LLMPULSE_URL . 'assets/css/admin.css', array(), LLMPULSE_VERSION );
		if ( in_array( $hook, array( 'edit.php', 'index.php', 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_style( 'llmpulse-admin' );
		}
		if ( ! self::is_plugin_screen( $hook ) ) {
			return;
		}
		wp_enqueue_style( 'llmpulse-admin' );
		wp_register_script( 'llmpulse-chartjs', LLMPULSE_URL . 'assets/vendor/chart.umd.min.js', array(), '4.6.2', true );
		wp_enqueue_script( 'llmpulse-admin', LLMPULSE_URL . 'assets/js/admin.js', array( 'llmpulse-chartjs', 'wp-api-fetch', 'wp-i18n' ), LLMPULSE_VERSION, true );
		wp_set_script_translations( 'llmpulse-admin', 'llm-pulse', LLMPULSE_DIR . 'languages' );
		wp_localize_script(
			'llmpulse-admin',
			'llmpulseAdmin',
			array(
				'restNamespace' => 'llmpulse/v1',
				'locale'        => str_replace( '_', '-', determine_locale() ),
				'pollInterval'  => (int) apply_filters( 'llmpulse_poll_interval_ms', 4000 ),
			)
		);
	}

	/**
	 * Sends the admin to the setup wizard right after first activation.
	 */
	public static function activation_redirect() {
		if ( ! get_transient( 'llmpulse_activation_redirect' ) ) {
			return;
		}
		delete_transient( 'llmpulse_activation_redirect' );
		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) || ! Capabilities::can_manage() || Settings::is_connected() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core flag.
			return;
		}
		wp_safe_redirect( View::page_url( 'setup' ) );
		exit;
	}

	/**
	 * Site-wide notices (not connected, unreadable key).
	 */
	public static function global_notices() {
		$screen = get_current_screen();
		if ( ! $screen || false !== strpos( (string) $screen->id, 'llmpulse' ) || ! Capabilities::can_manage() ) {
			return;
		}
		if ( Settings::key_unreadable() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'LLM Pulse cannot read its stored API key anymore (the site security keys changed).', 'llm-pulse' ) . ' <a href="' . esc_url( View::page_url( 'setup' ) ) . '">' . esc_html__( 'Connect again', 'llm-pulse' ) . '</a></p></div>';
			return;
		}
		if ( 'plugins' === $screen->id && ! Settings::is_connected() ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'LLM Pulse is installed. Connect it to start tracking your AI visibility.', 'llm-pulse' ) . ' <a class="button button-primary" href="' . esc_url( View::page_url( 'setup' ) ) . '">' . esc_html__( 'Connect LLM Pulse', 'llm-pulse' ) . '</a></p></div>';
		}
		\LLMPulse\Notifications\Alerts::render_admin_notices();
	}

	/**
	 * Links on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( array $links ) {
		array_unshift( $links, '<a href="' . esc_url( View::page_url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'llm-pulse' ) . '</a>' );
		if ( ! Settings::is_connected() ) {
			array_unshift( $links, '<a href="' . esc_url( View::page_url( 'setup' ) ) . '"><strong>' . esc_html__( 'Connect', 'llm-pulse' ) . '</strong></a>' );
		}
		return $links;
	}

	/**
	 * Body class on plugin screens.
	 *
	 * @param string $classes Classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, 'llmpulse' ) ) {
			$classes .= ' llmpulse-screen';
		}
		return $classes;
	}
}
