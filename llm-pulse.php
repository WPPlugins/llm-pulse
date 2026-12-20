<?php
/**
 * Plugin Name:       LLM Pulse
 * Description:       Track, understand and improve how ChatGPT, Perplexity, Gemini, Google AI Overviews and other AI assistants talk about your brand, right inside WordPress: AI visibility dashboards, prompts, answers, citations of your own posts, GEO Writer, recommendations, llms.txt, GEO audits, AI crawler and referral tracking, WooCommerce product optimization and more.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            LLM Pulse
 * Author URI:        https://llmpulse.ai
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       llm-pulse
 * Domain Path:       /languages
 *
 * @package LLMPulse
 */

defined( 'ABSPATH' ) || exit;

define( 'LLMPULSE_VERSION', '1.0.0' );
define( 'LLMPULSE_FILE', __FILE__ );
define( 'LLMPULSE_DIR', plugin_dir_path( __FILE__ ) );
define( 'LLMPULSE_URL', plugin_dir_url( __FILE__ ) );
define( 'LLMPULSE_BASENAME', plugin_basename( __FILE__ ) );
define( 'LLMPULSE_MIN_PHP', '7.4' );

if ( version_compare( PHP_VERSION, LLMPULSE_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>';
			/* translators: %s: required PHP version. */
			echo esc_html( sprintf( __( 'LLM Pulse needs PHP %s or newer.', 'llm-pulse' ), LLMPULSE_MIN_PHP ) );
			echo '</p></div>';
		}
	);
	return;
}

require_once LLMPULSE_DIR . 'includes/Autoloader.php';
\LLMPulse\Autoloader::register();

register_activation_hook( __FILE__, array( '\LLMPulse\Install\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\LLMPulse\Install\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( '\LLMPulse\Plugin', 'boot' ) );
