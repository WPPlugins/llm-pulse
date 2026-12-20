<?php
/**
 * Overview: the AI visibility dashboard.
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
use LLMPulse\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Overview page.
 */
final class Overview extends Page {

	/** @inheritDoc */
	public function slug() {
		return '';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'AI Visibility Overview', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function menu_title() {
		return __( 'Overview', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function filter_names() {
		return array( 'range', 'model', 'country', 'language', 'tag', 'brand_kind' );
	}

	/** @inheritDoc */
	protected function content() {
		$days        = $this->window_days();
		$granularity = Metrics::granularity_for( $days );
		$metrics     = 'visibility,ai_visibility_score,mentions,citations,citation_rate,avg_mention_position';
		$summary     = Api::get( '/metrics/summary', $this->query( array( 'metrics' => $metrics, 'granularity' => $granularity ) ) );
		$previous    = Api::try_get( '/metrics/summary', $this->previous_query( array( 'metrics' => $metrics, 'granularity' => $granularity ) ) );
		$sov         = Api::try_get( '/metrics/sov', $this->query( array( 'granularity' => $granularity ) ) );
		$sov_prev    = Api::try_get( '/metrics/sov', $this->previous_query( array( 'granularity' => $granularity ) ) );

		$this->kpis( $summary, $previous, $sov, $sov_prev );

		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'Mention Rate over time', 'llm-pulse' ),
			function () use ( $granularity ) {
				$this->trend_chart( $granularity );
			},
			array(
				'subtitle' => __( 'Your brand against your competitors. Dots mark annotations.', 'llm-pulse' ),
				'class'    => 'llmpulse-span-2',
				'id'       => 'llmpulse-trend',
			)
		);
		$this->section(
			__( 'Share of Voice', 'llm-pulse' ),
			function () use ( $sov ) {
				$this->sov_chart( $sov );
			},
			array( 'id' => 'llmpulse-sov' )
		);
		echo '</div>';

		echo '<div class="llmpulse-grid llmpulse-grid--3">';
		$this->section(
			__( 'Position in AI answers', 'llm-pulse' ),
			function () use ( $summary ) {
				$this->positions( $summary );
			}
		);
		$this->section(
			__( 'By AI model', 'llm-pulse' ),
			function () {
				$this->by_model();
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		echo '</div>';

		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Prompts where you shine', 'llm-pulse' ),
			function () {
				$this->prompts( 'desc' );
			},
			array( 'actions' => '<a href="' . esc_url( View::page_url( 'prompts' ) ) . '">' . esc_html__( 'All prompts', 'llm-pulse' ) . '</a>' )
		);
		$this->section(
			__( 'Prompts where you are missing', 'llm-pulse' ),
			function () {
				$this->prompts( 'asc' );
			},
			array( 'actions' => '<a href="' . esc_url( View::page_url( 'geo-writer' ) ) . '">' . esc_html__( 'Write content with GEO Writer', 'llm-pulse' ) . '</a>' )
		);
		$this->section(
			__( 'Your pages cited by AI', 'llm-pulse' ),
			function () {
				$this->owned_pages();
			},
			array( 'actions' => '<a href="' . esc_url( View::page_url( 'content' ) ) . '">' . esc_html__( 'Content insights', 'llm-pulse' ) . '</a>' )
		);
		$this->section(
			__( 'Top cited sources', 'llm-pulse' ),
			function () {
				$this->top_sources();
			},
			array( 'actions' => '<a href="' . esc_url( View::page_url( 'sources' ) ) . '">' . esc_html__( 'All sources', 'llm-pulse' ) . '</a>' )
		);
		echo '</div>';
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/overview' );
	}

	/**
	 * KPI row.
	 *
	 * @param array      $summary  Summary.
	 * @param array|null $previous Previous summary.
	 * @param array|null $sov      SoV.
	 * @param array|null $sov_prev Previous SoV.
	 */
	private function kpis( $summary, $previous, $sov, $sov_prev ) {
		echo '<div class="llmpulse-kpis" id="llmpulse-kpis">';
		$cards = array(
			array( 'visibility', true ),
			array( 'ai_visibility_score', false ),
			array( 'mentions', false ),
			array( 'citations', false ),
			array( 'citation_rate', true ),
			array( 'avg_mention_position', false ),
		);
		foreach ( $cards as $i => $card ) {
			list( $metric, $points ) = $card;
			$now   = Metrics::total( $summary, $metric );
			$prev  = Metrics::total( $previous, $metric );
			$spark = array_values( array_filter( Metrics::series( $summary, $metric ), 'is_numeric' ) );
			View::kpi( I18n::metric( $metric ), Format::metric( $metric, $now ), Format::delta( $now, $prev, 'avg_mention_position' === $metric, $points ), I18n::metric_help( $metric ), $spark, $metric );
			if ( 1 === $i ) {
				$share = Metrics::project_sov( $sov );
				$old   = Metrics::project_sov( $sov_prev );
				View::kpi( I18n::metric( 'share_of_voice' ), Format::percent( $share['share'] ), Format::delta( $share['share'], $old['share'], false, true ), I18n::metric_help( 'share_of_voice' ), array(), 'share_of_voice' );
			}
		}
		echo '</div>';
		// The admin bar, Dashboard widget and network screen show the last 30 days of
		// non-brand prompts: a filtered view (one model, brand prompts...) must not replace them.
		$f = $this->filters();
		if ( $f['from'] || $f['model'] || $f['country'] || $f['language'] || $f['tag'] || 30 !== (int) $f['range'] || 'non_brand' !== $f['brand_kind'] ) {
			return;
		}
		\LLMPulse\Admin\AdminBar::remember(
			array(
				'visibility'          => Metrics::total( $summary, 'visibility' ),
				'ai_visibility_score' => Metrics::total( $summary, 'ai_visibility_score' ),
				'mentions'            => Metrics::total( $summary, 'mentions' ),
				'citations'           => Metrics::total( $summary, 'citations' ),
			)
		);
	}

	/**
	 * Mention Rate trend vs top competitors.
	 *
	 * @param string $granularity Granularity.
	 */
	private function trend_chart( $granularity ) {
		$series = Api::get(
			'/metrics/timeseries',
			$this->query(
				array(
					'metrics'     => 'visibility',
					'granularity' => $granularity,
					'competitors' => implode( ',', $this->chart_competitor_ids() ),
				)
			)
		);
		$all    = Metrics::all_series( $series, 'visibility' );
		if ( ! Metrics::has_values( $all ) ) {
			View::empty_state( __( 'No AI answers in this period yet.', 'llm-pulse' ) );
			return;
		}
		$labels = array();
		foreach ( $all as $s ) {
			$labels = array_merge( $labels, array_keys( $s['data'] ) );
		}
		$labels = array_values( array_unique( $labels ) );
		sort( $labels );
		$datasets = array();
		usort(
			$all,
			static function ( $a, $b ) {
				return ( 'project' === $b['actor']['type'] ) <=> ( 'project' === $a['actor']['type'] );
			}
		);
		foreach ( $all as $i => $s ) {
			$values = array();
			foreach ( $labels as $date ) {
				$values[] = isset( $s['data'][ $date ] ) ? $s['data'][ $date ] : null;
			}
			$datasets[] = array(
				'label'       => $s['actor']['name'],
				'data'        => $values,
				'borderColor' => Metrics::actor_color( $s['actor'] ),
				'borderWidth' => 'project' === $s['actor']['type'] ? 3 : 1.5,
			);
		}
		View::chart(
			'line',
			$labels,
			$datasets,
			array(
				'percent'     => true,
				'annotations' => $this->chart_annotations(),
				'label'       => __( 'Mention Rate over time', 'llm-pulse' ),
			)
		);
	}

	/**
	 * Share of Voice doughnut and table.
	 *
	 * @param array|null $sov SoV response.
	 */
	private function sov_chart( $sov ) {
		$rows = is_array( $sov ) && ! empty( $sov['breakdown'] ) ? $sov['breakdown'] : array();
		if ( ! array_sum( array_map( 'floatval', wp_list_pluck( $rows, 'share' ) ) ) ) {
			View::empty_state( __( 'Share of Voice appears once AI answers mention your brand or competitors.', 'llm-pulse' ) );
			return;
		}
		$labels = array();
		$values = array();
		$colors = array();
		foreach ( $rows as $i => $row ) {
			$labels[] = ! empty( $row['others'] ) ? __( 'Others', 'llm-pulse' ) : $row['actor']['name'];
			$values[] = round( (float) $row['share'], 2 );
			$colors[] = ! empty( $row['others'] ) ? '#cbd5e1' : Metrics::actor_color( $row['actor'] );
		}
		View::chart(
			'doughnut',
			$labels,
			array(
				array(
					'data'            => $values,
					'backgroundColor' => $colors,
				),
			),
			array(
				'height'  => 220,
				'percent' => true,
				'label'   => __( 'Share of Voice', 'llm-pulse' ),
			)
		);
		if ( ! empty( $sov['sample']['confidence'] ) && in_array( $sov['sample']['confidence'], array( 'low', 'none' ), true ) ) {
			echo '<p class="description">' . esc_html__( 'Few mentions in the latest period: shares can move a lot.', 'llm-pulse' ) . '</p>';
		}
	}

	/**
	 * Position distribution bars.
	 *
	 * @param array $summary Summary.
	 */
	private function positions( $summary ) {
		$d = isset( $summary['position_distribution'] ) ? $summary['position_distribution'] : array();
		if ( empty( $d['total_mentions'] ) ) {
			View::empty_state( __( 'No mentions in this period.', 'llm-pulse' ) );
			return;
		}
		$p = isset( $d['percentages'] ) ? $d['percentages'] : array();
		echo '<div class="llmpulse-positions">';
		$items = array(
			'position_1'      => __( 'Mentioned first', 'llm-pulse' ),
			'position_2'      => __( 'Mentioned second', 'llm-pulse' ),
			'position_3_plus' => __( 'Third or later', 'llm-pulse' ),
		);
		foreach ( $items as $key => $label ) {
			$value = isset( $p[ $key ] ) ? (float) $p[ $key ] : 0;
			echo '<div class="llmpulse-positions__row"><span>' . esc_html( $label ) . '</span>';
			View::render_bar( $value );
			echo '</div>';
		}
		echo '</div>';
		/* translators: %s: number of mentions. */
		echo '<p class="description">' . esc_html( sprintf( _n( 'Based on %s mention.', 'Based on %s mentions.', (int) $d['total_mentions'], 'llm-pulse' ), number_format_i18n( (int) $d['total_mentions'] ) ) ) . '</p>';
	}

	/**
	 * Per-model table from AI Model Insights.
	 */
	private function by_model() {
		$data = Api::get( '/reports/ai_model_insights/summary', $this->query( array(), array( 'model' ) ) );
		$s    = isset( $data['summary'] ) ? $data['summary'] : array();
		$rows = array();
		foreach ( isset( $data['models'] ) ? $data['models'] : array() as $m ) {
			$rows[ $m['model'] ] = array( 'model' => $m['model'] );
		}
		$take = array(
			'mentions_by_model'            => array( 'mentions_count', 'mentions' ),
			'citations_by_model'           => array( 'citations_count', 'citations' ),
			'weighted_visibility_by_model' => array( 'weighted_visibility_score', 'score' ),
			'brand_net_sentiment_by_model' => array( 'net_sentiment', 'sentiment' ),
		);
		foreach ( $take as $block => $pair ) {
			foreach ( isset( $s[ $block ]['models'] ) ? $s[ $block ]['models'] : array() as $row ) {
				if ( isset( $row['model'] ) ) {
					$rows[ $row['model'] ]['model']   = $row['model'];
					$rows[ $row['model'] ][ $pair[1] ] = isset( $row[ $pair[0] ] ) ? $row[ $pair[0] ] : null;
				}
			}
		}
		foreach ( isset( $s['mentions_market_share']['actors'] ) ? $s['mentions_market_share']['actors'] : array() as $actor ) {
			if ( 'project' !== $actor['type'] ) {
				continue;
			}
			foreach ( $actor['models'] as $model => $cell ) {
				$rows[ $model ]['model'] = $model;
				$rows[ $model ]['rate']  = isset( $cell['value'] ) ? $cell['value'] : null;
			}
		}
		View::table(
			array(
				'model'     => array(
					'label'  => __( 'AI model', 'llm-pulse' ),
					'render' => static function ( $r ) {
						return View::model( $r['model'] );
					},
				),
				'rate'      => array(
					'label'   => I18n::metric( 'mention_rate' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return isset( $r['rate'] ) ? View::bar( (float) $r['rate'] ) : '–';
					},
				),
				'score'     => array(
					'label'   => I18n::metric( 'ai_visibility_score' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return esc_html( Format::number( isset( $r['score'] ) ? $r['score'] : null, 1 ) );
					},
				),
				'mentions'  => array(
					'label'   => I18n::metric( 'mentions' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return esc_html( Format::number( isset( $r['mentions'] ) ? $r['mentions'] : null ) );
					},
				),
				'citations' => array(
					'label'   => I18n::metric( 'citations' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return esc_html( Format::number( isset( $r['citations'] ) ? $r['citations'] : null ) );
					},
				),
				'sentiment' => array(
					'label'   => I18n::metric( 'net_sentiment' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return esc_html( Format::number( isset( $r['sentiment'] ) ? $r['sentiment'] : null, 1 ) );
					},
				),
			),
			array_values( $rows ),
			array( 'class' => 'llmpulse-table--models' )
		);
	}

	/**
	 * Best or worst prompts.
	 *
	 * @param string $dir asc|desc.
	 */
	private function prompts( $dir ) {
		$data = Api::get(
			'/metrics/prompt_summary',
			$this->query(
				array(
					'sort'     => 'mention_rate',
					'sort_dir' => $dir,
					'per_page' => 6,
				)
			)
		);
		View::table(
			array(
				'prompt_text'  => array(
					'label'  => __( 'Prompt', 'llm-pulse' ),
					'render' => static function ( $r ) {
						return '<a href="' . esc_url( View::page_url( 'answers', array( 'prompt' => $r['prompt_id'] ) ) ) . '">' . esc_html( $r['prompt_text'] ) . '</a>';
					},
				),
				'mention_rate' => array(
					'label'   => I18n::metric( 'mention_rate' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return View::bar( (float) $r['mention_rate'] );
					},
				),
			),
			self::rows( $data )
		);
	}

	/**
	 * Owned pages cited by AI, mapped to posts.
	 */
	private function owned_pages() {
		$data = Api::get(
			'/citation_intelligence/groups',
			$this->query_window(
				array(
					'view'        => 'url',
					'source_type' => 'owned',
					'order'       => 'total_responses',
					'direction'   => 'desc',
					'per_page'    => 6,
				),
				array( 'brand_kind' )
			)
		);
		View::table(
			array(
				'url'   => array(
					'label'  => __( 'Page', 'llm-pulse' ),
					'render' => static function ( $r ) {
						$url     = (string) $r['url'];
						$post_id = Url::to_post_id( $url );
						if ( $post_id ) {
							return '<a href="' . esc_url( (string) get_edit_post_link( $post_id ) ) . '">' . esc_html( get_the_title( $post_id ) ) . '</a>';
						}
						return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( Format::excerpt( $url, 60 ) ) . '</a>';
					},
				),
				'total' => array(
					'label'   => I18n::metric( 'citing_responses' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return esc_html( Format::number( isset( $r['total_responses'] ) ? $r['total_responses'] : 0 ) );
					},
				),
			),
			self::rows( $data ),
			array( 'empty' => __( 'AI answers have not cited pages of this site in this period yet.', 'llm-pulse' ) )
		);
	}

	/**
	 * Top cited domains.
	 */
	private function top_sources() {
		$data = Api::get( '/metrics/top_sources', $this->query( array( 'per_page' => 6 ) ) );
		View::table(
			array(
				'domain'          => array(
					'label'  => __( 'Domain', 'llm-pulse' ),
					'render' => static function ( $r ) {
						$own = Url::is_own( 'https://' . $r['domain'] ) ? ' ' . View::badge( __( 'Your site', 'llm-pulse' ), 'brand' ) : '';
						return esc_html( $r['domain'] ) . $own;
					},
				),
				'total_responses' => array(
					'label'   => I18n::metric( 'citing_responses' ),
					'numeric' => true,
					'render'  => static function ( $r ) {
						return esc_html( Format::number( $r['total_responses'] ) );
					},
				),
			),
			self::rows( $data )
		);
	}
}
