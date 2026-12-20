<?php
/**
 * Admin bar: AI visibility at a glance, AI citations of the post being viewed,
 * and unread LLM Pulse activity. Reads stored snapshots only (no API call).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin;

use LLMPulse\Content\CitationSync;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin bar node.
 */
final class AdminBar {

	const SNAPSHOT = 'llmpulse_kpi_snapshot';

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'node' ), 90 );
	}

	/**
	 * Saves the latest KPIs for the admin bar and widgets.
	 *
	 * @param array $kpis metric => value.
	 */
	public static function remember( array $kpis ) {
		update_option(
			self::SNAPSHOT,
			array(
				'time' => time(),
				'kpis' => $kpis,
			),
			false
		);
	}

	/**
	 * Adds the node.
	 *
	 * @param \WP_Admin_Bar $bar Bar.
	 */
	public static function node( $bar ) {
		if ( ! Settings::get( 'admin_bar', true ) || ! Settings::is_connected() || ! Capabilities::can_view() ) {
			return;
		}
		$snap  = get_option( self::SNAPSHOT, array() );
		$kpis  = isset( $snap['kpis'] ) ? $snap['kpis'] : array();
		$title = 'LLM Pulse';
		if ( isset( $kpis['visibility'] ) && null !== $kpis['visibility'] ) {
			/* translators: %s: Mention Rate value. */
			$title = sprintf( __( 'AI %s', 'llm-pulse' ), Format::percent( $kpis['visibility'], 0 ) );
		}
		$unread = \LLMPulse\Rest\Webhooks::unread_count();
		if ( $unread ) {
			$title .= ' <span class="count">' . (int) $unread . '</span>';
		}
		$bar->add_node(
			array(
				'id'    => 'llmpulse',
				'title' => '<span class="ab-icon" aria-hidden="true" style="background-image:url(' . esc_attr( Admin::menu_icon() ) . ');background-size:18px;background-repeat:no-repeat;background-position:center;width:18px;height:18px;margin-top:6px;filter:invert(1)"></span><span class="ab-label">' . wp_kses( $title, array( 'span' => array( 'class' => true ) ) ) . '</span>',
				'href'  => admin_url( 'admin.php?page=llmpulse' ),
			)
		);
		foreach ( array( 'visibility', 'ai_visibility_score', 'mentions', 'citations' ) as $m ) {
			if ( isset( $kpis[ $m ] ) ) {
				$bar->add_node(
					array(
						'parent' => 'llmpulse',
						'id'     => 'llmpulse-' . $m,
						'title'  => esc_html( I18n::metric( $m ) . ': ' . Format::metric( $m, $kpis[ $m ] ) ),
						'href'   => admin_url( 'admin.php?page=llmpulse' ),
					)
				);
			}
		}
		if ( ! is_admin() && is_singular() ) {
			$post_id = get_queried_object_id();
			$count   = (int) get_post_meta( $post_id, CitationSync::META_COUNT, true );
			$bar->add_node(
				array(
					'parent' => 'llmpulse',
					'id'     => 'llmpulse-post',
					/* translators: %s: number of AI answers citing the page. */
					'title'  => esc_html( sprintf( _n( 'This page: cited in %s AI answer', 'This page: cited in %s AI answers', $count, 'llm-pulse' ), number_format_i18n( $count ) ) ),
					'href'   => current_user_can( 'edit_post', $post_id ) ? get_edit_post_link( $post_id ) : admin_url( 'admin.php?page=llmpulse-content' ),
				)
			);
		}
		if ( $unread ) {
			$bar->add_node(
				array(
					'parent' => 'llmpulse',
					'id'     => 'llmpulse-activity',
					/* translators: %s: number of new events. */
					'title'  => esc_html( sprintf( _n( '%s new event', '%s new events', $unread, 'llm-pulse' ), number_format_i18n( $unread ) ) ),
					'href'   => admin_url( 'admin.php?page=llmpulse-activity' ),
				)
			);
		}
	}
}
