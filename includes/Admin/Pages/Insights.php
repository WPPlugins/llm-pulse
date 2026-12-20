<?php
/**
 * Insights: AI model insights, owned media, Reddit, reputation and studies,
 * custom reports.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Actions;
use LLMPulse\Admin\Notices;
use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Metrics;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Insights page.
 */
final class Insights extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'insights';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Insights', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function tabs() {
		return array(
			'models'     => __( 'AI models', 'llm-pulse' ),
			'owned'      => __( 'Owned media', 'llm-pulse' ),
			'reddit'     => __( 'Reddit', 'llm-pulse' ),
			'reputation' => __( 'Reputation and studies', 'llm-pulse' ),
			'reports'    => __( 'Custom reports', 'llm-pulse' ),
		);
	}

	/** @inheritDoc */
	public function filter_names() {
		return in_array( $this->current_tab(), array( 'models', 'owned', 'reddit' ), true ) ? array( 'range', 'country', 'language', 'tag', 'brand_kind' ) : array();
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/ai_model_insights' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		return array(
			'report_send'       => array( Capabilities::MANAGE, array( __CLASS__, 'report_send' ) ),
			'reputation_create' => array( Capabilities::MANAGE, array( __CLASS__, 'reputation_create' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		switch ( $this->current_tab() ) {
			case 'owned':
				$this->owned();
				break;
			case 'reddit':
				$this->reddit();
				break;
			case 'reputation':
				$this->reputation();
				break;
			case 'reports':
				$this->reports();
				break;
			default:
				$this->models();
		}
	}

	/**
	 * AI Model Insights.
	 */
	private function models() {
		$data = Api::get( '/reports/ai_model_insights/summary', $this->query() );
		$s    = isset( $data['summary'] ) ? $data['summary'] : array();
		$this->section(
			__( 'Mention Rate by AI model: you and competitors', 'llm-pulse' ),
			static function () use ( $data, $s ) {
				$models = wp_list_pluck( isset( $data['models'] ) ? $data['models'] : array(), 'model' );
				$actors = isset( $s['mentions_market_share']['actors'] ) ? $s['mentions_market_share']['actors'] : array();
				$cols   = array(
					'actor' => array(
						'label'  => __( 'Brand', 'llm-pulse' ),
						'render' => static function ( $a ) {
							return '<strong>' . esc_html( $a['name'] ) . '</strong>' . ( 'project' === $a['type'] ? ' ' . View::badge( __( 'You', 'llm-pulse' ), 'brand' ) : '' );
						},
					),
				);
				foreach ( $models as $m ) {
					$cols[ $m ] = array(
						'label'   => I18n::model( $m ),
						'numeric' => true,
						'render'  => static function ( $a ) use ( $m ) {
							return isset( $a['models'][ $m ]['value'] ) && null !== $a['models'][ $m ]['value'] ? View::bar( (float) $a['models'][ $m ]['value'] ) : '–';
						},
					);
				}
				View::table( $cols, $actors );
			}
		);
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Position distribution: you vs a competitor', 'llm-pulse' ),
			function () {
				$competitors = self::rows( Api::try_get( '/dimensions/competitors' ), 'competitors' );
				$brand2      = (int) $this->arg( 'brand2', $competitors ? (string) $competitors[0]['id'] : '0' );
				$options     = array();
				foreach ( $competitors as $c ) {
					$options[ $c['id'] ] = $c['name'];
				}
				echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-insights" /><input type="hidden" name="tab" value="models" />';
				View::render_select( 'brand2', $options, (string) $brand2 );
				echo ' <button class="button">' . esc_html__( 'Compare', 'llm-pulse' ) . '</button></form>';
				$q = $this->query( array( 'model' => 'chatgpt' ) );
				if ( $brand2 ) {
					$q['brand2'] = $brand2;
				}
				$dist = Api::get( '/reports/ai_model_insights/position_distribution', $q );
				$this->render_distribution( $dist );
			}
		);
		$this->section(
			__( 'Google AI Overviews: how often they appear', 'llm-pulse' ),
			function () {
				$ao     = Api::get( '/reports/ai_model_insights/ai_overview_results', $this->query( array( 'per_page' => 10, 'granularity' => Metrics::granularity_for( $this->window_days() ) ) ) );
				$rows   = isset( $ao['chart'] ) && is_array( $ao['chart'] ) ? $ao['chart'] : array();
				$values = array();
				foreach ( $rows as $r ) {
					// A period without AI Overview searches has no bar: its 0 % is not measured.
					$values[] = empty( $r['total_responses'] ) ? null : (float) $r['result_rate'];
				}
				if ( array_filter( $values, 'is_float' ) ) {
					View::chart( 'bar', wp_list_pluck( $rows, 'date' ), array( array( 'label' => __( 'Searches with an AI Overview', 'llm-pulse' ), 'data' => $values ) ), array( 'percent' => true, 'height' => 200 ) );
				}
				View::table(
					array(
						'prompt' => array( 'label' => __( 'Prompt', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( isset( $r['prompt_text'] ) ? $r['prompt_text'] : '' ); } ),
						'rate'   => array(
							'label'   => __( 'With AI Overview', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return View::bar( (float) $r['result_rate'] );
							},
						),
					),
					isset( $ao['by_prompt']['data'] ) && is_array( $ao['by_prompt']['data'] ) ? $ao['by_prompt']['data'] : array()
				);
			}
		);
		echo '</div>';
		$this->section(
			__( 'Answers declined by Gemini', 'llm-pulse' ),
			function () {
				$dec = Api::get( '/reports/ai_model_insights/declined_answers', $this->query( array( 'model' => 'gemini', 'per_page' => 10 ) ) );
				/* translators: %s: date. */
				echo '<p class="description">' . esc_html( ! empty( $dec['summary']['last_declined_at'] ) ? sprintf( __( 'Last declined answer: %s.', 'llm-pulse' ), Format::date( $dec['summary']['last_declined_at'] ) ) : __( 'No declined answers.', 'llm-pulse' ) ) . '</p>';
				View::table(
					array(
						'prompt'   => array( 'label' => __( 'Prompt', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( isset( $r['prompt_text'] ) ? $r['prompt_text'] : '' ); } ),
						'answers'  => array( 'label' => __( 'Answers', 'llm-pulse' ), 'numeric' => true ),
						'declined' => array( 'label' => __( 'Declined', 'llm-pulse' ), 'numeric' => true ),
						'rate'     => array( 'label' => __( 'Decline rate', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::percent( $r['decline_rate'] ) ); } ),
					),
					isset( $dec['by_prompt']['data'] ) ? $dec['by_prompt']['data'] : array(),
					array( 'empty' => __( 'No prompt was declined.', 'llm-pulse' ) )
				);
			}
		);
	}

	/**
	 * Renders the position distribution payload.
	 *
	 * @param array $dist Response.
	 */
	private function render_distribution( array $dist ) {
		$brands   = isset( $dist['brands'] ) && is_array( $dist['brands'] ) ? array_values( array_filter( $dist['brands'], 'is_array' ) ) : array();
		$labels   = array();
		$datasets = array();
		$mentions = 0;
		foreach ( $brands as $i => $brand ) {
			$totals = array();
			foreach ( isset( $brand['buckets'] ) && is_array( $brand['buckets'] ) ? $brand['buckets'] : array() as $bucket ) {
				if ( ! is_array( $bucket ) || ! isset( $bucket['key'] ) ) {
					continue;
				}
				$key = (string) $bucket['key'];
				if ( ! isset( $labels[ $key ] ) ) {
					$label          = isset( $bucket['label'] ) ? (string) $bucket['label'] : $key;
					$labels[ $key ] = preg_match( '/\d.*$/', $label, $m ) ? $m[0] : $label;
				}
				$totals[ $key ] = isset( $bucket['total'] ) ? (float) $bucket['total'] : 0;
			}
			$total      = array_sum( $totals );
			$mentions  += $total;
			$datasets[] = array(
				'label'           => isset( $brand['name'] ) && is_string( $brand['name'] ) ? $brand['name'] : ( 0 === $i ? Settings::get( 'project_name' ) : __( 'Competitor', 'llm-pulse' ) ),
				'totals'          => $totals,
				'total'           => $total,
				'backgroundColor' => Metrics::actor_color( $brand ),
			);
		}
		if ( ! $mentions ) {
			View::empty_state( __( 'No mentions to compare.', 'llm-pulse' ) );
			return;
		}
		foreach ( $datasets as $i => $set ) {
			$data = array();
			foreach ( array_keys( $labels ) as $key ) {
				$data[] = $set['total'] ? round( 100 * ( isset( $set['totals'][ $key ] ) ? $set['totals'][ $key ] : 0 ) / $set['total'], 1 ) : 0;
			}
			$datasets[ $i ] = array(
				'label'           => $set['label'],
				'data'            => $data,
				'backgroundColor' => $set['backgroundColor'],
			);
		}
		$labels = array_values( $labels );
		View::chart( 'bar', $labels, $datasets, array( 'percent' => true, 'height' => 220 ) );
	}

	/**
	 * Owned media.
	 */
	private function owned() {
		$providers = array(
			'overview'    => __( 'Overview', 'llm-pulse' ),
			'youtube'     => 'YouTube',
			'instagram'   => 'Instagram',
			'facebook'    => 'Facebook',
			'tiktok'      => 'TikTok',
			'linkedin'    => 'LinkedIn',
			'mobile_apps' => __( 'Mobile apps', 'llm-pulse' ),
		);
		$provider = isset( $providers[ $this->arg( 'provider' ) ] ) ? $this->arg( 'provider' ) : 'overview';
		echo '<p>';
		foreach ( $providers as $key => $label ) {
			echo '<a class="button' . ( $key === $provider ? ' button-primary' : '' ) . '" href="' . esc_url( $this->base_url( array( 'provider' => $key ) ) ) . '">' . esc_html( $label ) . '</a> ';
		}
		echo '</p>';
		$summary = Api::get( '/dimensions/owned_media/summary', $this->query( array( 'provider' => $provider ) ) );
		$k       = isset( $summary['kpis'] ) ? $summary['kpis'] : array();
		echo '<div class="llmpulse-kpis">';
		View::kpi( __( 'Citations of this platform', 'llm-pulse' ), Format::number( isset( $k['total'] ) ? $k['total'] : null ) );
		View::kpi( __( 'Of your profiles or content', 'llm-pulse' ), Format::number( isset( $k['yours'] ) ? $k['yours'] : null ) );
		View::kpi( __( 'Your share', 'llm-pulse' ), Format::percent( isset( $k['share_pct'] ) ? $k['share_pct'] : null ) );
		echo '</div>';
		if ( isset( $summary['connected'] ) && ! $summary['connected'] && 'overview' !== $provider ) {
			echo '<div class="llmpulse-error llmpulse-error--connect"><p>' . esc_html__( 'Add your profile for this platform in Settings > Brand to separate your content from others.', 'llm-pulse' ) . ' <a href="' . esc_url( View::page_url( 'settings', array( 'tab' => 'brand' ) ) ) . '">' . esc_html__( 'Brand settings', 'llm-pulse' ) . '</a></p></div>';
		}
		if ( 'overview' === $provider ) {
			return;
		}
		$this->section(
			__( 'Most cited content', 'llm-pulse' ),
			function () use ( $provider ) {
				// Per platform: the view, then the row keys of its name, link, citations and subtitle.
				$social = array( 'posts', 'caption', 'url', 'citations', 'owner_handle' );
				$views  = array(
					'youtube'     => array( 'videos', 'title', 'url', 'citations', 'channel_name' ),
					'instagram'   => $social,
					'facebook'    => $social,
					'tiktok'      => $social,
					'linkedin'    => $social,
					'mobile_apps' => array( 'apps', 'domain', 'domain', 'total_responses', '' ),
				);
				list( $view, $name_key, $url_key, $count_key, $sub_key ) = $views[ $provider ];
				$data = Api::get( '/dimensions/owned_media', $this->query( array( 'provider' => $provider, 'view' => $view, 'per_page' => 20 ) ) );
				View::table(
					array(
						'title' => array(
							'label'  => __( 'Content', 'llm-pulse' ),
							'render' => static function ( $r ) use ( $name_key, $url_key, $sub_key ) {
								$url   = isset( $r[ $url_key ] ) ? (string) $r[ $url_key ] : '';
								$title = ! empty( $r[ $name_key ] ) ? Format::excerpt( (string) $r[ $name_key ], 90 ) : Format::excerpt( $url, 90 );
								return ( $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . ( $sub_key && ! empty( $r[ $sub_key ] ) ? '<br><small>' . esc_html( $r[ $sub_key ] ) . '</small>' : '' );
							},
						),
						'cites' => array( 'label' => I18n::metric( 'citations' ), 'numeric' => true, 'render' => static function ( $r ) use ( $count_key ) { return esc_html( Format::number( isset( $r[ $count_key ] ) ? $r[ $count_key ] : null ) ); } ),
						'why'   => array(
							'label'  => '',
							'render' => static function ( $r ) use ( $provider ) {
								$url = isset( $r['url'] ) ? $r['url'] : '';
								return $url && in_array( $provider, array( 'youtube', 'instagram', 'facebook', 'tiktok', 'linkedin' ), true ) ? '<a href="' . esc_url( View::page_url( 'insights', array( 'tab' => 'owned', 'provider' => $provider, 'item' => $url ) ) ) . '">' . esc_html__( 'Citing prompts', 'llm-pulse' ) . '</a>' : '';
							},
						),
					),
					self::rows( $data )
				);
			}
		);
		if ( $this->arg( 'item' ) ) {
			$this->section(
				__( 'Answers citing this content', 'llm-pulse' ),
				function () use ( $provider ) {
					$data = Api::get( '/dimensions/owned_media/citing_prompts', $this->query( array( 'provider' => $provider, 'url' => esc_url_raw( $this->arg( 'item' ) ), 'per_page' => 20 ) ) );
					View::table(
						array(
							'prompt' => array( 'label' => __( 'Prompt', 'llm-pulse' ), 'render' => static function ( $r ) { return '<a href="' . esc_url( View::page_url( 'answers', array( 'answer' => $r['answer_id'] ) ) ) . '">' . esc_html( $r['prompt_text'] ) . '</a>'; } ),
							'model'  => array( 'label' => __( 'AI model', 'llm-pulse' ), 'render' => static function ( $r ) { return View::model( $r['model'] ); } ),
						),
						self::rows( $data )
					);
				}
			);
		}
	}

	/**
	 * Reddit.
	 */
	private function reddit() {
		$summary = Api::get( '/dimensions/owned_media/summary', $this->query( array( 'provider' => 'reddit' ) ) );
		$k       = isset( $summary['kpis'] ) ? $summary['kpis'] : array();
		echo '<div class="llmpulse-kpis">';
		View::kpi( __( 'Reddit citations', 'llm-pulse' ), Format::number( isset( $k['total'] ) ? $k['total'] : null ) );
		View::kpi( __( 'Subreddits', 'llm-pulse' ), Format::number( isset( $k['unique_subreddits'] ) ? $k['unique_subreddits'] : null ) );
		View::kpi( __( 'Authors', 'llm-pulse' ), Format::number( isset( $k['unique_authors'] ) ? $k['unique_authors'] : null ) );
		View::kpi( __( 'Positive about you', 'llm-pulse' ), Format::percent( isset( $k['positive_pct'] ) ? $k['positive_pct'] : null ) );
		echo '</div>';
		$view  = in_array( $this->arg( 'view' ), array( 'subreddits', 'threads', 'authors' ), true ) ? $this->arg( 'view' ) : 'subreddits';
		$this->section(
			__( 'Reddit in AI answers', 'llm-pulse' ),
			function () use ( $view ) {
				foreach ( array( 'subreddits' => __( 'Subreddits', 'llm-pulse' ), 'threads' => __( 'Threads', 'llm-pulse' ), 'authors' => __( 'Authors', 'llm-pulse' ) ) as $key => $label ) {
					echo '<a class="button' . ( $key === $view ? ' button-primary' : '' ) . '" href="' . esc_url( $this->base_url( array( 'view' => $key ) ) ) . '">' . esc_html( $label ) . '</a> ';
				}
				$data = Api::get( '/dimensions/reddit', $this->query( array( 'view' => $view, 'per_page' => 25, 'order' => 'citations', 'direction' => 'desc' ) ) );
				// Share of the rated citations (subreddits and authors send the counts; threads one label).
				$pct = static function ( $r, $key ) {
					$rated = 0;
					foreach ( array( 'positive', 'negative', 'neutral' ) as $k ) {
						$rated += isset( $r[ $k ] ) ? (int) $r[ $k ] : 0;
					}
					return $rated ? round( 100 * ( isset( $r[ $key ] ) ? (int) $r[ $key ] : 0 ) / $rated, 1 ) : null;
				};
				View::table(
					array(
						'name'  => array(
							'label'  => __( 'Name', 'llm-pulse' ),
							'render' => static function ( $r ) {
								foreach ( array( 'title', 'subreddit', 'author' ) as $k ) {
									if ( ! empty( $r[ $k ] ) && is_string( $r[ $k ] ) ) {
										$text = ( 'subreddit' === $k ? 'r/' : ( 'author' === $k ? 'u/' : '' ) ) . $r[ $k ];
										return ! empty( $r['url'] ) ? '<a href="' . esc_url( $r['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . '</a>' : esc_html( $text );
									}
								}
								return '';
							},
						),
						'cites' => array( 'label' => I18n::metric( 'citations' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( isset( $r['citations'] ) ? $r['citations'] : null ) ); } ),
						'pos'   => array( 'label' => I18n::status( 'positive' ), 'numeric' => true, 'render' => static function ( $r ) use ( $pct ) { return esc_html( Format::percent( $pct( $r, 'positive' ), 0 ) ); } ),
						'neg'   => array( 'label' => I18n::status( 'negative' ), 'numeric' => true, 'render' => static function ( $r ) use ( $pct ) { return esc_html( Format::percent( $pct( $r, 'negative' ), 0 ) ); } ),
					),
					self::rows( $data )
				);
			}
		);
	}

	/**
	 * Reputation reports and studies.
	 */
	private function reputation() {
		$reports = Api::try_get( '/reputation/reports', array( 'per_page' => 10 ), null, $error );
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Reputation reports', 'llm-pulse' ),
			function () use ( $reports, $error ) {
				if ( $error ) {
					\LLMPulse\Support\Errors::render( $error, true );
					return;
				}
				$rows = self::rows( $reports );
				foreach ( $rows as $r ) {
					if ( in_array( isset( $r['status'] ) ? $r['status'] : '', array( 'pending', 'processing' ), true ) ) {
						View::render_poller( '/status/reputation/' . rawurlencode( $r['id'] ), __( 'Building the reputation report…', 'llm-pulse' ) );
						break;
					}
				}
				View::table(
					array(
						'id'     => array( 'label' => __( 'Report', 'llm-pulse' ), 'render' => static function ( $r ) { return '<a href="' . esc_url( View::page_url( 'insights', array( 'tab' => 'reputation', 'report' => $r['id'] ) ) ) . '">' . esc_html( Format::date( isset( $r['created_at'] ) ? $r['created_at'] : '' ) ) . '</a>'; } ),
						'status' => array( 'label' => __( 'Status', 'llm-pulse' ), 'render' => static function ( $r ) { return View::status( $r['status'] ); } ),
					),
					$rows,
					array( 'empty' => __( 'No reputation reports yet.', 'llm-pulse' ) )
				);
				if ( Capabilities::can_manage() ) {
					View::render_action_form( 'reputation_create', array(), __( 'Run a reputation report', 'llm-pulse' ), array( 'class' => 'button button-primary' ) );
				}
				if ( $this->arg( 'report' ) ) {
					$report = Api::get( '/reputation/reports/' . rawurlencode( $this->arg( 'report' ) ), array( 'per_page' => 20 ) );
					echo '<h3>' . esc_html__( 'Scores', 'llm-pulse' ) . '</h3>';
					View::table( self::score_columns( __( 'Brand', 'llm-pulse' ) ), self::rows( $report ) );
				}
			}
		);
		$this->section(
			__( 'Custom AI studies', 'llm-pulse' ),
			function () {
				$studies = Api::get( '/studies', array( 'per_page' => 20, 'project_id' => false ) );
				$rows    = self::rows( $studies );
				View::table(
					array(
						'name'   => array( 'label' => __( 'Study', 'llm-pulse' ), 'render' => static function ( $r ) { return '<a href="' . esc_url( View::page_url( 'insights', array( 'tab' => 'reputation', 'study' => $r['id'] ) ) ) . '">' . esc_html( ! empty( $r['title'] ) ? $r['title'] : '#' . $r['id'] ) . '</a>'; } ),
						'status' => array( 'label' => __( 'Status', 'llm-pulse' ), 'render' => static function ( $r ) { return View::status( isset( $r['status'] ) ? $r['status'] : 'active' ); } ),
					),
					$rows,
					array( 'empty' => __( 'No custom studies.', 'llm-pulse' ) )
				);
				if ( $this->arg( 'study' ) ) {
					$study = Api::get( '/studies/' . (int) $this->arg( 'study' ) );
					echo '<h3>' . esc_html( isset( $study['title'] ) ? $study['title'] : '' ) . '</h3>';
					// Newest report first.
					$rid = isset( $study['reports'][0]['id'] ) ? (string) $study['reports'][0]['id'] : '';
					if ( '' !== $rid ) {
						$rep = Api::get( '/studies/' . (int) $this->arg( 'study' ) . '/reports/' . rawurlencode( $rid ), array( 'per_page' => 20 ) );
						View::table( self::score_columns( __( 'Subject', 'llm-pulse' ) ), self::rows( $rep ) );
					}
				}
			}
		);
		echo '</div>';
	}

	/**
	 * Custom reports.
	 */
	private function reports() {
		$this->section(
			__( 'Custom reports', 'llm-pulse' ),
			function () {
				$data = Api::get( '/custom_reports', array( 'per_page' => 50 ) );
				View::table(
					array(
						'name'   => array( 'label' => __( 'Report', 'llm-pulse' ), 'render' => static function ( $r ) { return '<a href="' . esc_url( View::page_url( 'insights', array( 'tab' => 'reports', 'report' => $r['id'] ) ) ) . '"><strong>' . esc_html( $r['name'] ) . '</strong></a><br><small>' . esc_html( self::range_label( isset( $r['date_range'] ) ? (array) $r['date_range'] : array() ) ) . '</small>'; } ),
						'sched'  => array( 'label' => __( 'Schedule', 'llm-pulse' ), 'render' => static function ( $r ) { return ! empty( $r['schedule']['enabled'] ) ? View::badge( __( 'Scheduled', 'llm-pulse' ), 'good' ) : '–'; } ),
						'recip'  => array( 'label' => __( 'Recipients', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['recipients_count'] ) ); } ),
						'last'   => array( 'label' => __( 'Last sent', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( Format::ago( isset( $r['last_sent_at'] ) ? $r['last_sent_at'] : '' ) ); } ),
						'send'   => array( 'label' => '', 'render' => static function ( $r ) { return Capabilities::can_manage() && ! empty( $r['published'] ) ? View::action_form( 'report_send', array( 'id' => $r['id'] ), __( 'Send now', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button button-small' ) ) : ''; } ),
					),
					self::rows( $data ),
					array( 'empty' => __( 'No custom reports. Build them in LLM Pulse.', 'llm-pulse' ) )
				);
				if ( $this->arg( 'report' ) ) {
					$report  = Api::get( '/custom_reports/' . (int) $this->arg( 'report' ) );
					$widgets = isset( $report['widgets'] ) ? (array) $report['widgets'] : array();
					echo '<h3>' . esc_html( isset( $report['name'] ) ? $report['name'] : '' ) . '</h3>';
					foreach ( $widgets as $w ) {
						echo '<div class="llmpulse-item"><h3>' . esc_html( isset( $w['label'] ) ? $w['label'] : ( isset( $w['key'] ) ? $w['key'] : '' ) ) . '</h3>';
						$data = isset( $w['data'] ) ? $w['data'] : null;
						if ( is_array( $data ) ) {
							echo '<div class="llmpulse-result">' . wp_kses_post( \LLMPulse\Content\Importer::generic_blocks( $data ) ) . '</div>';
						}
						echo '</div>';
					}
				}
			}
		);
	}

	/**
	 * Columns of a reputation or study score table: one row per subject,
	 * criterion (dimension) and attribute.
	 *
	 * @param string $subject Label of the subject column.
	 * @return array
	 */
	private static function score_columns( $subject ) {
		return array(
			'brand' => array( 'label' => $subject, 'render' => static function ( $r ) { return esc_html( isset( $r['brand'] ) ? (string) $r['brand'] : '' ); } ),
			'dim'   => array( 'label' => __( 'Dimension', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( isset( $r['dimension_name'] ) ? (string) $r['dimension_name'] : '' ) . ( ! empty( $r['attribute_name'] ) ? '<br><small>' . esc_html( $r['attribute_name'] ) . '</small>' : '' ); } ),
			'score' => array( 'label' => __( 'Score', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( isset( $r['score'] ) ? $r['score'] : null, 1 ) ); } ),
		);
	}

	/**
	 * Period of a custom report in the list (the list sends its type and
	 * days, not the label the report page shows).
	 *
	 * @param array $range date_range.
	 * @return string
	 */
	private static function range_label( array $range ) {
		$type = isset( $range['type'] ) ? $range['type'] : '';
		if ( 'rolling' === $type ) {
			$labels = array(
				7   => __( 'Last 7 days', 'llm-pulse' ),
				30  => __( 'Last 30 days', 'llm-pulse' ),
				90  => __( 'Last 90 days', 'llm-pulse' ),
				365 => __( 'Last 12 months', 'llm-pulse' ),
			);
			$days   = isset( $range['range_days'] ) ? (int) $range['range_days'] : 0;
			return isset( $labels[ $days ] ) ? $labels[ $days ] : '';
		}
		if ( 'custom' === $type ) {
			return empty( $range['custom_from'] ) || empty( $range['custom_to'] ) ? __( 'Custom dates', 'llm-pulse' ) : Format::date( $range['custom_from'] ) . ' - ' . Format::date( $range['custom_to'] );
		}
		return '';
	}

	/**
	 * Sends a custom report.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function report_send( array $post ) {
		$r = Api::post( '/custom_reports/' . Actions::int( $post, 'id' ) . '/send', array( 'project_id' => Api::pid() ) );
		/* translators: %s: recipients. */
		Notices::flash( 'success', sprintf( _n( 'Report sent to %s recipient.', 'Report sent to %s recipients.', isset( $r['recipients_count'] ) ? (int) $r['recipients_count'] : 0, 'llm-pulse' ), number_format_i18n( isset( $r['recipients_count'] ) ? (int) $r['recipients_count'] : 0 ) ) );
		return null;
	}

	/**
	 * Starts a reputation report.
	 *
	 * @return null
	 */
	public static function reputation_create() {
		Api::post( '/reputation/reports', array( 'project_id' => Api::pid() ) );
		Notices::flash( 'success', __( 'Reputation report started.', 'llm-pulse' ) );
		return null;
	}
}
