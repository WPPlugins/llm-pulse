<?php
/**
 * Search: Google Search Console and Bing Webmaster Tools through LLM Pulse,
 * joined to AI visibility (AI visibility gaps) and to WordPress posts.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Search page.
 */
final class Search extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'search';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Search and AI', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function tabs() {
		return array(
			'overview'       => __( 'Search Console', 'llm-pulse' ),
			'gaps'           => __( 'AI visibility gaps', 'llm-pulse' ),
			'queries'        => __( 'Queries and pages', 'llm-pulse' ),
			'opportunities'  => __( 'Opportunities', 'llm-pulse' ),
			'decay'          => __( 'Content decay', 'llm-pulse' ),
			'cannibal'       => __( 'Cannibalization', 'llm-pulse' ),
			'bing'           => __( 'Bing Webmaster', 'llm-pulse' ),
		);
	}

	/** @inheritDoc */
	public function filter_names() {
		return array( 'range' );
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/search_console' );
	}

	/** @inheritDoc */
	public function base_url( array $args = array(), $keep_filters = true ) {
		if ( '' !== $this->arg( 'property' ) && ! isset( $args['property'] ) ) {
			$args['property'] = $this->arg( 'property' );
		}
		return parent::base_url( $args, $keep_filters );
	}

	/**
	 * Common query (range + property).
	 *
	 * @param array $extra Extra.
	 * @return array
	 */
	private function sc( array $extra = array() ) {
		$q = $this->query( $extra );
		if ( '' !== $this->arg( 'property' ) ) {
			$q['property'] = $this->arg( 'property' );
		}
		return $q;
	}

	/** @inheritDoc */
	protected function content() {
		$tab = $this->current_tab();
		if ( 'bing' !== $tab ) {
			$this->property_picker();
		}
		switch ( $tab ) {
			case 'gaps':
				$this->gaps();
				break;
			case 'queries':
				$this->queries();
				break;
			case 'opportunities':
				$this->opportunities();
				break;
			case 'decay':
				$this->decay();
				break;
			case 'cannibal':
				$this->cannibalization();
				break;
			case 'bing':
				$this->bing();
				break;
			default:
				$this->overview();
		}
	}

	/**
	 * Property select when several are connected.
	 */
	private function property_picker() {
		$props = Api::try_get( '/search_console/properties' );
		$rows  = self::rows( $props );
		if ( count( $rows ) < 2 ) {
			return;
		}
		$options = array( '' => __( 'Primary property', 'llm-pulse' ) );
		foreach ( $rows as $p ) {
			$options[ $p['id'] ] = $p['name'];
		}
		echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-search" /><input type="hidden" name="tab" value="' . esc_attr( $this->current_tab() ) . '" />';
		View::render_select( 'property', $options, $this->arg( 'property' ) );
		echo ' <button class="button">' . esc_html__( 'Switch', 'llm-pulse' ) . '</button></form>';
	}

	/**
	 * Overview: totals, trend, brand split, breakdown.
	 */
	private function overview() {
		$summary = Api::get( '/search_console/summary', $this->sc( array( 'dimension' => 'device' ) ) );
		$t       = isset( $summary['totals'] ) ? $summary['totals'] : array();
		echo '<div class="llmpulse-kpis">';
		View::kpi( __( 'Clicks', 'llm-pulse' ), Format::number( isset( $t['clicks'] ) ? $t['clicks'] : null ) );
		View::kpi( __( 'Impressions', 'llm-pulse' ), Format::number( isset( $t['impressions'] ) ? $t['impressions'] : null ) );
		View::kpi( __( 'CTR', 'llm-pulse' ), Format::percent( isset( $t['ctr'] ) ? $t['ctr'] * 100 : null ) );
		View::kpi( __( 'Avg. position', 'llm-pulse' ), Format::number( isset( $t['position'] ) ? $t['position'] : null, 1 ) );
		echo '</div>';
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'Clicks and impressions', 'llm-pulse' ),
			function () {
				$ts   = Api::get( '/search_console/timeseries', $this->sc( array( 'granularity' => $this->window_days() > 90 ? 'week' : 'day' ) ) );
				$data = self::rows( $ts );
				View::chart(
					'line',
					wp_list_pluck( $data, 'date' ),
					array(
						array( 'label' => __( 'Clicks', 'llm-pulse' ), 'data' => wp_list_pluck( $data, 'clicks' ), 'borderColor' => '#2f00ff' ),
						array( 'label' => __( 'Impressions', 'llm-pulse' ), 'data' => wp_list_pluck( $data, 'impressions' ), 'borderColor' => '#f97316' ),
					),
					array( 'height' => 240 )
				);
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'Branded vs non-branded', 'llm-pulse' ),
			function () {
				$split = Api::get( '/search_console/brand_split', $this->sc() );
				View::chart(
					'doughnut',
					array( __( 'Branded', 'llm-pulse' ), __( 'Non-branded', 'llm-pulse' ) ),
					array(
						array(
							'data'            => array( isset( $split['branded']['clicks'] ) ? $split['branded']['clicks'] : 0, isset( $split['non_branded']['clicks'] ) ? $split['non_branded']['clicks'] : 0 ),
							'backgroundColor' => array( '#2f00ff', '#10b981' ),
						),
					),
					array( 'height' => 200 )
				);
				if ( ! empty( $split['brand_terms'] ) ) {
					/* translators: %s: terms. */
					echo '<p class="description">' . esc_html( sprintf( __( 'Brand terms: %s', 'llm-pulse' ), implode( ', ', $split['brand_terms'] ) ) ) . '</p>';
				}
			}
		);
		echo '</div>';
		$this->section(
			__( 'By device', 'llm-pulse' ),
			static function () use ( $summary ) {
				View::table(
					array(
						'value'       => array( 'label' => __( 'Device', 'llm-pulse' ) ),
						'clicks'      => array( 'label' => __( 'Clicks', 'llm-pulse' ), 'numeric' => true ),
						'impressions' => array( 'label' => __( 'Impressions', 'llm-pulse' ), 'numeric' => true ),
						'position'    => array(
							'label'   => __( 'Avg. position', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( $r['position'], 1 ) );
							},
						),
					),
					isset( $summary['breakdown'] ) ? $summary['breakdown'] : array()
				);
			}
		);
		$this->section(
			__( 'Countries and devices together', 'llm-pulse' ),
			function () {
				$rows = Api::get( '/search_console/rows', $this->sc( array( 'dimensions' => 'country,device', 'per_page' => 10 ) ) );
				View::table(
					array(
						'keys'   => array(
							'label'  => __( 'Country · device', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( $r['country'] . ' · ' . $r['device'] );
							},
						),
						'clicks' => array( 'label' => __( 'Clicks', 'llm-pulse' ), 'numeric' => true ),
						'impr'   => array(
							'label'   => __( 'Impressions', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( isset( $r['impressions'] ) ? $r['impressions'] : 0 ) );
							},
						),
					),
					self::rows( $rows )
				);
			}
		);
	}

	/**
	 * Track-as-prompt button.
	 *
	 * @param string $query Query text.
	 * @return string
	 */
	private static function track_button( $query ) {
		if ( ! Capabilities::can_manage() ) {
			return '';
		}
		return View::action_form( 'prompts_add', array( 'prompts' => $query ), __( 'Track in AI', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button button-small' ) );
	}

	/**
	 * Queries people search on Google that the brand is not tracking in AI.
	 */
	private function gaps() {
		$this->section(
			__( 'Search queries vs AI visibility', 'llm-pulse' ),
			function () {
				$only = '0' !== $this->arg( 'unmatched', '1' );
				echo '<p><a href="' . esc_url( $this->base_url( array( 'unmatched' => '1' ) ) ) . '">' . esc_html__( 'Not tracked in AI yet', 'llm-pulse' ) . '</a> | <a href="' . esc_url( $this->base_url( array( 'unmatched' => '0' ) ) ) . '">' . esc_html__( 'All', 'llm-pulse' ) . '</a></p>';
				$data = Api::get( '/search_console/ai_visibility_gaps', $this->sc( array( 'unmatched_only' => $only ? 'true' : 'false', 'per_page' => 50, 'page' => $this->paged() ) ) );
				/* translators: %s: count. */
				echo '<p class="description">' . esc_html( sprintf( _n( '%s of your top search queries already has a tracked prompt.', '%s of your top search queries already have a tracked prompt.', isset( $data['matched_count'] ) ? (int) $data['matched_count'] : 0, 'llm-pulse' ), number_format_i18n( isset( $data['matched_count'] ) ? (int) $data['matched_count'] : 0 ) ) ) . '</p>';
				View::table(
					array(
						'query'  => array(
							'label'  => __( 'Search query', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( $r['query'] );
							},
						),
						'impr'   => array( 'label' => __( 'Impressions', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['impressions'] ) ); } ),
						'pos'    => array( 'label' => __( 'Google position', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['position'], 1 ) ); } ),
						'ai'     => array(
							'label'   => __( 'Mention Rate in AI', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								if ( null !== $r['brand_visibility'] ) {
									return View::bar( (float) $r['brand_visibility'] );
								}
								// A tracked prompt without answers in the window has no rate either.
								return empty( $r['prompt_id'] ) ? View::badge( __( 'Not tracked', 'llm-pulse' ), 'warn' ) : '–';
							},
						),
						'act'    => array(
							'label'  => '',
							'render' => static function ( $r ) {
								return empty( $r['prompt_id'] ) ? self::track_button( $r['query'] ) : '<a href="' . esc_url( View::page_url( 'answers', array( 'prompt' => $r['prompt_id'] ) ) ) . '">' . esc_html__( 'See answers', 'llm-pulse' ) . '</a>';
							},
						),
					),
					self::rows( $data )
				);
				View::pagination( $this->paged(), 50, isset( $data['total'] ) ? $data['total'] : 0, $this->base_url( array( 'unmatched' => $only ? '1' : '0' ) ) );
			}
		);
	}

	/**
	 * Queries and pages.
	 */
	private function queries() {
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Top queries', 'llm-pulse' ),
			function () {
				$data = Api::get( '/search_console/queries', $this->sc( array( 'sort' => 'clicks', 'per_page' => 25 ) ) );
				View::table(
					array(
						'key'    => array( 'label' => __( 'Query', 'llm-pulse' ) ),
						'clicks' => array( 'label' => __( 'Clicks', 'llm-pulse' ), 'numeric' => true ),
						'pos'    => array( 'label' => __( 'Position', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['position'], 1 ) ); } ),
						'act'    => array( 'label' => '', 'render' => static function ( $r ) { return self::track_button( $r['key'] ); } ),
					),
					self::rows( $data )
				);
			}
		);
		$this->section(
			__( 'Top pages', 'llm-pulse' ),
			function () {
				$data = Api::get( '/search_console/pages', $this->sc( array( 'sort' => 'clicks', 'per_page' => 25 ) ) );
				View::table(
					array(
						'key'    => array(
							'label'  => __( 'Page', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$post = Url::to_post_id( $r['key'] );
								return $post ? '<a href="' . esc_url( View::page_url( 'content', array( 'post' => $post ) ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>' : esc_html( Format::excerpt( $r['key'], 70 ) );
							},
						),
						'clicks' => array( 'label' => __( 'Clicks', 'llm-pulse' ), 'numeric' => true ),
						'impr'   => array( 'label' => __( 'Impressions', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['impressions'] ) ); } ),
					),
					self::rows( $data )
				);
			}
		);
		echo '</div>';
	}

	/**
	 * Ranking opportunities.
	 */
	private function opportunities() {
		$this->section(
			__( 'Queries close to page one', 'llm-pulse' ),
			function () {
				$data = Api::get( '/search_console/opportunities', $this->sc( array( 'per_page' => 50 ) ) );
				View::table(
					array(
						'query'     => array( 'label' => __( 'Query', 'llm-pulse' ) ),
						'pos'       => array( 'label' => __( 'Position', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['position'], 1 ) ); } ),
						'impr'      => array( 'label' => __( 'Impressions', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['impressions'] ) ); } ),
						'potential' => array( 'label' => __( 'Potential clicks', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( isset( $r['potential_clicks'] ) ? $r['potential_clicks'] : null ) ); } ),
						'act'       => array( 'label' => '', 'render' => static function ( $r ) { return self::track_button( $r['query'] ); } ),
					),
					self::rows( $data )
				);
			}
		);
	}

	/**
	 * Content decay, mapped to posts with "Optimize".
	 */
	private function decay() {
		$this->section(
			__( 'Pages losing clicks', 'llm-pulse' ),
			function () {
				$data = Api::get( '/search_console/decay', $this->sc( array( 'dimension' => 'page', 'per_page' => 50 ) ) );
				View::table(
					array(
						'key'    => array(
							'label'  => __( 'Page', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$post = Url::to_post_id( $r['key'] );
								return $post ? '<a href="' . esc_url( View::page_url( 'content', array( 'post' => $post ) ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>' : esc_html( Format::excerpt( $r['key'], 70 ) );
							},
						),
						'now'    => array( 'label' => __( 'Clicks', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['clicks'] ) ); } ),
						'before' => array( 'label' => __( 'Before', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['clicks_previous'] ) ); } ),
						'change' => array( 'label' => __( 'Change', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( isset( $r['clicks_change_pct'] ) ? $r['clicks_change_pct'] : null, 1 ) . '%' ); } ),
						'act'    => array(
							'label'  => '',
							'render' => static function ( $r ) {
								$post = Url::to_post_id( $r['key'] );
								return $post && Capabilities::can_write() ? '<a class="button button-small" href="' . esc_url( View::page_url( 'content', array( 'post' => $post ) ) . '#llmpulse-optimize' ) . '">' . esc_html__( 'Refresh with GEO Writer', 'llm-pulse' ) . '</a>' : '';
							},
						),
					),
					self::rows( $data )
				);
			}
		);
	}

	/**
	 * Keyword cannibalization.
	 */
	private function cannibalization() {
		$this->section(
			__( 'Queries where several of your pages compete', 'llm-pulse' ),
			function () {
				$data = Api::get( '/search_console/cannibalization', $this->sc( array( 'per_page' => 30 ) ) );
				View::table(
					array(
						'query' => array( 'label' => __( 'Query', 'llm-pulse' ) ),
						'pages' => array(
							'label'  => __( 'Competing pages', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$out = '';
								foreach ( isset( $r['pages'] ) ? (array) $r['pages'] : array() as $p ) {
									$post = Url::to_post_id( $p['page'] );
									$out .= '<div>' . esc_html( $post ? get_the_title( $post ) : Format::excerpt( $p['page'], 60 ) ) . ' <small>' . esc_html( Format::percent( $p['share'] * 100, 0 ) ) . '</small></div>';
								}
								return $out;
							},
						),
						'impr'  => array( 'label' => __( 'Impressions', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['impressions'] ) ); } ),
					),
					self::rows( $data )
				);
			}
		);
	}

	/**
	 * Bing Webmaster Tools.
	 */
	private function bing() {
		$summary = Api::get( '/bing_webmaster/summary', $this->query() );
		$t       = isset( $summary['totals'] ) ? $summary['totals'] : array();
		echo '<div class="llmpulse-kpis">';
		View::kpi( __( 'Clicks', 'llm-pulse' ), Format::number( isset( $t['clicks'] ) ? $t['clicks'] : null ) );
		View::kpi( __( 'Impressions', 'llm-pulse' ), Format::number( isset( $t['impressions'] ) ? $t['impressions'] : null ) );
		View::kpi( __( 'CTR', 'llm-pulse' ), Format::percent( isset( $t['ctr'] ) ? $t['ctr'] * 100 : null ) );
		echo '</div>';
		$this->section(
			/* translators: %s: site. */
			sprintf( __( 'Bing: %s', 'llm-pulse' ), isset( $summary['site'] ) ? $summary['site'] : '' ),
			function () {
				$ts   = Api::get( '/bing_webmaster/timeseries', $this->query( array( 'granularity' => 'week' ) ) );
				$data = self::rows( $ts );
				View::chart( 'line', wp_list_pluck( $data, 'date' ), array( array( 'label' => __( 'Clicks', 'llm-pulse' ), 'data' => wp_list_pluck( $data, 'clicks' ), 'borderColor' => '#0ea5e9' ) ), array( 'height' => 220 ) );
			}
		);
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Top Bing queries', 'llm-pulse' ),
			function () {
				$data = Api::get( '/bing_webmaster/queries', $this->query( array( 'per_page' => 20 ) ) );
				View::table(
					array(
						'key'    => array( 'label' => __( 'Query', 'llm-pulse' ) ),
						'clicks' => array( 'label' => __( 'Clicks', 'llm-pulse' ), 'numeric' => true ),
						'act'    => array( 'label' => '', 'render' => static function ( $r ) { return self::track_button( $r['key'] ); } ),
					),
					self::rows( $data )
				);
			}
		);
		$this->section(
			__( 'Top Bing pages', 'llm-pulse' ),
			function () {
				$data = Api::get( '/bing_webmaster/pages', $this->query( array( 'per_page' => 20 ) ) );
				View::table(
					array(
						'key'    => array( 'label' => __( 'Page', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( Format::excerpt( $r['key'], 70 ) ); } ),
						'clicks' => array( 'label' => __( 'Clicks', 'llm-pulse' ), 'numeric' => true ),
					),
					self::rows( $data )
				);
			}
		);
		echo '</div>';
	}
}
