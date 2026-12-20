<?php
/**
 * Sentiment: how AI answers talk about the brand, by topic and tag, with the
 * negative answers to act on.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Metrics;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sentiment page.
 */
final class Sentiment extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'sentiment';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Sentiment', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function filter_names() {
		return array( 'range', 'model', 'country', 'language', 'tag', 'brand_kind' );
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/sentiment' );
	}

	/** @inheritDoc */
	protected function content() {
		$granularity = Metrics::granularity_for( $this->window_days() );
		$metrics     = 'net_sentiment,sentiment_positive,sentiment_neutral,sentiment_negative';
		$summary     = Api::get( '/metrics/summary', $this->query( array( 'metrics' => $metrics, 'granularity' => $granularity ) ) );
		echo '<div class="llmpulse-kpis">';
		View::kpi( I18n::metric( 'net_sentiment' ), Format::number( Metrics::total( $summary, 'net_sentiment' ), 1 ), array(), __( 'Positive minus negative share of the sentiment verdicts (-100 to 100).', 'llm-pulse' ), array_values( array_filter( Metrics::series( $summary, 'net_sentiment' ), 'is_numeric' ) ) );
		View::kpi( I18n::status( 'positive' ), Format::percent( Metrics::total( $summary, 'sentiment_positive' ) ) );
		View::kpi( I18n::status( 'neutral' ), Format::percent( Metrics::total( $summary, 'sentiment_neutral' ) ) );
		View::kpi( I18n::status( 'negative' ), Format::percent( Metrics::total( $summary, 'sentiment_negative' ) ) );
		echo '</div>';
		$this->section(
			__( 'Net Sentiment over time: you vs competitors', 'llm-pulse' ),
			function () use ( $granularity ) {
				$ts  = Api::get(
					'/metrics/timeseries',
					$this->query(
						array(
							'metrics'     => 'net_sentiment',
							'granularity' => $granularity,
							'competitors' => implode( ',', $this->chart_competitor_ids() ),
						)
					)
				);
				$all = Metrics::all_series( $ts, 'net_sentiment' );
				if ( ! Metrics::has_values( $all ) ) {
					View::empty_state( __( 'No sentiment data in this period.', 'llm-pulse' ) );
					return;
				}
				$labels = array();
				foreach ( $all as $s ) {
					$labels = array_merge( $labels, array_keys( $s['data'] ) );
				}
				$labels = array_values( array_unique( $labels ) );
				sort( $labels );
				$datasets = array();
				foreach ( $all as $s ) {
					$datasets[] = array(
						'label'       => $s['actor']['name'],
						'data'        => array_map( static function ( $d ) use ( $s ) { return isset( $s['data'][ $d ] ) ? $s['data'][ $d ] : null; }, $labels ),
						'borderColor' => Metrics::actor_color( $s['actor'] ),
						'borderWidth' => 'project' === $s['actor']['type'] ? 3 : 1.5,
					);
				}
				View::chart( 'line', $labels, $datasets, array( 'height' => 240 ) );
			}
		);
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$table = static function ( $rows, $key, $key_label ) {
			View::table(
				array(
					'name'     => array(
						'label'  => $key_label,
						'render' => static function ( $r ) use ( $key ) {
							return esc_html( $r[ $key ] );
						},
					),
					'mentions' => array( 'label' => I18n::metric( 'mentions' ), 'numeric' => true ),
					'positive' => array( 'label' => I18n::status( 'positive' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::percent( $r['positive_pct'], 0 ) ); } ),
					'negative' => array( 'label' => I18n::status( 'negative' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::percent( $r['negative_pct'], 0 ) ); } ),
					'net'      => array( 'label' => I18n::metric( 'net_sentiment' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['net_score'], 0 ) ); } ),
				),
				$rows
			);
		};
		$this->section(
			__( 'By topic', 'llm-pulse' ),
			function () use ( $table ) {
				$table( self::rows( Api::get( '/reports/sentiment/topics', $this->query( array( 'per_page' => 15, 'sort' => 'mentions' ), array( 'tag' ) ) ) ), 'topic', __( 'Topic', 'llm-pulse' ) );
			}
		);
		$this->section(
			__( 'By tag', 'llm-pulse' ),
			function () use ( $table ) {
				$table( self::rows( Api::get( '/reports/sentiment/tags', $this->query( array( 'per_page' => 15, 'sort' => 'mentions' ), array( 'tag' ) ) ) ), 'tag', __( 'Tag', 'llm-pulse' ) );
			}
		);
		echo '</div>';
		$this->section(
			__( 'Negative answers about your brand', 'llm-pulse' ),
			function () {
				$q = $this->query_window( array( 'analysis' => 'negative,very_negative', 'brand_only' => 'true', 'per_page' => 20 ), array( 'brand_kind' ) );
				$data = Api::get( '/sentiments', $q );
				View::table(
					array(
						'analysis' => array( 'label' => __( 'Sentiment', 'llm-pulse' ), 'render' => static function ( $r ) { return View::status( $r['analysis'] ); } ),
						'prompt'   => array(
							'label'  => __( 'Prompt and reason', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return '<a href="' . esc_url( View::page_url( 'answers', array( 'answer' => $r['prompt_execution_id'] ) ) ) . '"><strong>' . esc_html( $r['prompt_text'] ) . '</strong></a><br><span class="description">' . esc_html( isset( $r['comment'] ) ? (string) $r['comment'] : '' ) . '</span>';
							},
						),
						'model'    => array( 'label' => __( 'AI model', 'llm-pulse' ), 'render' => static function ( $r ) { return View::model( $r['model'] ); } ),
						'topics'   => array( 'label' => __( 'Topics', 'llm-pulse' ) ),
						'date'     => array( 'label' => __( 'Date', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( Format::date( $r['executed_at'] ) ); } ),
					),
					self::rows( $data ),
					array( 'empty' => __( 'No negative answers in this period.', 'llm-pulse' ) )
				);
				$cats = Api::try_get( '/dimensions/sentiments' );
				$list = self::rows( $cats, 'sentiments' );
				if ( $list ) {
					echo '<p class="description">' . esc_html__( 'Sentiment categories:', 'llm-pulse' ) . ' ';
					foreach ( $list as $c ) {
						echo esc_html( I18n::status( (string) $c['key'] ) ) . ' · ';
					}
					echo '</p>';
				}
			}
		);
	}
}
