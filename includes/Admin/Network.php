<?php
/**
 * Multisite: a Network Admin overview of every site's LLM Pulse connection
 * and its latest AI visibility snapshot (stored data only, no API calls).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin;

use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Network admin page.
 */
final class Network {

	/**
	 * Hooks.
	 */
	public static function register() {
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( __CLASS__, 'menu' ) );
		}
	}

	/**
	 * Adds the page.
	 */
	public static function menu() {
		add_menu_page( 'LLM Pulse', 'LLM Pulse', 'manage_network_options', 'llmpulse-network', array( __CLASS__, 'render' ), Admin::menu_icon(), 30 );
	}

	/**
	 * Renders the sites table.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'llm-pulse' ) );
		}
		$rows = array();
		foreach ( get_sites( array( 'number' => 500 ) ) as $site ) {
			switch_to_blog( $site->blog_id );
			Settings::flush();
			$snap   = get_option( AdminBar::SNAPSHOT, array() );
			$rows[] = array(
				'name'      => get_bloginfo( 'name' ),
				'url'       => home_url( '/' ),
				'admin'     => admin_url( 'admin.php?page=llmpulse' ),
				'connected' => Settings::is_connected(),
				'project'   => Settings::get( 'project_name' ),
				'kpis'      => isset( $snap['kpis'] ) ? $snap['kpis'] : array(),
				'time'      => isset( $snap['time'] ) ? $snap['time'] : 0,
			);
			restore_current_blog();
		}
		Settings::flush();
		echo '<div class="wrap llmpulse-wrap"><h1>' . esc_html__( 'LLM Pulse across the network', 'llm-pulse' ) . '</h1>';
		View::table(
			array(
				'name'     => array(
					'label'  => __( 'Site', 'llm-pulse' ),
					'render' => static function ( $r ) {
						return '<a href="' . esc_url( $r['admin'] ) . '"><strong>' . esc_html( $r['name'] ) . '</strong></a><br><small>' . esc_html( $r['url'] ) . '</small>';
					},
				),
				'project'  => array(
					'label'  => __( 'Project', 'llm-pulse' ),
					'render' => static function ( $r ) {
						return $r['connected'] ? esc_html( $r['project'] ) : View::badge( __( 'Not connected', 'llm-pulse' ), 'warn' );
					},
				),
				'rate'     => array(
					'label'   => I18n::metric( 'mention_rate' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return esc_html( Format::percent( isset( $r['kpis']['visibility'] ) ? $r['kpis']['visibility'] : null ) );
					},
				),
				'score'    => array(
					'label'   => I18n::metric( 'ai_visibility_score' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return esc_html( Format::number( isset( $r['kpis']['ai_visibility_score'] ) ? $r['kpis']['ai_visibility_score'] : null, 1 ) );
					},
				),
				'mentions' => array(
					'label'   => I18n::metric( 'mentions' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return esc_html( Format::number( isset( $r['kpis']['mentions'] ) ? $r['kpis']['mentions'] : null ) );
					},
				),
				'time'     => array(
					'label'  => __( 'Updated', 'llm-pulse' ),
					'render' => static function ( $r ) {
						return esc_html( $r['time'] ? Format::ago( $r['time'] ) : '–' );
					},
				),
			),
			$rows
		);
		echo '</div>';
	}
}
