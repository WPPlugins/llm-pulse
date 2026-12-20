<?php
/**
 * Sources: cited domains and URLs (citation intelligence), your own pages,
 * mention share per citing domain, cited URL detail with occurrences and
 * cached content, raw sources, and URL lists.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Actions;
use LLMPulse\Admin\Notices;
use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Content\CitationSync;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Metrics;
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Sources page.
 */
final class Sources extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'sources';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Sources and citations', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function tabs() {
		if ( $this->arg( 'sha' ) || $this->arg( 'list' ) ) {
			return array();
		}
		return array(
			'domains' => __( 'Domains', 'llm-pulse' ),
			'urls'    => __( 'URLs', 'llm-pulse' ),
			'yours'   => __( 'Your pages', 'llm-pulse' ),
			'raw'     => __( 'All sources', 'llm-pulse' ),
			'lists'   => __( 'URL lists', 'llm-pulse' ),
		);
	}

	/** @inheritDoc */
	public function filter_names() {
		if ( $this->arg( 'sha' ) ) {
			return array(); // One cited URL: its numbers do not take the filters.
		}
		if ( $this->arg( 'list' ) ) {
			return array( 'range', 'model' );
		}
		return 'lists' === $this->current_tab() ? array() : array( 'range', 'model', 'country', 'language', 'tag', 'brand_kind' );
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/citations' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$m = Capabilities::MANAGE;
		return array(
			'url_list_create'   => array( $m, array( __CLASS__, 'list_create' ) ),
			'url_list_update'   => array( $m, array( __CLASS__, 'list_update' ) ),
			'url_list_delete'   => array( $m, array( __CLASS__, 'list_delete' ) ),
			'url_list_add'      => array( $m, array( __CLASS__, 'list_add' ) ),
			'url_list_remove'   => array( $m, array( __CLASS__, 'list_remove' ) ),
			'citation_sync_now' => array( Capabilities::WRITE, array( __CLASS__, 'sync_now' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		if ( $this->arg( 'sha' ) ) {
			$this->url_detail( preg_replace( '/[^0-9a-f]/', '', strtolower( $this->arg( 'sha' ) ) ) );
			return;
		}
		if ( $this->arg( 'list' ) ) {
			$this->list_detail( (int) $this->arg( 'list' ) );
			return;
		}
		switch ( $this->current_tab() ) {
			case 'urls':
				$this->groups( 'url' );
				break;
			case 'yours':
				$this->yours();
				break;
			case 'raw':
				$this->raw();
				break;
			case 'lists':
				$this->lists();
				break;
			default:
				$this->domains();
		}
	}

	/**
	 * Source type filter options.
	 *
	 * @return array
	 */
	private function source_types() {
		return array(
			''             => __( 'All sources', 'llm-pulse' ),
			'owned'        => __( 'Your site', 'llm-pulse' ),
			'competitor'   => __( 'Competitors', 'llm-pulse' ),
			'third_party'  => __( 'Third parties', 'llm-pulse' ),
			'social_media' => __( 'Social media', 'llm-pulse' ),
			'ugc'          => __( 'Forums and user content', 'llm-pulse' ),
		);
	}

	/**
	 * Domains with mention share per citing domain.
	 */
	private function domains() {
		$view    = 'host' === $this->arg( 'view' ) ? 'host' : 'domain';
		$type    = $this->arg( 'source_type' );
		$data    = Api::get(
			'/citation_intelligence/groups',
			$this->query_window(
				array_filter(
					array(
						'view'        => $view,
						'order'       => 'total_responses',
						'direction'   => 'desc',
						'per_page'    => 25,
						'page'        => $this->paged(),
						'source_type' => isset( $this->source_types()[ $type ] ) ? $type : '',
					)
				)
			)
		);
		$rows    = self::rows( $data );
		$domains = array_slice( array_map( static function ( $r ) { return isset( $r['key'] ) ? $r['key'] : ''; }, $rows ), 0, 8 );
		if ( $domains && 'domain' === $view ) {
			$this->section(
				__( 'Who gets mentioned when these domains are cited', 'llm-pulse' ),
				function () use ( $domains ) {
					$share = Api::get( '/citation_intelligence/mentions_by_domain', $this->query_window( array( 'domains' => implode( ',', array_filter( $domains ) ) ) ) );
					$rows  = self::rows( $share );
					if ( ! $rows ) {
						View::empty_state( __( 'No data.', 'llm-pulse' ) );
						return;
					}
					$labels = array();
					$actors = array();
					$brand  = array();
					$colors = array();
					foreach ( $rows as $row ) {
						$labels[] = $row['domain'];
						foreach ( isset( $row['actors'] ) ? $row['actors'] : array() as $a ) {
							$is_brand             = isset( $a['type'] ) && 'brand' === $a['type'];
							$colors[ $a['name'] ] = Metrics::actor_color( $is_brand ? array( 'type' => 'project' ) : $a );
							if ( $is_brand ) {
								$brand[ $a['name'] ][ $row['domain'] ] = $a['share'];
							} else {
								$actors[ $a['name'] ][ $row['domain'] ] = $a['share'];
							}
						}
					}
					// Actors come sorted by mentions: the brand goes first, in the brand color.
					$actors   = $brand + $actors;
					$datasets = array();
					foreach ( $actors as $name => $by_domain ) {
						$datasets[] = array(
							'label'           => $name,
							'data'            => array_map(
								static function ( $d ) use ( $by_domain ) {
									return isset( $by_domain[ $d ] ) ? $by_domain[ $d ] : 0;
								},
								$labels
							),
							'backgroundColor' => $colors[ $name ],
						);
					}
					View::chart( 'bar', $labels, $datasets, array( 'stacked' => true, 'horizontal' => true, 'percent' => true, 'height' => 320 ) );
				},
				array( 'subtitle' => __( 'Share of the answers citing each domain that mention you or each competitor.', 'llm-pulse' ) )
			);
		}
		$this->groups_table( $rows, $data, $view );
	}

	/**
	 * Groups table by view.
	 *
	 * @param string $view url|domain|host.
	 */
	private function groups( $view ) {
		$type = $this->arg( 'source_type' );
		$q    = $this->arg( 's' );
		$data = Api::get(
			'/citation_intelligence/groups',
			$this->query_window(
				array_filter(
					array(
						'view'        => $view,
						'order'       => 'total_responses',
						'direction'   => 'desc',
						'per_page'    => 25,
						'page'        => $this->paged(),
						'source_type' => isset( $this->source_types()[ $type ] ) ? $type : '',
						'query'       => $q,
					)
				)
			)
		);
		$this->groups_table( self::rows( $data ), $data, $view );
	}

	/**
	 * Renders a groups table.
	 *
	 * @param array  $rows Rows.
	 * @param array  $data Response.
	 * @param string $view View.
	 */
	private function groups_table( array $rows, array $data, $view ) {
		$this->section(
			'',
			function () use ( $rows, $data, $view ) {
				echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-sources" /><input type="hidden" name="tab" value="' . esc_attr( $this->current_tab() ) . '" />';
				View::render_select( 'source_type', $this->source_types(), $this->arg( 'source_type' ) );
				if ( 'url' !== $view ) {
					View::render_select( 'view', array( 'domain' => __( 'By domain', 'llm-pulse' ), 'host' => __( 'By host', 'llm-pulse' ) ), $view );
				}
				echo '<input type="search" name="s" value="' . esc_attr( $this->arg( 's' ) ) . '" placeholder="' . esc_attr__( 'Search', 'llm-pulse' ) . '" class="llmpulse-search" /> <button class="button">' . esc_html__( 'Filter', 'llm-pulse' ) . '</button></form>';
				View::table(
					array(
						'key'       => array(
							'label'  => 'url' === $view ? __( 'URL', 'llm-pulse' ) : __( 'Domain', 'llm-pulse' ),
							'render' => static function ( $r ) use ( $view ) {
								$key = isset( $r['key'] ) ? $r['key'] : '';
								if ( 'url' === $view ) {
									$sha  = isset( $r['url_sha256'] ) ? $r['url_sha256'] : Url::sha( $key );
									$post = Url::to_post_id( $key );
									return '<a href="' . esc_url( View::page_url( 'sources', array( 'sha' => $sha ) ) ) . '">' . esc_html( Format::excerpt( $key, 90 ) ) . '</a>' . ( $post ? ' ' . View::badge( __( 'Your post', 'llm-pulse' ), 'brand' ) : '' );
								}
								return '<strong>' . esc_html( $key ) . '</strong>' . ( Url::is_own( 'https://' . $key ) ? ' ' . View::badge( __( 'Your site', 'llm-pulse' ), 'brand' ) : '' );
							},
						),
						'responses' => array(
							'label'   => I18n::metric( 'citing_responses' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( $r['total_responses'] ) );
							},
						),
						'rate'      => array(
							'label'   => I18n::metric( 'citation_rate' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return View::bar( (float) $r['citation_rate'] );
							},
						),
						'position'  => array(
							'label'   => __( 'Avg. position', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( isset( $r['avg_citation_position'] ) ? $r['avg_citation_position'] : null, 1 ) );
							},
						),
						'models'    => array(
							'label'  => __( 'AI models', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$out = '';
								foreach ( isset( $r['models'] ) && is_array( $r['models'] ) ? $r['models'] : array() as $model => $count ) {
									if ( (int) $count > 0 && I18n::model_logo( $model ) ) {
										$out .= '<img src="' . esc_url( I18n::model_logo( $model ) ) . '" width="14" height="14" alt="' . esc_attr( I18n::model( $model ) ) . '" title="' . esc_attr( I18n::model( $model ) . ': ' . (int) $count ) . '" /> ';
									}
								}
								return $out;
							},
						),
						'last'      => array(
							'label'  => __( 'Last cited', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::ago( isset( $r['last_seen_at'] ) ? $r['last_seen_at'] : '' ) );
							},
						),
					),
					$rows
				);
				View::pagination( $this->paged(), 25, isset( $data['total'] ) ? $data['total'] : 0, $this->base_url( array( 'source_type' => $this->arg( 'source_type' ), 's' => $this->arg( 's' ), 'view' => $this->arg( 'view' ) ) ) );
			}
		);
	}

	/**
	 * The site's own cited pages, mapped to posts.
	 */
	private function yours() {
		$gap  = 'gap' === $this->arg( 'gap' );
		$data = Api::get(
			'/citation_intelligence/groups',
			$this->query_window(
				array_filter(
					array(
						'view'        => 'url',
						'source_type' => 'owned',
						'order'       => 'total_responses',
						'direction'   => 'desc',
						'per_page'    => 50,
						'content_gap' => $gap ? 'gap' : '',
					)
				)
			)
		);
		$sync = CitationSync::last();
		$this->section(
			__( 'Your pages that AI answers cite', 'llm-pulse' ),
			static function () use ( $data, $gap ) {
				echo '<p><a href="' . esc_url( View::page_url( 'sources', array( 'tab' => 'yours' ) ) ) . '"' . ( $gap ? '' : ' class="current"' ) . '>' . esc_html__( 'All', 'llm-pulse' ) . '</a> | <a href="' . esc_url( View::page_url( 'sources', array( 'tab' => 'yours', 'gap' => 'gap' ) ) ) . '"' . ( $gap ? ' class="current"' : '' ) . '>' . esc_html__( 'Cited but not naming your brand', 'llm-pulse' ) . '</a></p>';
				View::table(
					array(
						'page'      => array(
							'label'  => __( 'Page', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$url  = $r['url'];
								$post = Url::to_post_id( $url );
								$sha  = isset( $r['url_sha256'] ) ? $r['url_sha256'] : Url::sha( $url );
								$name = $post ? get_the_title( $post ) : Format::excerpt( $url, 80 );
								$edit = $post ? ' · <a href="' . esc_url( (string) get_edit_post_link( $post ) ) . '">' . esc_html__( 'Edit', 'llm-pulse' ) . '</a> · <a href="' . esc_url( View::page_url( 'content', array( 'post' => $post ) ) ) . '">' . esc_html__( 'AI insights', 'llm-pulse' ) . '</a>' : ' ' . View::badge( __( 'Not matched to a post', 'llm-pulse' ), 'warn' );
								return '<a href="' . esc_url( View::page_url( 'sources', array( 'sha' => $sha ) ) ) . '"><strong>' . esc_html( $name ) . '</strong></a>' . $edit;
							},
						),
						'responses' => array(
							'label'   => I18n::metric( 'citing_responses' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( $r['total_responses'] ) );
							},
						),
						'rate'      => array(
							'label'   => I18n::metric( 'citation_rate' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return View::bar( (float) $r['citation_rate'] );
							},
						),
						'position'  => array(
							'label'   => __( 'Avg. position', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( isset( $r['avg_citation_position'] ) ? $r['avg_citation_position'] : null, 1 ) );
							},
						),
					),
					self::rows( $data ),
					array( 'empty' => __( 'AI answers have not cited pages of this site in this period.', 'llm-pulse' ) )
				);
			}
		);
		$this->section(
			__( 'Citation sync', 'llm-pulse' ),
			static function () use ( $sync ) {
				if ( ! empty( $sync['time'] ) ) {
					$urls   = isset( $sync['urls'] ) ? (int) $sync['urls'] : 0;
					$mapped = isset( $sync['mapped'] ) ? (int) $sync['mapped'] : 0;
					/* translators: 1: when, 2: number of URLs. */
					$line = sprintf( _n( 'Last sync %1$s: %2$s cited URL.', 'Last sync %1$s: %2$s cited URLs.', $urls, 'llm-pulse' ), Format::ago( $sync['time'] ), number_format_i18n( $urls ) );
					/* translators: %s: number of URLs. */
					$line .= ' ' . sprintf( _n( '%s URL matched to a post.', '%s URLs matched to posts.', $mapped, 'llm-pulse' ), number_format_i18n( $mapped ) );
					$line .= ' ' . __( 'The Posts, Pages and Products lists show these counts.', 'llm-pulse' );
					echo '<p>' . esc_html( $line ) . '</p>';
				}
				View::render_action_form( 'citation_sync_now', array(), __( 'Sync now', 'llm-pulse' ) );
			}
		);
	}

	/**
	 * Raw source records.
	 */
	private function raw() {
		$type = $this->arg( 'source_type' );
		$this->section(
			'',
			function () use ( $type ) {
				$page  = $this->paged();
				$query = $this->query( array( 'page' => $page, 'per_page' => 25 ) );
				if ( in_array( $type, array( 'owned', 'competitor', 'third_party' ), true ) ) {
					$query['source_type'] = $type;
				}
				echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-sources" /><input type="hidden" name="tab" value="raw" />';
				View::render_select( 'source_type', array( '' => __( 'All sources', 'llm-pulse' ), 'owned' => __( 'Your site', 'llm-pulse' ), 'competitor' => __( 'Competitors', 'llm-pulse' ), 'third_party' => __( 'Third parties', 'llm-pulse' ) ), $type );
				echo ' <button class="button">' . esc_html__( 'Filter', 'llm-pulse' ) . '</button></form>';
				$data = Api::get( '/dimensions/sources', $query );
				View::table(
					array(
						'url'    => array(
							'label'  => __( 'URL', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return '<a href="' . esc_url( View::page_url( 'sources', array( 'sha' => $r['url_sha256'] ) ) ) . '">' . esc_html( Format::excerpt( $r['url'], 90 ) ) . '</a>';
							},
						),
						'type'   => array(
							'label'  => __( 'Type', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::badge( I18n::status( $r['source_type'] ), 'owned' === $r['source_type'] ? 'brand' : ( 'competitor' === $r['source_type'] ? 'warn' : 'neutral' ) );
							},
						),
						'pos'    => array(
							'label'   => __( 'Position', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( $r['position'] ? (string) $r['position'] : '–' );
							},
						),
						'answer' => array(
							'label'  => __( 'Answer', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return '<a href="' . esc_url( View::page_url( 'answers', array( 'answer' => $r['prompt_execution_id'] ) ) ) . '">#' . esc_html( $r['prompt_execution_id'] ) . '</a>';
							},
						),
						'date'   => array(
							'label'  => __( 'Date', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::date( $r['created_at'] ) );
							},
						),
					),
					self::rows( $data )
				);
				View::pagination( $page, 25, isset( $data['total'] ) ? $data['total'] : 0, $this->base_url( array( 'source_type' => $type ) ) );
			}
		);
	}

	/**
	 * One cited URL.
	 *
	 * @param string $sha url_sha256.
	 */
	private function url_detail( $sha ) {
		echo '<p><a href="' . esc_url( View::page_url( 'sources', array( 'tab' => 'urls' ) ) ) . '">← ' . esc_html__( 'All URLs', 'llm-pulse' ) . '</a></p>';
		$d    = Api::get( '/citation_intelligence/urls/' . $sha, array( 'include_series' => 'true' ) );
		$post = Url::to_post_id( isset( $d['url'] ) ? $d['url'] : '' );
		$this->section(
			isset( $d['url'] ) ? $d['url'] : $sha,
			static function () use ( $d, $post ) {
				$s = isset( $d['stats'] ) ? $d['stats'] : array();
				echo '<div class="llmpulse-kpis">';
				View::kpi( I18n::metric( 'citing_responses' ), Format::number( isset( $s['total_responses'] ) ? $s['total_responses'] : 0 ) );
				View::kpi( I18n::metric( 'citations' ), Format::number( isset( $s['total_citations'] ) ? $s['total_citations'] : 0 ) );
				View::kpi( I18n::metric( 'citation_rate' ), Format::percent( isset( $s['citation_rate'] ) ? $s['citation_rate'] : null ) );
				View::kpi( __( 'Avg. position', 'llm-pulse' ), Format::number( isset( $s['avg_citation_position'] ) ? $s['avg_citation_position'] : null, 1 ) );
				echo '</div>';
				if ( $post ) {
					echo '<p>';
					View::render_badge( __( 'Your post', 'llm-pulse' ), 'brand' );
					echo ' <a href="' . esc_url( (string) get_edit_post_link( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a></p>';
				}
				if ( ! empty( $d['citation_series']['data'] ) ) {
					$labels = wp_list_pluck( $d['citation_series']['data'], 'date' );
					$values = wp_list_pluck( $d['citation_series']['data'], 'value' );
					View::chart( 'bar', $labels, array( array( 'label' => I18n::metric( 'citing_responses' ), 'data' => $values ) ), array( 'height' => 200 ) );
				}
				$pm = isset( $d['page_details']['page_mentions'] ) ? $d['page_details']['page_mentions'] : array();
				if ( $pm ) {
					echo '<h3>' . esc_html__( 'What the cited page says', 'llm-pulse' ) . '</h3>';
					if ( isset( $pm['brand_mentioned'] ) && null !== $pm['brand_mentioned'] ) {
						echo '<p>';
						if ( $pm['brand_mentioned'] ) {
							View::render_badge( __( 'Names your brand', 'llm-pulse' ), 'good' );
						} else {
							View::render_badge( __( 'Does not name your brand', 'llm-pulse' ), 'bad' );
						}
						echo ' ';
						if ( ! empty( $pm['competitor_mentioned'] ) ) {
							View::render_badge( __( 'Names competitors', 'llm-pulse' ), 'warn' );
						}
						echo '</p>';
					}
					$quotes = array_filter(
						isset( $pm['mentions'] ) ? (array) $pm['mentions'] : array(),
						static function ( $m ) {
							return is_array( $m ) && isset( $m['actor_type'] ) && 'project' === $m['actor_type'] && ! empty( $m['snippet'] ) && is_string( $m['snippet'] );
						}
					);
					foreach ( array_slice( $quotes, 0, 3 ) as $m ) {
						echo '<blockquote>' . esc_html( \LLMPulse\Support\Markdown::plain( $m['snippet'] ) ) . '</blockquote>';
					}
				}
			}
		);
		$this->section(
			__( 'Answers citing this URL', 'llm-pulse' ),
			static function () use ( $sha ) {
				$occ = Api::get( '/citation_intelligence/urls/' . $sha . '/occurrences', array( 'per_page' => 20 ) );
				View::table(
					array(
						'prompt' => array(
							'label'  => __( 'Prompt', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return '<a href="' . esc_url( View::page_url( 'answers', array( 'answer' => $r['answer_id'] ) ) ) . '">' . esc_html( $r['prompt_text'] ) . '</a><br><span class="description">' . esc_html( Format::excerpt( isset( $r['response_excerpt'] ) ? $r['response_excerpt'] : '', 160 ) ) . '</span>';
							},
						),
						'model'  => array(
							'label'  => __( 'AI model', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::model( $r['model'] );
							},
						),
						'pos'    => array(
							'label'   => __( 'Position', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( isset( $r['citation_position'] ) && $r['citation_position'] ? (string) $r['citation_position'] : '–' );
							},
						),
						'date'   => array(
							'label'  => __( 'Date', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::date( $r['executed_at'] ) );
							},
						),
					),
					self::rows( $occ )
				);
			}
		);
		$this->section(
			__( 'Cached copy of the page', 'llm-pulse' ),
			static function () use ( $sha ) {
				$content = Api::get( '/citation_intelligence/urls/' . $sha . '/content' );
				$pd      = isset( $content['page_details'] ) ? $content['page_details'] : array();
				$text    = isset( $pd['content']['text'] ) && is_string( $pd['content']['text'] ) ? $pd['content']['text'] : '';
				if ( ! $text ) {
					View::empty_state( __( 'LLM Pulse has no readable copy of this page.', 'llm-pulse' ) );
					return;
				}
				echo '<details><summary>' . esc_html__( 'Show the text AI models read', 'llm-pulse' ) . '</summary><div class="llmpulse-answer">' . nl2br( esc_html( Format::excerpt( $text, 6000 ) ) ) . '</div></details>';
			}
		);
	}

	/**
	 * URL lists.
	 */
	private function lists() {
		$this->section(
			__( 'URL lists', 'llm-pulse' ),
			function () {
				$data = Api::get( '/url_lists', $this->query_window( array(), array( 'brand_kind', 'tag', 'country', 'language' ) ) );
				View::table(
					array(
						'name'    => array(
							'label'  => __( 'List', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return '<a href="' . esc_url( View::page_url( 'sources', array( 'list' => $r['id'] ) ) ) . '"><strong>' . esc_html( $r['name'] ) . '</strong></a><br><small>' . esc_html( isset( $r['description'] ) ? (string) $r['description'] : '' ) . '</small>';
							},
						),
						'entries' => array(
							'label'   => __( 'URLs', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( isset( $r['entries_count'] ) ? $r['entries_count'] : 0 ) );
							},
						),
						'cited'   => array(
							'label'   => __( 'Cited URLs', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( isset( $r['cited_entries'] ) ? $r['cited_entries'] : 0 ) );
							},
						),
						'cites'   => array(
							'label'   => I18n::metric( 'citations' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( isset( $r['citations'] ) ? $r['citations'] : 0 ) );
							},
						),
						'last'    => array(
							'label'  => __( 'Last cited', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::ago( isset( $r['last_cited_at'] ) ? $r['last_cited_at'] : '' ) );
							},
						),
					),
					self::rows( $data ),
					array( 'empty' => __( 'No URL lists yet. Track a campaign, guest posts or your own articles.', 'llm-pulse' ) )
				);
			}
		);
		if ( Capabilities::can_manage() ) {
			$this->section(
				__( 'New URL list', 'llm-pulse' ),
				static function () {
					View::form_start( 'url_list_create', array( 'id' => 'llmpulse-list-create' ) );
					View::field( __( 'Name', 'llm-pulse' ), '<input type="text" name="name" required class="regular-text" />' );
					View::field( __( 'Description', 'llm-pulse' ), '<input type="text" name="description" class="large-text" />' );
					View::field( __( 'URLs (one per line, "host/path/*" for a prefix)', 'llm-pulse' ), '<textarea name="entries" rows="4" class="large-text code"></textarea>' );
					echo '<label><input type="checkbox" name="all_posts" value="1" /> ' . esc_html__( 'Add every published post of this site', 'llm-pulse' ) . '</label>';
					View::form_end( __( 'Create list', 'llm-pulse' ), 'button' );
				}
			);
		}
	}

	/**
	 * One URL list.
	 *
	 * @param int $id List id.
	 */
	private function list_detail( $id ) {
		echo '<p><a href="' . esc_url( View::page_url( 'sources', array( 'tab' => 'lists' ) ) ) . '">← ' . esc_html__( 'All URL lists', 'llm-pulse' ) . '</a></p>';
		$status = $this->arg( 'status' );
		$query  = $this->query( array( 'per_page' => 100 ), array( 'brand_kind', 'tag', 'country', 'language' ) );
		if ( in_array( $status, array( 'cited', 'lost', 'not_cited' ), true ) ) {
			$query['status'] = $status;
		}
		$data = Api::get( '/url_lists/' . $id, $query );
		$list = isset( $data['url_list'] ) ? $data['url_list'] : array();
		$this->section(
			isset( $list['name'] ) ? $list['name'] : '',
			static function () use ( $data, $list, $id ) {
				$s = isset( $data['summary'] ) ? $data['summary'] : array();
				echo '<div class="llmpulse-kpis">';
				View::kpi( __( 'Cited URLs', 'llm-pulse' ), Format::number( isset( $s['cited_entries'] ) ? $s['cited_entries'] : 0 ) );
				View::kpi( I18n::metric( 'citations' ), Format::number( isset( $s['citations'] ) ? $s['citations'] : 0 ) );
				View::kpi( I18n::metric( 'citation_rate' ), Format::percent( isset( $s['citation_rate'] ) ? $s['citation_rate'] : null ) );
				View::kpi( __( 'Days to first citation (median)', 'llm-pulse' ), Format::number( isset( $s['median_days_to_first_citation'] ) ? $s['median_days_to_first_citation'] : null, 0 ) );
				echo '</div>';
				$entries = isset( $data['entries'] ) ? $data['entries'] : array();
				View::table(
					array(
						'value'  => array(
							'label'  => __( 'URL', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$post = Url::to_post_id( $r['value'] );
								return esc_html( Format::excerpt( $r['value'], 90 ) ) . ( $post ? ' ' . View::badge( __( 'Your post', 'llm-pulse' ), 'brand' ) : '' );
							},
						),
						'status' => array(
							'label'  => __( 'Status', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::status( $r['status'] );
							},
						),
						'cites'  => array(
							'label'   => I18n::metric( 'citations' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( isset( $r['citations'] ) ? $r['citations'] : 0 ) );
							},
						),
						'first'  => array(
							'label'  => __( 'First cited', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::date( isset( $r['first_cited_at'] ) ? $r['first_cited_at'] : '' ) );
							},
						),
						'remove' => array(
							'label'  => '',
							'render' => static function ( $r ) use ( $id ) {
								return Capabilities::can_manage() ? View::action_form( 'url_list_remove', array( 'id' => $id, 'entry_id' => isset( $r['id'] ) ? $r['id'] : 0, 'value' => $r['value'] ), __( 'Remove', 'llm-pulse' ), array( 'class' => 'button-link-delete', 'inline' => true ) ) : '';
							},
						),
					),
					$entries
				);
				if ( Capabilities::can_manage() ) {
					echo '<h3>' . esc_html__( 'Add URLs', 'llm-pulse' ) . '</h3>';
					View::form_start( 'url_list_add', array( 'id' => 'llmpulse-list-add' ) );
					echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '" />';
					View::field( __( 'URLs (one per line)', 'llm-pulse' ), '<textarea name="entries" rows="3" class="large-text code"></textarea>' );
					View::form_end( __( 'Add', 'llm-pulse' ), 'button' );
					echo '<h3>' . esc_html__( 'List settings', 'llm-pulse' ) . '</h3>';
					View::form_start( 'url_list_update', array( 'id' => 'llmpulse-list-update' ) );
					echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '" />';
					View::field( __( 'Name', 'llm-pulse' ), '<input type="text" name="name" value="' . esc_attr( isset( $list['name'] ) ? $list['name'] : '' ) . '" class="regular-text" />' );
					View::field( __( 'Currency for costs', 'llm-pulse' ), View::select( 'currency', array( 'USD' => 'USD', 'EUR' => 'EUR', 'GBP' => 'GBP' ), isset( $list['currency'] ) ? $list['currency'] : 'USD' ) );
					View::form_end( __( 'Save', 'llm-pulse' ), 'button' );
					View::render_action_form( 'url_list_delete', array( 'id' => $id ), __( 'Delete list', 'llm-pulse' ), array( 'class' => 'button-link-delete', 'confirm' => __( 'Delete this URL list? Citation data is kept.', 'llm-pulse' ) ) );
				}
			}
		);
	}

	/**
	 * Creates a URL list.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function list_create( array $post ) {
		$entries = Actions::lines( $post, 'entries' );
		if ( ! empty( $post['all_posts'] ) ) {
			foreach ( get_posts( array( 'numberposts' => 300, 'post_status' => 'publish', 'fields' => 'ids' ) ) as $id ) {
				$entries[] = get_permalink( $id );
			}
		}
		$body   = array(
			'project_id'  => Api::pid(),
			'name'        => Actions::text( $post, 'name' ),
			'description' => Actions::text( $post, 'description' ),
			'entries'     => array_values( array_unique( array_map( 'esc_url_raw', $entries ) ) ),
		);
		$result = Api::post( '/url_lists', $body );
		$n_urls = isset( $result['entries_added'] ) ? (int) $result['entries_added'] : count( $entries );
		/* translators: %s: number of URLs. */
		Notices::flash( 'success', sprintf( _n( 'URL list created with %s URL.', 'URL list created with %s URLs.', $n_urls, 'llm-pulse' ), number_format_i18n( $n_urls ) ) );
		return View::page_url( 'sources', array( 'list' => isset( $result['url_list']['id'] ) ? (int) $result['url_list']['id'] : 0 ) );
	}

	/**
	 * Renames a URL list.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function list_update( array $post ) {
		Api::patch(
			'/url_lists/' . Actions::int( $post, 'id' ),
			array(
				'project_id' => Api::pid(),
				'name'       => Actions::text( $post, 'name' ),
				'currency'   => in_array( Actions::text( $post, 'currency' ), array( 'USD', 'EUR', 'GBP' ), true ) ? Actions::text( $post, 'currency' ) : 'USD',
			)
		);
		Notices::flash( 'success', __( 'URL list saved.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Deletes a URL list.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function list_delete( array $post ) {
		Api::delete( '/url_lists/' . Actions::int( $post, 'id' ), array( 'project_id' => Api::pid() ) );
		Notices::flash( 'success', __( 'URL list deleted.', 'llm-pulse' ) );
		return View::page_url( 'sources', array( 'tab' => 'lists' ) );
	}

	/**
	 * Adds entries.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function list_add( array $post ) {
		$result = Api::post(
			'/url_lists/' . Actions::int( $post, 'id' ) . '/entries',
			array(
				'project_id' => Api::pid(),
				'entries'    => array_map( 'esc_url_raw', Actions::lines( $post, 'entries' ) ),
			)
		);
		$n_urls = isset( $result['added'] ) ? (int) $result['added'] : 0;
		/* translators: %s: number of URLs. */
		Notices::flash( 'success', sprintf( _n( '%s URL added.', '%s URLs added.', $n_urls, 'llm-pulse' ), number_format_i18n( $n_urls ) ) );
		return null;
	}

	/**
	 * Removes one entry.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function list_remove( array $post ) {
		$body     = array( 'project_id' => Api::pid() );
		$entry_id = Actions::int( $post, 'entry_id' );
		if ( $entry_id ) {
			$body['entry_ids'] = array( $entry_id );
		} else {
			$body['values'] = array( Actions::text( $post, 'value' ) );
		}
		Api::post( '/url_lists/' . Actions::int( $post, 'id' ) . '/entries/remove', $body );
		Notices::flash( 'success', __( 'URL removed from the list.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Runs the citation sync now.
	 *
	 * @return null
	 */
	public static function sync_now() {
		$s = CitationSync::run();
		if ( ! empty( $s['error'] ) ) {
			Notices::flash( 'error', $s['error'] );
		} else {
			$n_posts = isset( $s['mapped'] ) ? (int) $s['mapped'] : 0;
			/* translators: %s: number of posts. */
			Notices::flash( 'success', sprintf( _n( 'Citation sync done: %s post updated.', 'Citation sync done: %s posts updated.', $n_posts, 'llm-pulse' ), number_format_i18n( $n_posts ) ) );
		}
		return null;
	}
}
