<?php
/**
 * Technical GEO: the analysis bundle (agent readiness, crawlability, schema,
 * content readiness, discoverability, site structure, robots.txt, llms.txt,
 * AI visibility), llms.txt served by WordPress, and AI crawler rules.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Actions;
use LLMPulse\Admin\Notices;
use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Seo\LlmsTxt;
use LLMPulse\Seo\Robots;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Markdown;
use LLMPulse\Support\Settings;
use LLMPulse\Tracking\BotTracker;
use LLMPulse\Tracking\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Technical GEO page.
 */
final class TechnicalGeo extends Page {

	/**
	 * Statuses a report ends in. Every other one (pending, fetching, crawling,
	 * probing, rendering, analyzing, generating, processing) means it runs.
	 */
	const FINAL_STATUSES = array( 'completed', 'failed', 'insufficient_data' );

	/** @inheritDoc */
	public function slug() {
		return 'technical-geo';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Technical GEO', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function tabs() {
		if ( $this->arg( 'report' ) ) {
			return array();
		}
		return array();
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/tools' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$m = Capabilities::MANAGE;
		return array(
			'tech_run'          => array( Capabilities::WRITE, array( __CLASS__, 'run' ), array( 'url' => 'url' ) ),
			'llms_mode'         => array( $m, array( __CLASS__, 'mode' ) ),
			'llms_sync'         => array( $m, array( __CLASS__, 'sync' ) ),
			'llms_save'         => array( $m, array( __CLASS__, 'save' ), array( 'main' => 'plain', 'full' => 'plain' ) ),
			'llms_revert'       => array( $m, array( __CLASS__, 'revert' ) ),
			'robots_save'       => array( $m, array( __CLASS__, 'robots_save' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		if ( $this->arg( 'report' ) ) {
			$this->report( (int) $this->arg( 'report' ), sanitize_key( $this->arg( 'type' ) ) );
			return;
		}
		$this->reports();
	}

	/**
	 * Latest report of each type, and the run form.
	 */
	private function reports() {
		// Read the newest report of each type first, so the poller below only
		// waits for reports that are really still running (no reload loop).
		$latest = array();
		foreach ( array_keys( I18n::report_types() ) as $type ) {
			$list = Api::try_get( '/technical_geo_reports', array( 'report_type' => $type, 'per_page' => 1 ) );
			$row  = isset( $list['data'][0] ) ? $list['data'][0] : null;
			if ( $row && in_array( $row['status'], self::FINAL_STATUSES, true ) ) {
				set_transient( 'llmpulse_tech_done_' . (int) $row['id'], 1, HOUR_IN_SECONDS );
			}
			$latest[ $type ] = $row;
		}
		$pending = get_option( 'llmpulse_tech_batch', array() );
		if ( is_array( $pending ) && ! empty( $pending['report_ids'] ) && time() - (int) $pending['time'] < HOUR_IN_SECONDS ) {
			foreach ( $pending['report_ids'] as $type => $rid ) {
				$state = get_transient( 'llmpulse_tech_done_' . $rid );
				if ( ! $state ) {
					/* translators: %s: report type. */
					View::render_poller( '/status/report/' . rawurlencode( $type ) . '/' . (int) $rid, sprintf( __( 'Running %s…', 'llm-pulse' ), isset( I18n::report_types()[ $type ] ) ? I18n::report_types()[ $type ] : $type ) );
					echo ' ';
					break;
				}
			}
		}
		$this->section(
			__( 'Your technical GEO scores', 'llm-pulse' ),
			static function () use ( &$latest ) {
				echo '<div class="llmpulse-scores">';
				foreach ( I18n::report_types() as $type => $label ) {
					$row             = $latest[ $type ];
					$score           = $row && isset( $row['overall_score'] ) ? $row['overall_score'] : null;
					$link            = $row ? View::page_url( 'technical-geo', array( 'report' => $row['id'], 'type' => $type ) ) : '';
					echo '<a class="llmpulse-score-link" href="' . esc_url( $link ? $link : '#' ) . '" data-report-type="' . esc_attr( $type ) . '">';
					View::render_score( 'llms_txt' === $type ? null : $score, '', $label );
					echo '</a>';
				}
				echo '</div>';
			}
		);
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Latest reports', 'llm-pulse' ),
			static function () use ( &$latest ) {
				$rows = array();
				foreach ( $latest as $type => $row ) {
					if ( $row ) {
						$row['type'] = $type;
						$rows[]      = $row;
					}
				}
				View::table(
					array(
						'type'   => array(
							'label'  => __( 'Report', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return '<a href="' . esc_url( View::page_url( 'technical-geo', array( 'report' => $r['id'], 'type' => $r['type'] ) ) ) . '">' . esc_html( I18n::report_types()[ $r['type'] ] ) . '</a>';
							},
						),
						'target' => array(
							'label'  => __( 'URL', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( isset( $r['url'] ) && $r['url'] ? $r['url'] : ( isset( $r['domain'] ) ? $r['domain'] : '' ) );
							},
						),
						'status' => array(
							'label'  => __( 'Status', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::status( $r['status'] );
							},
						),
						'date'   => array(
							'label'  => __( 'Date', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::date( isset( $r['created_at'] ) ? $r['created_at'] : '' ) );
							},
						),
					),
					$rows,
					array( 'empty' => __( 'No technical GEO report yet. Run the analysis.', 'llm-pulse' ) )
				);
			}
		);
		if ( Capabilities::can_write() ) {
			$this->section(
				__( 'Run the technical GEO analysis', 'llm-pulse' ),
				static function () {
					echo '<p>' . esc_html__( 'Nine reports in one run: how AI agents and crawlers read, understand and can cite this URL. Takes 3 to 10 minutes and uses 9 daily report units.', 'llm-pulse' ) . '</p>';
					View::form_start( 'tech_run', array( 'id' => 'llmpulse-tech-run' ) );
					View::field( __( 'URL to analyze', 'llm-pulse' ), '<input type="url" name="url" value="' . esc_attr( home_url( '/' ) ) . '" class="large-text" required />' );
					$langs = array( 'auto' => __( 'Language of the site', 'llm-pulse' ) );
					foreach ( I18n::site_languages() as $l ) {
						$langs[ $l ] = I18n::language( $l );
					}
					View::field( __( 'Language of the llms.txt files', 'llm-pulse' ), View::select( 'output_language_code', $langs, 'auto' ) );
					View::form_end( __( 'Run analysis', 'llm-pulse' ) );
				}
			);
		}
		echo '</div>';
	}

	/**
	 * One report.
	 *
	 * @param int    $id   Report id.
	 * @param string $type Report type.
	 */
	private function report( $id, $type ) {
		if ( ! isset( I18n::report_types()[ $type ] ) ) {
			$type = 'agent_readiness';
		}
		echo '<p><a href="' . esc_url( View::page_url( 'technical-geo' ) ) . '">← ' . esc_html__( 'All reports', 'llm-pulse' ) . '</a></p>';
		$r = Api::get( '/technical_geo_reports/' . $id, array( 'report_type' => $type ) );
		$this->section(
			I18n::report_types()[ $type ],
			static function () use ( $r, $id, $type ) {
				echo '<div class="llmpulse-meta-list">';
				View::render_status( $r['status'] );
				echo '<span>' . esc_html( isset( $r['url'] ) && $r['url'] ? $r['url'] : ( isset( $r['domain'] ) ? $r['domain'] : '' ) ) . '</span>';
				View::render_external( isset( $r['app_url'] ) ? $r['app_url'] : '', __( 'Open in LLM Pulse', 'llm-pulse' ) );
				echo '</div>';
				if ( empty( $r['result_available'] ) ) {
					if ( ! in_array( $r['status'], self::FINAL_STATUSES, true ) ) {
						View::render_poller( '/status/report/' . rawurlencode( $type ) . '/' . (int) $id, __( 'The report is running…', 'llm-pulse' ) );
					}
					if ( ! empty( $r['error_message'] ) ) {
						echo '<p>' . esc_html( $r['error_message'] ) . '</p>';
					}
					return;
				}
				$d = isset( $r['result_data'] ) ? $r['result_data'] : array();
				if ( isset( $r['overall_score'] ) && null !== $r['overall_score'] ) {
					echo '<div class="llmpulse-scores">';
					View::render_score( $r['overall_score'], isset( $d['grade'] ) ? $d['grade'] : '', __( 'Overall', 'llm-pulse' ) );
					// AI Agent Readiness scores dimensions; the page reports score categories. Both are { score, label, weight }.
					$parts = isset( $d['dimension_scores'] ) && is_array( $d['dimension_scores'] ) ? $d['dimension_scores'] : ( isset( $d['category_scores'] ) && is_array( $d['category_scores'] ) ? $d['category_scores'] : array() );
					foreach ( $parts as $key => $part ) {
						if ( ! is_array( $part ) ) {
							continue;
						}
						$value = isset( $part['score'] ) && is_numeric( $part['score'] ) ? $part['score'] : null;
						View::render_score( $value, '', ! empty( $part['label'] ) ? (string) $part['label'] : ucfirst( str_replace( '_', ' ', (string) $key ) ) );
					}
					echo '</div>';
				}
				if ( ! empty( $d['checks'] ) && is_array( $d['checks'] ) ) {
					View::table(
						array(
							'status' => array(
								'label'  => __( 'Result', 'llm-pulse' ),
								'render' => static function ( $c ) {
									return View::status( isset( $c['status'] ) ? $c['status'] : 'info' );
								},
							),
							'title'  => array(
								'label'  => __( 'Check', 'llm-pulse' ),
								'render' => static function ( $c ) {
									$title = isset( $c['label'] ) ? $c['label'] : ( isset( $c['key'] ) ? $c['key'] : '' );
									$desc  = isset( $c['detail'] ) && is_string( $c['detail'] ) ? $c['detail'] : '';
									return '<strong>' . esc_html( (string) $title ) . '</strong>' . ( $desc ? '<br><span class="description">' . esc_html( $desc ) . '</span>' : '' );
								},
							),
						),
						$d['checks']
					);
				}
				if ( ! empty( $d['recommendations'] ) && is_array( $d['recommendations'] ) ) {
					echo '<h3>' . esc_html__( 'How to improve', 'llm-pulse' ) . '</h3><ol>';
					foreach ( $d['recommendations'] as $rec ) {
						echo '<li>' . esc_html( is_array( $rec ) ? ( isset( $rec['title'] ) ? $rec['title'] . ( ! empty( $rec['message'] ) ? ': ' . $rec['message'] : '' ) : wp_json_encode( $rec ) ) : (string) $rec ) . '</li>';
					}
					echo '</ol>';
				}
				if ( 'llms_txt' === $type && ! empty( $d['llms_txt_content'] ) ) {
					echo '<h3>llms.txt</h3><textarea class="llmpulse-code" rows="14" readonly>' . esc_textarea( $d['llms_txt_content'] ) . '</textarea>';
					if ( Capabilities::can_manage() ) {
						View::render_action_form( 'llms_sync', array( 'report_id' => $id ), __( 'Serve this llms.txt on my site', 'llm-pulse' ), array( 'class' => 'button button-primary' ) );
					}
				}
				if ( 'robots_txt' === $type && ! empty( $d['content_signals'] ) ) {
					echo '<h3>' . esc_html__( 'Content signals', 'llm-pulse' ) . '</h3><ul>';
					foreach ( $d['content_signals'] as $sig ) {
						echo '<li>' . esc_html( wp_json_encode( $sig ) ) . '</li>';
					}
					echo '</ul>';
				}
				$rest = array_diff_key( $d, array_flip( array( 'overall_score', 'grade', 'dimension_scores', 'category_scores', 'checks', 'recommendations', 'llms_txt_content', 'llms_full_txt_content', 'original_llms_txt_content', 'original_llms_full_txt_content', 'crawl_data', 'metadata', 'content_version', 'manually_edited_at', 'content_signals', 'content_signal_rules' ) ) );
				if ( $rest ) {
					echo '<details><summary>' . esc_html__( 'All details', 'llm-pulse' ) . '</summary><div class="llmpulse-result">' . wp_kses_post( \LLMPulse\Content\Importer::generic_blocks( $rest ) ) . '</div></details>';
				}
			}
		);
	}

	/**
	 * llms.txt management (shown in the SEO page).
	 */
	public function llms_panel() {
		$mode  = Settings::get( 'llms_txt_mode', 'off' );
		$state = LlmsTxt::state();
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'llms.txt on this site', 'llm-pulse' ),
			static function () use ( $mode, $state ) {
				if ( LlmsTxt::physical_file_exists() ) {
					echo '<div class="llmpulse-error llmpulse-error--warning"><p>' . esc_html__( 'A static llms.txt file in the WordPress folder overrides what LLM Pulse serves. Delete or rename it to use these settings.', 'llm-pulse' ) . '</p></div>';
				}
				$urls = LlmsTxt::urls();
				if ( 'off' !== $mode ) {
					echo '<p>';
					View::render_badge( __( 'Live', 'llm-pulse' ), 'good' );
					echo ' <a href="' . esc_url( $urls['main'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $urls['main'] ) . '</a> · <a href="' . esc_url( $urls['full'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $urls['full'] ) . '</a></p>';
					/* translators: 1: source, 2: time ago. */
					echo '<p class="description">' . esc_html( sprintf( __( 'Source: %1$s. Updated %2$s.', 'llm-pulse' ), LlmsTxt::source(), isset( $state['updated_at'] ) ? Format::ago( $state['updated_at'] ) : '–' ) );
					if ( ! empty( $state['edited'] ) ) {
						echo ' ';
						View::render_badge( __( 'Edited by hand', 'llm-pulse' ), 'info' );
					}
					echo '</p>';
				}
				if ( ! Capabilities::can_manage() ) {
					return;
				}
				View::form_start( 'llms_save', array( 'id' => 'llmpulse-llms-edit' ) );
				View::field( 'llms.txt', '<textarea name="main" rows="14" class="llmpulse-code">' . esc_textarea( LlmsTxt::content( 'main' ) ) . '</textarea>' );
				View::field( 'llms-full.txt', '<textarea name="full" rows="10" class="llmpulse-code">' . esc_textarea( LlmsTxt::content( 'full' ) ) . '</textarea>' );
				View::form_end( 'llmpulse' === LlmsTxt::source() ? __( 'Save here and in LLM Pulse', 'llm-pulse' ) : __( 'Save', 'llm-pulse' ) );
				if ( 'llmpulse' === LlmsTxt::source() && ! empty( $state['edited'] ) ) {
					View::render_action_form( 'llms_revert', array(), __( 'Restore the generated files', 'llm-pulse' ), array( 'class' => 'button-link', 'confirm' => __( 'Discard the manual edits of llms.txt?', 'llm-pulse' ) ) );
				}
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'Where it comes from', 'llm-pulse' ),
			static function () use ( $mode ) {
				if ( ! Capabilities::can_manage() ) {
					return;
				}
				View::form_start( 'llms_mode', array( 'id' => 'llmpulse-llms-mode' ) );
				$modes = array(
					'off'      => __( 'Off: do not serve llms.txt', 'llm-pulse' ),
					'llmpulse' => __( 'LLM Pulse report (recommended): written from a crawl of your site and kept in sync daily', 'llm-pulse' ),
					'local'    => __( 'Generated by WordPress from your pages, posts and products', 'llm-pulse' ),
				);
				if ( ! Settings::is_connected() ) {
					unset( $modes['llmpulse'] );
				}
				foreach ( $modes as $key => $label ) {
					echo '<p><label><input type="radio" name="mode" value="' . esc_attr( $key ) . '"' . checked( $mode, $key, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
				}
				if ( ! Settings::is_connected() ) {
					View::form_end( __( 'Save', 'llm-pulse' ), 'button' );
					return;
				}
				$reports = Api::try_get( '/technical_geo_reports', array( 'report_type' => 'llms_txt', 'per_page' => 10 ) );
				$options = array( '0' => __( 'Latest completed report', 'llm-pulse' ) );
				foreach ( self::rows( $reports ) as $r ) {
					if ( 'completed' === $r['status'] ) {
						$options[ $r['id'] ] = Format::date( $r['created_at'] ) . ' · ' . ( isset( $r['domain'] ) ? $r['domain'] : '' );
					}
				}
				View::field( __( 'LLM Pulse report', 'llm-pulse' ), View::select( 'report_id', $options, (string) Settings::get( 'llms_txt_report_id', 0 ) ) );
				View::form_end( __( 'Save', 'llm-pulse' ), 'button' );
				if ( 1 === count( $options ) ) {
					echo '<p class="description">' . esc_html__( 'No llms.txt report yet: run the technical GEO analysis to create one.', 'llm-pulse' ) . '</p>';
				}
			}
		);
		echo '</div>';
	}

	/**
	 * AI crawler rules (shown in the SEO page).
	 */
	public function robots_panel() {
		$rules   = (array) Settings::get( 'robots_rules', array() );
		$stats   = BotTracker::stats( 30 );
		$hits    = array();
		foreach ( $stats['by_bot'] as $row ) {
			$hits[ $row['bot'] ] = (int) $row['hits'];
		}
		$catalog = Api::try_get( '/dimensions/agent_bots' );
		$desc    = array();
		// Matched by name: LLM Pulse's slugs use underscores (oai_searchbot), this site's crawler keys hyphens.
		foreach ( isset( $catalog['bots'] ) ? $catalog['bots'] : array() as $b ) {
			if ( isset( $b['name'] ) ) {
				$desc[ strtolower( (string) $b['name'] ) ] = isset( $b['description'] ) ? (string) $b['description'] : '';
			}
		}
		$this->section(
			__( 'Which AI crawlers may read your site', 'llm-pulse' ),
			static function () use ( $rules, $hits, $desc ) {
				echo '<p>' . esc_html__( 'Blocking a crawler keeps your content out of that company\'s models or AI search, and usually out of its answers. Live-fetch agents read a page when a person asks the assistant about it.', 'llm-pulse' ) . '</p>';
				View::form_start( 'robots_save', array( 'id' => 'llmpulse-robots' ) );
				$rows = array();
				foreach ( Bots::crawlers() as $slug => $bot ) {
					$rows[] = array(
						'slug'     => $slug,
						'name'     => $bot[0],
						'company'  => Bots::company_name( $bot[1] ),
						'category' => Bots::category_label( $bot[2] ),
						'hits'     => isset( $hits[ $slug ] ) ? $hits[ $slug ] : 0,
						'rule'     => isset( $rules[ $slug ] ) ? $rules[ $slug ] : '',
						'desc'     => isset( $desc[ strtolower( $bot[0] ) ] ) ? $desc[ strtolower( $bot[0] ) ] : '',
					);
				}
				View::table(
					array(
						'name'     => array(
							'label'  => __( 'Crawler', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return '<strong>' . esc_html( $r['name'] ) . '</strong> <small>' . esc_html( $r['company'] ) . '</small>' . ( $r['desc'] ? '<br><span class="description">' . esc_html( $r['desc'] ) . '</span>' : '' );
							},
						),
						'category' => array( 'label' => __( 'Purpose', 'llm-pulse' ) ),
						'hits'     => array(
							'label'   => __( 'Visits (30 days)', 'llm-pulse' ),
							'numeric' => true,
						),
						'rule'     => array(
							'label'  => __( 'Rule', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::select(
									'rules[' . $r['slug'] . ']',
									array(
										''         => __( 'No rule (default)', 'llm-pulse' ),
										'allow'    => __( 'Allow', 'llm-pulse' ),
										'disallow' => __( 'Block', 'llm-pulse' ),
									),
									$r['rule'],
									array( 'aria-label' => $r['name'] )
								);
							},
						),
					),
					$rows
				);
				View::form_end( __( 'Save rules', 'llm-pulse' ) );
				$block = Robots::rules_block();
				if ( $block ) {
					echo '<h3>' . esc_html__( 'Added to robots.txt', 'llm-pulse' ) . '</h3><pre class="llmpulse-code">' . esc_html( $block ) . '</pre>';
				}
				echo '<p><a href="' . esc_url( home_url( '/robots.txt' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View robots.txt', 'llm-pulse' ) . '</a></p>';
			}
		);
	}

	/**
	 * Runs the bundle.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function run( array $post ) {
		$url  = esc_url_raw( isset( $post['url'] ) ? (string) $post['url'] : home_url( '/' ) );
		$lang = sanitize_key( Actions::text( $post, 'output_language_code' ) );
		$body = array(
			'project_id' => Api::pid(),
			'url'        => $url ? $url : home_url( '/' ),
		);
		if ( $lang ) {
			$body['output_language_code'] = $lang;
		}
		$result = Api::post( '/technical_geo_reports', $body );
		update_option(
			'llmpulse_tech_batch',
			array(
				'time'       => time(),
				'batch_id'   => isset( $result['batch_id'] ) ? $result['batch_id'] : 0,
				'report_ids' => isset( $result['report_ids'] ) ? $result['report_ids'] : array(),
			),
			false
		);
		$created = isset( $result['created_reports'] ) ? count( (array) $result['created_reports'] ) : 0;
		/* translators: %d: reports. */
		Notices::flash( 'success', sprintf( _n( 'Analysis started: %d report is running.', 'Analysis started: %d reports are running.', $created, 'llm-pulse' ), $created ) );
		return View::page_url( 'technical-geo' );
	}

	/**
	 * Saves the llms.txt mode.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function mode( array $post ) {
		$mode = sanitize_key( Actions::text( $post, 'mode' ) );
		$mode = in_array( $mode, array( 'off', 'llmpulse', 'local' ), true ) ? $mode : 'off';
		Settings::update(
			array(
				'llms_txt_mode'      => $mode,
				'llms_txt_report_id' => Actions::int( $post, 'report_id' ),
			)
		);
		if ( 'llmpulse' === $mode ) {
			if ( LlmsTxt::sync( Actions::int( $post, 'report_id' ) ) ) {
				Notices::flash( 'success', __( 'llms.txt is live with the LLM Pulse report.', 'llm-pulse' ) );
			} else {
				Notices::flash( 'warning', __( 'No completed llms.txt report found yet. Run the technical GEO analysis first.', 'llm-pulse' ) );
			}
		} elseif ( 'local' === $mode ) {
			$files = LlmsTxt::generate_local();
			LlmsTxt::store(
				array(
					'main'   => $files['main'],
					'full'   => $files['full'],
					'source' => 'local',
				)
			);
			Notices::flash( 'success', __( 'llms.txt generated from your content and live.', 'llm-pulse' ) );
		} else {
			Notices::flash( 'success', __( 'llms.txt is off.', 'llm-pulse' ) );
		}
		flush_rewrite_rules( false );
		return null;
	}

	/**
	 * Pulls a report's files.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function sync( array $post ) {
		Settings::update( array( 'llms_txt_mode' => 'llmpulse' ) );
		if ( LlmsTxt::sync( Actions::int( $post, 'report_id' ) ) ) {
			Notices::flash( 'success', __( 'llms.txt is live with the LLM Pulse report.', 'llm-pulse' ) );
		} else {
			Notices::flash( 'error', __( 'That report has no llms.txt files yet.', 'llm-pulse' ) );
		}
		return View::page_url( 'seo', array( 'tab' => 'llms' ) );
	}

	/**
	 * Saves edited files (and writes them back to LLM Pulse when they come from a report).
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save( array $post ) {
		$main  = isset( $post['main'] ) ? wp_check_invalid_utf8( (string) $post['main'] ) : '';
		$full  = isset( $post['full'] ) ? wp_check_invalid_utf8( (string) $post['full'] ) : '';
		$main  = str_replace( "\r\n", "\n", wp_strip_all_tags( $main ) );
		$full  = str_replace( "\r\n", "\n", wp_strip_all_tags( $full ) );
		$state = LlmsTxt::state();
		if ( 'llmpulse' === LlmsTxt::source() && ! empty( $state['report_id'] ) ) {
			try {
				$result = Api::patch(
					'/technical_geo_reports/' . (int) $state['report_id'] . '/content',
					array(
						'project_id'      => Api::pid(),
						'report_type'     => 'llms_txt',
						'content_version' => isset( $state['content_version'] ) ? (string) $state['content_version'] : '',
						'edits'           => array_filter(
							array(
								'llms_txt'      => $main,
								'llms_full_txt' => $full,
							)
						),
					)
				);
				$data = isset( $result['result_data'] ) ? $result['result_data'] : array();
				LlmsTxt::store(
					array(
						'main'            => isset( $data['llms_txt_content'] ) ? $data['llms_txt_content'] : $main,
						'full'            => isset( $data['llms_full_txt_content'] ) ? $data['llms_full_txt_content'] : $full,
						'content_version' => isset( $data['content_version'] ) ? $data['content_version'] : '',
						'edited'          => true,
					)
				);
				Notices::flash( 'success', __( 'llms.txt saved here and in LLM Pulse.', 'llm-pulse' ) );
				return null;
			} catch ( ApiError $e ) {
				if ( 'ERR_INVALID_PARAM' === $e->error_code ) {
					LlmsTxt::sync( (int) $state['report_id'] );
					Notices::flash( 'warning', __( 'The report changed in LLM Pulse since you opened it. The latest version is loaded: apply your edits again.', 'llm-pulse' ) );
					return null;
				}
				throw $e;
			}
		}
		LlmsTxt::store(
			array(
				'main'   => $main,
				'full'   => $full,
				'source' => 'custom',
			)
		);
		if ( 'off' === Settings::get( 'llms_txt_mode', 'off' ) ) {
			Settings::update( array( 'llms_txt_mode' => 'local' ) );
		}
		Notices::flash( 'success', __( 'llms.txt saved.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Restores the generated files in LLM Pulse and here.
	 *
	 * @return null
	 */
	public static function revert() {
		$state = LlmsTxt::state();
		if ( empty( $state['report_id'] ) ) {
			return null;
		}
		Api::post(
			'/technical_geo_reports/' . (int) $state['report_id'] . '/revert_content',
			array(
				'project_id'  => Api::pid(),
				'report_type' => 'llms_txt',
			)
		);
		LlmsTxt::sync( (int) $state['report_id'] );
		Notices::flash( 'success', __( 'The generated llms.txt is back.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Saves crawler rules.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function robots_save( array $post ) {
		$rules = array();
		$known = Bots::crawlers();
		foreach ( isset( $post['rules'] ) && is_array( $post['rules'] ) ? $post['rules'] : array() as $slug => $rule ) {
			$slug = sanitize_key( $slug );
			if ( isset( $known[ $slug ] ) && in_array( $rule, array( 'allow', 'disallow' ), true ) ) {
				$rules[ $slug ] = $rule;
			}
		}
		Settings::update( array( 'robots_rules' => $rules ) );
		Notices::flash( 'success', __( 'AI crawler rules saved in robots.txt.', 'llm-pulse' ) );
		return null;
	}
}
