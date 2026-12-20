<?php
/**
 * Prompts: performance, add/import, AI suggestions and generators, tags,
 * query fan-out.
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
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Prompts page.
 */
final class Prompts extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'prompts';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Prompts', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function tabs() {
		return array(
			'performance' => __( 'Performance', 'llm-pulse' ),
			'add'         => __( 'Add prompts', 'llm-pulse' ),
			'suggestions' => __( 'Suggestions', 'llm-pulse' ),
			'tags'        => __( 'Tags', 'llm-pulse' ),
			'fanout'      => __( 'Query fan-out', 'llm-pulse' ),
		);
	}

	/** @inheritDoc */
	public function filter_names() {
		return in_array( $this->current_tab(), array( 'performance', 'fanout' ), true ) ? array( 'range', 'model', 'country', 'language', 'tag', 'brand_kind' ) : array();
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/prompts' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$m = Capabilities::MANAGE;
		return array(
			'prompts_add'         => array( $m, array( __CLASS__, 'add' ) ),
			'prompts_import'      => array( $m, array( __CLASS__, 'import' ) ),
			'prompt_delete'       => array( $m, array( __CLASS__, 'delete' ) ),
			'prompt_categorize'   => array( $m, array( __CLASS__, 'categorize' ) ),
			'prompts_tag'         => array( $m, array( __CLASS__, 'tag' ) ),
			'suggestions_decide'  => array( $m, array( __CLASS__, 'decide' ) ),
			'prompts_generate'    => array( $m, array( __CLASS__, 'generate' ) ),
			'tag_create'          => array( $m, array( __CLASS__, 'tag_create' ) ),
			'tag_update'          => array( $m, array( __CLASS__, 'tag_update' ) ),
			'tag_delete'          => array( $m, array( __CLASS__, 'tag_delete' ) ),
			'export_csv'          => array( Capabilities::VIEW, array( __CLASS__, 'export_csv' ), array( 'query' => 'plain' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		switch ( $this->current_tab() ) {
			case 'add':
				$this->add_tab();
				break;
			case 'suggestions':
				$this->suggestions_tab();
				break;
			case 'tags':
				$this->tags_tab();
				break;
			case 'fanout':
				$this->fanout_tab();
				break;
			default:
				$this->performance_tab();
		}
	}

	/**
	 * Performance table.
	 */
	private function performance_tab() {
		$sort  = $this->sort( array( 'responses', 'mentions', 'citations', 'mention_rate', 'citation_rate', 'avg_mention_position' ), 'responses' );
		$page  = $this->paged();
		$query = $this->query(
			array(
				'sort'     => $sort['key'],
				'sort_dir' => $sort['dir'],
				'page'     => $page,
				'per_page' => 25,
			)
		);
		$search = $this->arg( 's' );
		if ( $search ) {
			// The API has no text search: look through every page, not only the one on screen.
			$rows = array();
			for ( $p = 1; $p <= 10; $p++ ) {
				$chunk = self::rows( Api::get( '/metrics/prompt_summary', array_merge( $query, array( 'page' => $p, 'per_page' => 100 ) ) ) );
				$rows  = array_merge( $rows, $chunk );
				if ( count( $chunk ) < 100 ) {
					break;
				}
			}
			$data = array( 'total' => 0 ); // Every match is listed: no pagination.
		} else {
			$data = Api::get( '/metrics/prompt_summary', $query );
			$rows = self::rows( $data );
		}
		if ( $search ) {
			$rows = array_values(
				array_filter(
					$rows,
					static function ( $r ) use ( $search ) {
						return false !== stripos( $r['prompt_text'], $search );
					}
				)
			);
		}
		$csv = Api::is_mcp() ? '' : View::action_form(
			'export_csv',
			array(
				'path'  => '/metrics/prompt_summary',
				'query' => wp_json_encode( array_merge( $query, array( 'per_page' => 100 ) ) ),
				'name'  => 'llmpulse-prompts',
			),
			__( 'Export CSV', 'llm-pulse' ),
			array( 'inline' => true )
		);
		$tags   = self::rows( Api::try_get( '/dimensions/collections' ), 'collections' );
		$manage = Capabilities::can_manage();
		$this->section(
			'',
			function () use ( $rows, $sort, $data, $page, $tags, $manage ) {
				// A search keeps the period and filters in use.
				wp_parse_str( (string) wp_parse_url( $this->base_url(), PHP_URL_QUERY ), $keep );
				echo '<form method="get" class="llmpulse-toolbar">';
				foreach ( $keep as $key => $value ) {
					echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( is_scalar( $value ) ? $value : '' ) . '" />';
				}
				echo '<input type="search" name="s" value="' . esc_attr( $this->arg( 's' ) ) . '" placeholder="' . esc_attr__( 'Search prompts', 'llm-pulse' ) . '" /> <button class="button">' . esc_html__( 'Search', 'llm-pulse' ) . '</button></form>';
				if ( $manage ) {
					View::form_start( 'prompts_tag', array( 'id' => 'llmpulse-prompts-bulk' ) );
				}
				$columns = array();
				if ( $manage ) {
					$columns['cb'] = array(
						'label'  => '',
						'render' => static function ( $r ) {
							return '<input type="checkbox" name="prompt_ids[]" value="' . esc_attr( $r['prompt_id'] ) . '" aria-label="' . esc_attr( $r['prompt_text'] ) . '" />';
						},
					);
				}
				$columns += array(
					'prompt_text'          => array(
						'label'  => __( 'Prompt', 'llm-pulse' ),
						'render' => static function ( $r ) {
							$tags = '';
							foreach ( isset( $r['tags'] ) ? (array) $r['tags'] : array() as $t ) {
								$tags .= ' <span class="llmpulse-chip">' . esc_html( $t['name'] ) . '</span>';
							}
							$meta = array_filter(
								array(
									isset( $r['prompt_type'] ) && $r['prompt_type'] ? ( isset( I18n::prompt_types()[ $r['prompt_type'] ] ) ? I18n::prompt_types()[ $r['prompt_type'] ] : $r['prompt_type'] ) : '',
									isset( $r['country_code'] ) ? $r['country_code'] : '',
									isset( $r['language_code'] ) ? $r['language_code'] : '',
								)
							);
							return '<a href="' . esc_url( View::page_url( 'answers', array( 'prompt' => $r['prompt_id'] ) ) ) . '"><strong>' . esc_html( $r['prompt_text'] ) . '</strong></a><br><small>' . esc_html( implode( ' · ', $meta ) ) . '</small>' . $tags;
						},
					),
					'responses'            => array(
						'label'   => I18n::metric( 'responses' ),
						'sort'    => 'responses',
						'numeric' => true,
						'render'  => static function ( $r ) {
							return esc_html( Format::number( $r['responses'] ) );
						},
					),
					'mention_rate'         => array(
						'label'   => I18n::metric( 'mention_rate' ),
						'sort'    => 'mention_rate',
						'numeric' => true,
						'render'  => static function ( $r ) {
							return View::bar( (float) $r['mention_rate'] );
						},
					),
					'mentions'             => array(
						'label'   => I18n::metric( 'mentions' ),
						'sort'    => 'mentions',
						'numeric' => true,
						'render'  => static function ( $r ) {
							return esc_html( Format::number( $r['mentions'] ) );
						},
					),
					'citation_rate'        => array(
						'label'   => I18n::metric( 'citation_rate' ),
						'sort'    => 'citation_rate',
						'numeric' => true,
						'render'  => static function ( $r ) {
							return esc_html( Format::percent( $r['citation_rate'] ) );
						},
					),
					'avg_mention_position' => array(
						'label'   => I18n::metric( 'avg_mention_position' ),
						'sort'    => 'avg_mention_position',
						'numeric' => true,
						'render'  => static function ( $r ) {
							return esc_html( Format::number( $r['avg_mention_position'], 1 ) );
						},
					),
					'net_sentiment'        => array(
						'label'   => I18n::metric( 'net_sentiment' ),
						'numeric' => true,
						'render'  => static function ( $r ) {
							return esc_html( Format::number( isset( $r['net_sentiment'] ) ? $r['net_sentiment'] : null, 0 ) );
						},
					),
					'actions'              => array(
						'label'  => '',
						'render' => static function ( $r ) {
							return '<a href="' . esc_url( View::page_url( 'geo-writer', array( 'prompt' => $r['prompt_id'] ) ) ) . '">' . esc_html__( 'Write content', 'llm-pulse' ) . '</a> · ' . View::external( isset( $r['app_url'] ) ? $r['app_url'] : '', __( 'LLM Pulse', 'llm-pulse' ) );
						},
					),
				);
				View::table(
					$columns,
					$rows,
					array(
						'sort_key' => $sort['key'],
						'sort_dir' => $sort['dir'],
						'base_url' => $this->base_url( array_filter( array( 's' => $this->arg( 's' ) ) ) ),
						'empty'    => __( 'No prompt has answers in this period yet.', 'llm-pulse' ),
					)
				);
				if ( $manage && $rows ) {
					$options = array( '' => __( 'Choose a tag', 'llm-pulse' ) );
					foreach ( $tags as $t ) {
						$options[ $t['id'] ] = $t['name'];
					}
					echo '<div class="llmpulse-toolbar">' . esc_html__( 'With selected:', 'llm-pulse' ) . ' ';
					View::render_select( 'tag_id', $options );
					echo ' <input type="text" name="tag_name" placeholder="' . esc_attr__( 'or a new tag', 'llm-pulse' ) . '" /> ';
					View::render_select(
						'mode',
						array(
							'assign' => __( 'Add tag', 'llm-pulse' ),
							'remove' => __( 'Remove tag', 'llm-pulse' ),
						)
					);
					echo ' <button type="submit" class="button">' . esc_html__( 'Apply', 'llm-pulse' ) . '</button></div>';
				}
				if ( $manage ) {
					View::form_end();
				}
				View::pagination( $page, 25, isset( $data['total'] ) ? $data['total'] : 0, $this->base_url( array( 'orderby' => $sort['key'], 'order' => $sort['dir'] ) ) );
			},
			array( 'actions' => $csv )
		);
		if ( $manage && $rows ) {
			// Kept outside the bulk-tag form: forms cannot nest.
			$this->section(
				__( 'Manage a prompt', 'llm-pulse' ),
				static function () use ( $rows ) {
					$choices = array();
					foreach ( $rows as $r ) {
						$choices[ $r['prompt_id'] ] = Format::excerpt( $r['prompt_text'], 80 );
					}
					View::form_start( 'prompt_categorize', array( 'id' => 'llmpulse-prompt-categorize' ) );
					echo '<div class="llmpulse-inline-fields">';
					View::field( __( 'Prompt', 'llm-pulse' ), View::select( 'id', $choices ) );
					View::field( __( 'Search intent', 'llm-pulse' ), View::select( 'prompt_type', array_merge( array( '' => __( 'Keep', 'llm-pulse' ) ), I18n::prompt_types() ) ) );
					View::field( __( 'Prompt focus', 'llm-pulse' ), View::select( 'brand_kind', array_merge( array( '' => __( 'Keep', 'llm-pulse' ) ), array_diff_key( I18n::brand_kinds(), array( '' => 1 ) ) ) ) );
					echo '</div>';
					View::form_end( __( 'Save categorization', 'llm-pulse' ), 'button' );
					View::form_start( 'prompt_delete', array( 'id' => 'llmpulse-prompt-delete', 'confirm' => __( 'Delete this prompt and stop tracking it?', 'llm-pulse' ) ) );
					View::field( __( 'Prompt to delete', 'llm-pulse' ), View::select( 'id', $choices ) );
					View::form_end( __( 'Delete prompt', 'llm-pulse' ), 'button button-link-delete' );
				}
			);
		}
	}

	/**
	 * Add and import.
	 */
	private function add_tab() {
		$account = Api::try_get( '/account' );
		$left    = isset( $account['limits']['prompts']['remaining'] ) ? $account['limits']['prompts']['remaining'] : null;
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Add prompts', 'llm-pulse' ),
			function () use ( $left ) {
				if ( null !== $left ) {
					/* translators: %s: number of prompts. */
					echo '<p>' . esc_html( sprintf( _n( 'Your plan has room for %s more prompt.', 'Your plan has room for %s more prompts.', (int) $left, 'llm-pulse' ), number_format_i18n( (int) $left ) ) ) . '</p>';
				}
				View::form_start( 'prompts_add', array( 'id' => 'llmpulse-prompts-add' ) );
				View::field( __( 'Prompts (one per line)', 'llm-pulse' ), '<textarea name="prompts" rows="6" class="large-text" required placeholder="' . esc_attr__( 'What are the best trail running shoes for beginners?', 'llm-pulse' ) . '"></textarea>', __( 'Write them the way your customers ask AI assistants.', 'llm-pulse' ) );
				echo '<div class="llmpulse-inline-fields">';
				View::field( __( 'Country', 'llm-pulse' ), '<input type="text" name="country_code" maxlength="2" class="small-text" value="' . esc_attr( Settings::get( 'project_country', 'US' ) ) . '" />' );
				View::field( __( 'Language', 'llm-pulse' ), '<input type="text" name="language_code" maxlength="3" class="small-text" value="' . esc_attr( Settings::get( 'project_language', 'en' ) ) . '" />' );
				View::field( __( 'Tags (comma separated)', 'llm-pulse' ), '<input type="text" name="tags" class="regular-text" />' );
				echo '</div>';
				View::form_end( __( 'Add prompts', 'llm-pulse' ) );
			}
		);
		$this->section(
			__( 'Import from a spreadsheet', 'llm-pulse' ),
			function () {
				echo '<p>' . esc_html__( 'Paste rows as: prompt, country, language, tags (tags separated by |). Up to 500 rows.', 'llm-pulse' ) . '</p>';
				View::form_start( 'prompts_import', array( 'id' => 'llmpulse-prompts-import' ) );
				View::field( __( 'Rows', 'llm-pulse' ), '<textarea name="rows" rows="6" class="large-text code" placeholder="best waterproof hiking boots, US, en, Hiking boots|Rain gear"></textarea>' );
				View::form_end( __( 'Import', 'llm-pulse' ), 'button' );
			}
		);
		echo '</div>';
	}

	/**
	 * Suggestions inbox and generators.
	 */
	private function suggestions_tab() {
		$source = $this->arg( 'source' );
		$query  = array(
			'status'   => 'pending',
			'per_page' => 100,
		);
		if ( $source ) {
			$query['source'] = $source;
		}
		$generation = get_transient( 'llmpulse_generation_' . get_current_user_id() );
		if ( $generation ) {
			View::render_poller( '/status/generation/' . rawurlencode( $generation ), __( 'Generating prompt suggestions…', 'llm-pulse' ) );
		}
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'Suggested prompts', 'llm-pulse' ),
			function () use ( $query ) {
				$data = Api::fresh( '/suggested_prompts', $query );
				$rows = self::rows( $data );
				if ( ! $rows ) {
					View::empty_state( __( 'No pending suggestions. Generate some on the right.', 'llm-pulse' ) );
					return;
				}
				View::form_start( 'suggestions_decide', array( 'id' => 'llmpulse-suggestions' ) );
				echo '<p><label><input type="checkbox" data-llmpulse-check-all="llmpulse-suggestion-list" checked /> ' . esc_html__( 'Select all', 'llm-pulse' ) . '</label></p><div id="llmpulse-suggestion-list" class="llmpulse-checkgrid">';
				foreach ( $rows as $s ) {
					echo '<label><input type="checkbox" name="ids[]" value="' . esc_attr( $s['id'] ) . '" checked /> ' . esc_html( $s['prompt'] ) . ' <span>' . esc_html( $s['source'] ) . '</span></label>';
				}
				echo '</div>';
				View::field( __( 'Tag accepted prompts as (optional)', 'llm-pulse' ), '<input type="text" name="tag_names" class="regular-text" />' );
				echo '<p><button type="submit" name="decision" value="accept" class="button button-primary">' . esc_html__( 'Accept selected', 'llm-pulse' ) . '</button> <button type="submit" name="decision" value="reject" class="button">' . esc_html__( 'Reject selected', 'llm-pulse' ) . '</button></p>';
				View::form_end();
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'Generate suggestions', 'llm-pulse' ),
			function () {
				View::form_start( 'prompts_generate', array( 'id' => 'llmpulse-generate' ) );
				$sources = array(
					'website'        => __( 'From your website', 'llm-pulse' ),
					'keyword'        => __( 'From a keyword', 'llm-pulse' ),
					'topic'          => __( 'From a topic', 'llm-pulse' ),
					'reddit'         => __( 'From Reddit discussions', 'llm-pulse' ),
					'paa'            => __( 'From "People also ask"', 'llm-pulse' ),
					'reputational'   => __( 'Reputation questions', 'llm-pulse' ),
					'search_console' => __( 'From Search Console queries', 'llm-pulse' ),
					'wp_content'     => __( 'From your latest WordPress posts', 'llm-pulse' ),
				);
				View::field( __( 'Source', 'llm-pulse' ), View::select( 'source', $sources, 'wp_content' ) );
				View::field( __( 'Keyword or topic', 'llm-pulse' ), '<input type="text" name="query" class="regular-text" />', __( 'Needed for keyword, topic and Reddit.', 'llm-pulse' ) );
				View::field( __( 'How many', 'llm-pulse' ), '<input type="number" name="count" value="10" min="1" max="100" class="small-text" />' );
				View::form_end( __( 'Generate', 'llm-pulse' ) );
			}
		);
		echo '</div>';
	}

	/**
	 * Tags management.
	 */
	private function tags_tab() {
		$this->section(
			__( 'Tags', 'llm-pulse' ),
			function () {
				$rows = self::rows( Api::fresh( '/dimensions/collections' ), 'collections' );
				View::table(
					array(
						'name'    => array(
							'label'  => __( 'Tag', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::action_form(
									'tag_update',
									array( 'id' => $r['id'] ),
									__( 'Rename', 'llm-pulse' ),
									array(
										'inline' => true,
										'inner'  => '<input type="text" name="name" value="' . esc_attr( $r['name'] ) . '" aria-label="' . esc_attr__( 'Tag name', 'llm-pulse' ) . '" /> ',
									)
								);
							},
						),
						'filter'  => array(
							'label'  => '',
							'render' => static function ( $r ) {
								return '<a href="' . esc_url( View::page_url( '', array( 'tag' => $r['id'] ) ) ) . '">' . esc_html__( 'See its visibility', 'llm-pulse' ) . '</a>';
							},
						),
						'actions' => array(
							'label'  => '',
							'render' => static function ( $r ) {
								return View::action_form( 'tag_delete', array( 'id' => $r['id'] ), __( 'Delete', 'llm-pulse' ), array( 'class' => 'button-link-delete', 'inline' => true, 'confirm' => __( 'Delete this tag? Its prompts stay.', 'llm-pulse' ) ) );
							},
						),
					),
					$rows,
					array( 'empty' => __( 'No tags yet.', 'llm-pulse' ) )
				);
				echo '<h3>' . esc_html__( 'New tag', 'llm-pulse' ) . '</h3>';
				View::form_start( 'tag_create', array( 'id' => 'llmpulse-tag-create' ) );
				echo '<div class="llmpulse-inline-fields">';
				View::field( __( 'Name', 'llm-pulse' ), '<input type="text" name="name" required />' );
				View::field( __( 'Description', 'llm-pulse' ), '<input type="text" name="description" class="regular-text" />' );
				echo '</div>';
				View::form_end( __( 'Create tag', 'llm-pulse' ), 'button' );
			}
		);
	}

	/**
	 * Query fan-out: what AI models search for behind each prompt.
	 */
	private function fanout_tab() {
		$this->section(
			__( 'Searches AI models run behind your prompts', 'llm-pulse' ),
			function () {
				$page = $this->paged();
				$data = Api::get(
					'/dimensions/query_fan_outs',
					$this->query(
						array(
							'view'      => 'query',
							'order'     => 'count',
							'direction' => 'desc',
							'page'      => $page,
							'per_page'  => 25,
						)
					)
				);
				View::table(
					array(
						'query' => array(
							'label'  => __( 'Fan-out query', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( $r['query_text'] );
							},
						),
						'count' => array(
							'label'   => __( 'Times searched', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( $r['count'] ) );
							},
						),
						// Percent (0-100) of every fan-out search in the period.
						'share' => array(
							'label'   => __( 'Share of answers', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return View::bar( (float) $r['share'] );
							},
						),
						'act'   => array(
							'label'  => '',
							'render' => static function ( $r ) {
								if ( ! Capabilities::can_manage() ) {
									return '';
								}
								return View::action_form( 'prompts_add', array( 'prompts' => $r['query_text'] ), __( 'Track as prompt', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button button-small' ) );
							},
						),
					),
					self::rows( $data )
				);
				View::pagination( $page, 25, isset( $data['total'] ) ? $data['total'] : 0, $this->base_url() );
			}
		);
	}

	/**
	 * Adds prompts.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function add( array $post ) {
		$prompts = Actions::lines( $post, 'prompts' );
		if ( ! $prompts ) {
			Notices::flash( 'error', __( 'Write at least one prompt.', 'llm-pulse' ) );
			return null;
		}
		$country = strtoupper( Actions::text( $post, 'country_code' ) );
		$lang    = strtolower( Actions::text( $post, 'language_code' ) );
		$result  = Api::post(
			'/prompts',
			array(
				'project_id'    => Api::pid(),
				'prompts'       => $prompts,
				'country_code'  => $country ? $country : Settings::get( 'project_country', 'US' ),
				'language_code' => $lang ? $lang : Settings::get( 'project_language', 'en' ),
			)
		);
		$tags = array_filter( array_map( 'trim', explode( ',', Actions::text( $post, 'tags' ) ) ) );
		if ( $tags && ! empty( $result['data'] ) && is_array( $result['data'] ) ) {
			$ids = wp_list_pluck( $result['data'], 'id' );
			Api::post(
				'/prompts/assign_tags',
				array(
					'project_id'     => Api::pid(),
					'prompt_ids'     => array_map( 'intval', $ids ),
					'tag_names'      => array_values( $tags ),
					'create_missing' => true,
				)
			);
		}
		$n_added   = isset( $result['created'] ) ? (int) $result['created'] : 0;
		$n_skipped = isset( $result['skipped'] ) ? (int) $result['skipped'] : 0;
		/* translators: %s: number of prompts added. */
		$msg = sprintf( _n( '%s prompt added.', '%s prompts added.', $n_added, 'llm-pulse' ), number_format_i18n( $n_added ) );
		/* translators: %s: number of prompts skipped. */
		$msg .= ' ' . sprintf( _n( '%s was skipped because it is already tracked.', '%s were skipped because they are already tracked.', $n_skipped, 'llm-pulse' ), number_format_i18n( $n_skipped ) );
		Notices::flash( 'success', $msg );
		if ( ! empty( $result['warning'] ) ) {
			Notices::flash( 'warning', wp_strip_all_tags( (string) $result['warning'] ) );
		}
		return null;
	}

	/**
	 * Imports CSV-like rows.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function import( array $post ) {
		$rows = array();
		foreach ( Actions::lines( $post, 'rows' ) as $line ) {
			$cells = str_getcsv( $line, ',', '"', '' ); // RFC 4180: quotes doubled, no backslash escapes.
			if ( empty( $cells[0] ) ) {
				continue;
			}
			$row = array( 'prompt' => trim( $cells[0] ) );
			if ( ! empty( $cells[1] ) ) {
				$row['country_code'] = trim( $cells[1] );
			}
			if ( ! empty( $cells[2] ) ) {
				$row['language_code'] = trim( $cells[2] );
			}
			if ( ! empty( $cells[3] ) ) {
				$row['tags'] = array_values( array_filter( array_map( 'trim', explode( '|', $cells[3] ) ) ) );
			}
			$rows[] = $row;
		}
		if ( ! $rows ) {
			Notices::flash( 'error', __( 'Nothing to import.', 'llm-pulse' ) );
			return null;
		}
		$result = Api::post(
			'/prompts/import',
			array(
				'project_id' => Api::pid(),
				'rows'       => array_slice( $rows, 0, 500 ),
			)
		);
		$n_created = isset( $result['created'] ) ? (int) $result['created'] : count( $rows );
		/* translators: %s: number of prompts. */
		Notices::flash( 'success', sprintf( _n( 'Import done: %s prompt created.', 'Import done: %s prompts created.', $n_created, 'llm-pulse' ), number_format_i18n( $n_created ) ) );
		return null;
	}

	/**
	 * Deletes a prompt.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function delete( array $post ) {
		Api::delete( '/prompts/' . Actions::int( $post, 'id' ), array( 'project_id' => Api::pid() ) );
		Notices::flash( 'success', __( 'Prompt deleted.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Changes a prompt's intent and brand focus.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function categorize( array $post ) {
		$body = array( 'project_id' => Api::pid() );
		$type = sanitize_key( Actions::text( $post, 'prompt_type' ) );
		$kind = sanitize_key( Actions::text( $post, 'brand_kind' ) );
		if ( isset( I18n::prompt_types()[ $type ] ) ) {
			$body['prompt_type'] = $type;
		}
		if ( in_array( $kind, array( 'brand', 'brand_other', 'non_brand' ), true ) ) {
			$body['brand_kind'] = $kind;
		}
		Api::patch( '/prompts/' . Actions::int( $post, 'id' ), $body );
		Notices::flash( 'success', __( 'Prompt updated.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Adds or removes a tag on selected prompts.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function tag( array $post ) {
		$ids = Actions::ids( $post, 'prompt_ids' );
		if ( ! $ids ) {
			Notices::flash( 'error', __( 'Select at least one prompt.', 'llm-pulse' ) );
			return null;
		}
		$body = array(
			'project_id' => Api::pid(),
			'prompt_ids' => $ids,
		);
		$tag_id = Actions::int( $post, 'tag_id' );
		$name   = Actions::text( $post, 'tag_name' );
		if ( $tag_id ) {
			$body['tag_ids'] = array( $tag_id );
		} elseif ( $name ) {
			$body['tag_names'] = array( $name );
		} else {
			Notices::flash( 'error', __( 'Choose or type a tag.', 'llm-pulse' ) );
			return null;
		}
		if ( 'remove' === Actions::text( $post, 'mode' ) ) {
			Api::post( '/prompts/remove_tags', $body );
		} else {
			$body['create_missing'] = true;
			Api::post( '/prompts/assign_tags', $body );
		}
		Notices::flash( 'success', __( 'Tags updated.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Accepts or rejects suggestions.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function decide( array $post ) {
		$ids = Actions::ids( $post, 'ids' );
		if ( ! $ids ) {
			Notices::flash( 'error', __( 'Select at least one suggestion.', 'llm-pulse' ) );
			return null;
		}
		if ( 'reject' === Actions::text( $post, 'decision' ) ) {
			Api::post(
				'/suggested_prompts/reject',
				array(
					'project_id' => Api::pid(),
					'ids'        => $ids,
				)
			);
			Notices::flash( 'success', __( 'Suggestions rejected.', 'llm-pulse' ) );
			return null;
		}
		$body = array(
			'project_id' => Api::pid(),
			'ids'        => $ids,
		);
		$tags = array_filter( array_map( 'trim', explode( ',', Actions::text( $post, 'tag_names' ) ) ) );
		if ( $tags ) {
			$body['tag_names']      = array_values( $tags );
			$body['create_missing'] = true;
		}
		$result = Api::post( '/suggested_prompts/accept', $body );
		// accepted lists the suggestions that became prompts; skipped ones were already decided.
		$n_accepted = isset( $result['accepted'] ) ? count( (array) $result['accepted'] ) : 0;
		/* translators: %s: number of prompts. */
		Notices::flash( 'success', sprintf( _n( '%s prompt is now tracked.', '%s prompts are now tracked.', $n_accepted, 'llm-pulse' ), number_format_i18n( $n_accepted ) ) );
		return null;
	}

	/**
	 * Runs a prompt generator (or several, from WordPress posts).
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function generate( array $post ) {
		$source = sanitize_key( Actions::text( $post, 'source' ) );
		$count  = max( 1, min( 100, Actions::int( $post, 'count' ) ) );
		$body   = array(
			'project_id' => Api::pid(),
			'source'     => $source,
		);
		if ( 'wp_content' === $source ) {
			$titles = array();
			foreach ( get_posts( array( 'numberposts' => 5, 'post_status' => 'publish' ) ) as $p ) {
				$titles[] = wp_strip_all_tags( get_the_title( $p ) );
			}
			$body['source']   = 'paa';
			$body['keywords'] = array_slice( $titles, 0, 5 );
		} elseif ( in_array( $source, array( 'keyword', 'topic', 'reddit' ), true ) ) {
			$query = Actions::text( $post, 'query' );
			if ( '' === $query && 'keyword' !== $source ) {
				Notices::flash( 'error', __( 'Write a topic.', 'llm-pulse' ) );
				return null;
			}
			if ( $query ) {
				$body['query'] = $query;
			}
			if ( in_array( $source, array( 'keyword', 'topic' ), true ) ) {
				$body['count'] = $count;
			}
		} elseif ( 'paa' === $source ) {
			$body['query'] = Actions::text( $post, 'query' );
		}
		$run = Api::post( '/prompt_generations', $body );
		if ( ! empty( $run['id'] ) ) {
			set_transient( 'llmpulse_generation_' . get_current_user_id(), (string) $run['id'], 10 * MINUTE_IN_SECONDS );
		}
		Notices::flash( 'success', __( 'Generating suggestions. They appear here in a moment.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Creates a tag.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function tag_create( array $post ) {
		$body = array(
			'project_id' => Api::pid(),
			'name'       => Actions::text( $post, 'name' ),
		);
		$desc = Actions::text( $post, 'description' );
		if ( $desc ) {
			$body['description'] = $desc;
		}
		Api::post( '/collections', $body );
		Notices::flash( 'success', __( 'Tag created.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Renames a tag.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function tag_update( array $post ) {
		Api::patch(
			'/collections/' . Actions::int( $post, 'id' ),
			array(
				'project_id' => Api::pid(),
				'name'       => Actions::text( $post, 'name' ),
			)
		);
		Notices::flash( 'success', __( 'Tag renamed.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Deletes a tag.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function tag_delete( array $post ) {
		Api::delete( '/collections/' . Actions::int( $post, 'id' ), array( 'project_id' => Api::pid() ) );
		Notices::flash( 'success', __( 'Tag deleted.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Streams a CSV export of an allowed read endpoint (output=csv).
	 *
	 * @param array $post POST.
	 */
	public static function export_csv( array $post ) {
		$allowed = array( '/metrics/prompt_summary', '/metrics/top_sources', '/metrics/timeseries', '/metrics/summary', '/metrics/sov', '/dimensions/prompts', '/dimensions/competitors', '/dimensions/sources', '/dimensions/mentions', '/dimensions/citations', '/dimensions/prompt_executions', '/search_console/queries', '/search_console/pages', '/bing_webmaster/queries', '/reports/sentiment/topics', '/dimensions/shopping', '/geo_audits/runs' );
		$path    = isset( $post['path'] ) ? (string) $post['path'] : '';
		if ( ! in_array( $path, $allowed, true ) ) {
			wp_die( esc_html__( 'This export is not available.', 'llm-pulse' ), 400 );
		}
		$query = json_decode( isset( $post['query'] ) ? (string) $post['query'] : '{}', true );
		$query = is_array( $query ) ? array_map( 'sanitize_text_field', array_filter( $query, 'is_scalar' ) ) : array();
		$query['project_id'] = Api::pid();
		$csv  = Api::client()->csv( $path, $query );
		$name = sanitize_file_name( isset( $post['name'] ) ? (string) $post['name'] : 'llmpulse-export' ) . '-' . gmdate( 'Y-m-d' ) . '.csv';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV attachment download (text/csv + nosniff); the API prefixes formula-looking cells.
		exit;
	}
}
