<?php
/**
 * wp-admin Dashboard widget with the AI visibility KPIs, open GEO issues and
 * the newest recommendations.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Errors;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Metrics;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard widget.
 */
final class DashboardWidget {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'add' ) );
	}

	/**
	 * Registers the widget.
	 */
	public static function add() {
		if ( ! Settings::get( 'dashboard_widget', true ) || ! Capabilities::can_view() ) {
			return;
		}
		wp_add_dashboard_widget( 'llmpulse_dashboard_widget', __( 'LLM Pulse: AI visibility', 'llm-pulse' ), array( __CLASS__, 'render' ) );
	}

	/**
	 * Renders the widget.
	 */
	public static function render() {
		if ( ! Settings::is_connected() ) {
			echo '<p>' . esc_html__( 'Connect LLM Pulse to see how AI assistants mention your brand.', 'llm-pulse' ) . '</p>';
			if ( Capabilities::can_manage() ) {
				echo '<p><a class="button button-primary" href="' . esc_url( View::page_url( 'setup' ) ) . '">' . esc_html__( 'Connect LLM Pulse', 'llm-pulse' ) . '</a></p>';
			}
			return;
		}
		$metrics = 'visibility,ai_visibility_score,mentions,citations';
		try {
			$now  = Api::get( '/metrics/summary', array( 'metrics' => $metrics, 'range' => 30, 'granularity' => \LLMPulse\Support\Metrics::granularity_for( 30 ), 'brand_kind' => 'non_brand' ) );
			$prev = Api::try_get(
				'/metrics/summary',
				array(
					'metrics'     => $metrics,
					'from'        => gmdate( 'Y-m-d', time() - 59 * DAY_IN_SECONDS ),
					'to'          => gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ),
					'granularity' => \LLMPulse\Support\Metrics::granularity_for( 30 ),
					'brand_kind'  => 'non_brand',
				)
			);
		} catch ( ApiError $e ) {
			Errors::render( $e, true );
			return;
		}
		echo '<div class="llmpulse-kpis">';
		$snapshot = array();
		foreach ( array( 'visibility', 'ai_visibility_score', 'mentions', 'citations' ) as $m ) {
			$a              = Metrics::total( $now, $m );
			$snapshot[ $m ] = $a;
			View::kpi( I18n::metric( $m ), Format::metric( $m, $a ), Format::delta( $a, Metrics::total( $prev, $m ), false, 'visibility' === $m ), '', array(), $m );
		}
		echo '</div>';
		AdminBar::remember( $snapshot );
		echo '<p class="description">' . esc_html__( 'Last 30 days, non-brand prompts, compared with the 30 days before.', 'llm-pulse' ) . '</p>';

		$recs = Api::try_get( '/recommendations', array( 'status' => 'completed', 'per_page' => 1 ) );
		if ( ! empty( $recs['data'][0] ) ) {
			$r = $recs['data'][0];
			$total = (int) $r['total_recommendations'];
			$high  = (int) $r['high_priority_count'];
			/* translators: %s: number of recommendations. */
			$text = sprintf( _n( '%s recommendation.', '%s recommendations.', $total, 'llm-pulse' ), number_format_i18n( $total ) );
			/* translators: %s: number of high priority recommendations. */
			$text .= ' ' . sprintf( _n( '%s is high priority.', '%s are high priority.', $high, 'llm-pulse' ), number_format_i18n( $high ) );
			echo '<p><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span> ' . esc_html( $text ) . ' <a href="' . esc_url( View::page_url( 'recommendations' ) ) . '">' . esc_html__( 'Review', 'llm-pulse' ) . '</a></p>';
		}
		$audits = Api::try_get( '/geo_audits', array( 'per_page' => 20 ) );
		$open   = 0;
		foreach ( isset( $audits['data'] ) ? $audits['data'] : array() as $a ) {
			$open += isset( $a['open_critical_issues'] ) ? (int) $a['open_critical_issues'] : 0;
		}
		if ( $open ) {
			/* translators: %s: number of issues. */
			echo '<p><span class="dashicons dashicons-warning" aria-hidden="true" style="color:#d63638"></span> ' . esc_html( sprintf( _n( '%s critical GEO issue open.', '%s critical GEO issues open.', $open, 'llm-pulse' ), number_format_i18n( $open ) ) ) . ' <a href="' . esc_url( View::page_url( 'geo-audits' ) ) . '">' . esc_html__( 'Fix it', 'llm-pulse' ) . '</a></p>';
		}
		echo '<p><a class="button" href="' . esc_url( View::page_url( '' ) ) . '">' . esc_html__( 'Open the dashboard', 'llm-pulse' ) . '</a></p>';
	}
}
