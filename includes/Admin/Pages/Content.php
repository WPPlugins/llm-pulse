<?php
/**
 * Content: the site's posts through LLM Pulse's eyes (AI citations, AI
 * crawlers, AI visits) and per-post insights with GEO Writer optimization
 * applied to the post.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Actions;
use LLMPulse\Admin\Notices;
use LLMPulse\Admin\Page;
use LLMPulse\Admin\PostsColumns;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Content\CitationSync;
use LLMPulse\Content\Importer;
use LLMPulse\Content\PostInsights;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Markdown;

defined( 'ABSPATH' ) || exit;

/**
 * Content page.
 */
final class Content extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'content';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Content', 'llm-pulse' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$w = Capabilities::WRITE;
		return array(
			'content_optimize' => array( $w, array( __CLASS__, 'optimize' ) ),
			'content_apply'    => array( $w, array( __CLASS__, 'apply' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		if ( $this->arg( 'post' ) ) {
			$this->post_detail( (int) $this->arg( 'post' ) );
			return;
		}
		$this->posts();
	}

	/**
	 * Posts with AI data.
	 */
	private function posts() {
		$types = PostsColumns::post_types();
		// Not "post_type": on admin.php WordPress reads that arg as the menu parent and refuses the page.
		$type  = in_array( $this->arg( 'content_type' ), $types, true ) ? $this->arg( 'content_type' ) : '';
		$paged = $this->paged();
		// Every published item, cited ones first (posts never synced sort last).
		$query = new \WP_Query(
			array(
				'post_type'      => $type ? $type : $types,
				'post_status'    => 'publish',
				'posts_per_page' => 25,
				'paged'          => $paged,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin list.
					'relation'     => 'OR',
					'llmpulse_has' => array(
						'key'     => CitationSync::META_COUNT,
						'compare' => 'EXISTS',
						'type'    => 'NUMERIC',
					),
					'llmpulse_not' => array(
						'key'     => CitationSync::META_COUNT,
						'compare' => 'NOT EXISTS',
					),
				),
				'orderby'        => array(
					'llmpulse_has' => 'DESC',
					'date'         => 'DESC',
				),
			)
		);
		$posts = $query->posts;
		$bots      = $this->counts_by_post( 'bot_hits', 'hit_at' );
		$referrals = $this->counts_by_post( 'referrals', 'visit_at' );
		$sync      = CitationSync::last();
		$this->section(
			'',
			function () use ( $posts, $bots, $referrals, $query, $paged, $types, $type, $sync ) {
				echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-content" />';
				$opts = array( '' => __( 'All content types', 'llm-pulse' ) );
				foreach ( $types as $t ) {
					$obj        = get_post_type_object( $t );
					$opts[ $t ] = $obj ? $obj->labels->name : $t;
				}
				View::render_select( 'content_type', $opts, $type );
				echo ' <button class="button">' . esc_html__( 'Filter', 'llm-pulse' ) . '</button>';
				if ( ! empty( $sync['time'] ) ) {
					/* translators: %s: time ago. */
					echo ' <span class="description">' . esc_html( sprintf( __( 'AI citations synced %s.', 'llm-pulse' ), Format::ago( $sync['time'] ) ) ) . '</span>';
				}
				echo '</form>';
				View::table(
					array(
						'title'     => array(
							'label'  => __( 'Content', 'llm-pulse' ),
							'render' => static function ( $p ) {
								$type = get_post_type_object( $p->post_type );
								return '<a href="' . esc_url( View::page_url( 'content', array( 'post' => $p->ID ) ) ) . '"><strong>' . esc_html( get_the_title( $p ) ) . '</strong></a><br><small>' . esc_html( $type ? $type->labels->singular_name : $p->post_type ) . ' · ' . esc_html( I18n::language( I18n::post_language( $p->ID ) ) ) . '</small>';
							},
						),
						'citations' => array(
							'label'   => __( 'AI citations (90 days)', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $p ) {
								$count = get_post_meta( $p->ID, CitationSync::META_COUNT, true );
								return '' === $count ? '–' : '<span class="llmpulse-cite-count' . ( (int) $count ? '' : ' is-zero' ) . '">' . esc_html( number_format_i18n( (int) $count ) ) . '</span>';
							},
						),
						'models'    => array(
							'label'  => __( 'Cited by', 'llm-pulse' ),
							'render' => static function ( $p ) {
								$models = get_post_meta( $p->ID, CitationSync::META_MODELS, true );
								$out    = '';
								foreach ( is_array( $models ) ? array_slice( $models, 0, 8, true ) : array() as $model => $n ) {
									$logo = I18n::model_logo( $model );
									$out .= $logo ? '<img src="' . esc_url( $logo ) . '" width="18" height="18" alt="' . esc_attr( I18n::model( $model ) ) . '" title="' . esc_attr( I18n::model( $model ) . ': ' . number_format_i18n( (int) $n ) ) . '" /> ' : esc_html( I18n::model( $model ) ) . ' ';
								}
								return $out ? $out : '–';
							},
						),
						'bots'      => array(
							'label'   => __( 'AI crawler visits (30 days)', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $p ) use ( $bots ) {
								return esc_html( number_format_i18n( isset( $bots[ $p->ID ] ) ? $bots[ $p->ID ] : 0 ) );
							},
						),
						'refs'      => array(
							'label'   => __( 'Visits from AI (30 days)', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $p ) use ( $referrals ) {
								return esc_html( number_format_i18n( isset( $referrals[ $p->ID ] ) ? $referrals[ $p->ID ] : 0 ) );
							},
						),
						'geo'       => array(
							'label'  => __( 'GEO Writer', 'llm-pulse' ),
							'render' => static function ( $p ) {
								if ( get_post_meta( $p->ID, '_llmpulse_last_update_at', true ) ) {
									/* translators: %s: time ago. */
									return View::badge( sprintf( __( 'Optimized %s', 'llm-pulse' ), Format::ago( (int) get_post_meta( $p->ID, '_llmpulse_last_update_at', true ) ) ), 'good' );
								}
								if ( get_post_meta( $p->ID, '_llmpulse_pending_task', true ) ) {
									return View::badge( __( 'Analysis ready to review', 'llm-pulse' ), 'warn' );
								}
								return '<a href="' . esc_url( View::page_url( 'content', array( 'post' => $p->ID ) ) . '#llmpulse-optimize' ) . '">' . esc_html__( 'Optimize', 'llm-pulse' ) . '</a>';
							},
						),
					),
					$posts,
					array( 'empty' => __( 'No published content yet.', 'llm-pulse' ) )
				);
				View::pagination( $paged, 25, (int) $query->found_posts, $this->base_url( array( 'content_type' => $type ) ) );
			}
		);
	}

	/**
	 * Count per post in a tracking table over 30 days.
	 *
	 * @param string $table  bot_hits|referrals.
	 * @param string $column Date column.
	 * @return array post_id => count
	 */
	private function counts_by_post( $table, $column ) {
		global $wpdb;
		$tables = \LLMPulse\Install\Installer::tables();
		$name   = $tables[ $table ];
		$col    = 'hit_at' === $column ? 'hit_at' : 'visit_at';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table aggregate read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, COUNT(*) AS n FROM %i WHERE %i >= %s AND post_id > 0 GROUP BY post_id', $name, $col, gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['post_id'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * One post.
	 *
	 * @param int $post_id Post.
	 */
	private function post_detail( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! current_user_can( 'edit_post', $post_id ) ) {
			View::empty_state( __( 'Content not found.', 'llm-pulse' ) );
			return;
		}
		$i = PostInsights::get( $post_id );
		echo '<p><a href="' . esc_url( View::page_url( 'content' ) ) . '">← ' . esc_html__( 'All content', 'llm-pulse' ) . '</a> · <a href="' . esc_url( (string) get_edit_post_link( $post_id ) ) . '">' . esc_html__( 'Edit', 'llm-pulse' ) . '</a> · <a href="' . esc_url( (string) get_permalink( $post_id ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View', 'llm-pulse' ) . '</a></p>';
		echo '<h2>' . esc_html( get_the_title( $post ) ) . '</h2>';
		echo '<div class="llmpulse-kpis">';
		View::kpi( I18n::metric( 'citing_responses' ), $i['stats'] ? Format::number( $i['stats']['responses'] ) : '0', array(), __( 'AI answers citing this URL in the last 90 days.', 'llm-pulse' ), array(), 'citations' );
		View::kpi( I18n::metric( 'citation_rate' ), $i['stats'] ? Format::percent( $i['stats']['citation_rate'] ) : '–' );
		View::kpi( __( 'AI crawler visits', 'llm-pulse' ), Format::number( array_sum( wp_list_pluck( $i['bots'], 'hits' ) ) ) );
		View::kpi( __( 'Visits from AI', 'llm-pulse' ), Format::number( array_sum( wp_list_pluck( $i['referrals'], 'visits' ) ) ) );
		echo '</div>';
		if ( $i['error'] ) {
			echo '<div class="llmpulse-error llmpulse-error--warning"><p>' . esc_html( $i['error']['message'] ) . '</p></div>';
		}
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Prompts and AI models citing this page', 'llm-pulse' ),
			static function () use ( $i ) {
				if ( ! $i['published'] ) {
					View::empty_state( __( 'Publish this content to see how AI assistants cite it.', 'llm-pulse' ) );
					return;
				}
				if ( $i['models'] ) {
					echo '<div class="llmpulse-chips">';
					foreach ( $i['models'] as $m ) {
						echo '<span class="llmpulse-chip">';
						View::render_model( $m['model'] );
						echo ' ' . esc_html( (string) $m['count'] ) . '</span>';
					}
					echo '</div>';
				}
				View::table(
					array(
						'text'  => array(
							'label'  => __( 'Prompt', 'llm-pulse' ),
							'render' => static function ( $p ) {
								return '<a href="' . esc_url( $p['answer_url'] ) . '">' . esc_html( $p['text'] ) . '</a>';
							},
						),
						'model' => array(
							'label'  => __( 'AI model', 'llm-pulse' ),
							'render' => static function ( $p ) {
								return View::model( $p['model'] );
							},
						),
						'when'  => array( 'label' => __( 'When', 'llm-pulse' ) ),
					),
					$i['prompts'],
					array( 'empty' => __( 'No AI answer cited this page in the last 90 days.', 'llm-pulse' ) )
				);
				if ( $i['page'] ) {
					echo '<p>';
					if ( true === $i['page']['brand_mentioned'] ) {
						View::render_badge( __( 'The page names your brand', 'llm-pulse' ), 'good' );
					} elseif ( false === $i['page']['brand_mentioned'] ) {
						View::render_badge( __( 'The page does not name your brand', 'llm-pulse' ), 'bad' );
					}
					echo '</p>';
				}
			}
		);
		$this->section(
			__( 'AI crawlers and AI visits (30 days)', 'llm-pulse' ),
			static function () use ( $i ) {
				View::table(
					array(
						'name'      => array( 'label' => __( 'Crawler', 'llm-pulse' ) ),
						'hits'      => array(
							'label'   => __( 'Visits', 'llm-pulse' ),
							'numeric' => true,
						),
						'last_seen' => array( 'label' => __( 'Last visit', 'llm-pulse' ) ),
					),
					$i['bots'],
					array( 'empty' => __( 'No AI crawler visited this page yet.', 'llm-pulse' ) )
				);
				View::table(
					array(
						'name'   => array( 'label' => __( 'AI assistant', 'llm-pulse' ) ),
						'visits' => array(
							'label'   => __( 'Visits', 'llm-pulse' ),
							'numeric' => true,
						),
					),
					$i['referrals'],
					array( 'empty' => __( 'No visit from an AI assistant yet.', 'llm-pulse' ) )
				);
			}
		);
		echo '</div>';
		$this->optimize_section( $post, $i );
	}

	/**
	 * GEO Writer optimization of one post.
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $i    Insights.
	 */
	private function optimize_section( $post, array $i ) {
		$task = $i['task'];
		$this->section(
			__( 'Optimize for AI with GEO Writer', 'llm-pulse' ),
			static function () use ( $post, $task ) {
				// Only a task being generated has its result still coming: the API sends no result_data for one the team moved to review or in progress.
				if ( $task && ! $task['result'] && in_array( $task['status'], array( 'pending', 'processing' ), true ) ) {
					View::render_poller( '/status/task/' . rawurlencode( $task['id'] ), __( 'GEO Writer is analyzing this page against what AI assistants answer…', 'llm-pulse' ) );
				}
				if ( $task && $task['result'] ) {
					$r = $task['result'];
					if ( null !== $r['score'] ) {
						/* translators: %s: score. */
						echo '<p><strong>' . esc_html( sprintf( __( 'AI readiness of this page: %s/10', 'llm-pulse' ), $r['score'] ) ) . '</strong></p>';
					}
					echo '<div class="llmpulse-result">' . wp_kses_post( Markdown::to_html( (string) $r['assessment'] ) ) . '</div>';
					if ( $r['updates'] ) {
						echo '<h3>' . esc_html__( 'Priority updates', 'llm-pulse' ) . '</h3>';
						foreach ( $r['updates'] as $u ) {
							$prio = isset( $u['priority'] ) ? sanitize_key( $u['priority'] ) : 'medium';
							echo '<div class="llmpulse-item llmpulse-priority-' . esc_attr( $prio ) . '"><h3>' . esc_html( isset( $u['section'] ) ? $u['section'] : '' ) . ' ';
							View::render_status( $prio );
							echo '</h3><p>' . esc_html( isset( $u['current_issue'] ) ? $u['current_issue'] : '' ) . '</p><p><strong>' . esc_html( isset( $u['recommendation'] ) ? $u['recommendation'] : '' ) . '</strong></p></div>';
						}
					}
					if ( $r['additions'] || ! empty( $r['seo'] ) ) {
						View::form_start( 'content_apply', array( 'id' => 'llmpulse-apply-update' ) );
						echo '<input type="hidden" name="post_id" value="' . esc_attr( $post->ID ) . '" />';
						echo '<h3>' . esc_html__( 'Apply to this post', 'llm-pulse' ) . '</h3><p class="description">' . esc_html__( 'Selected sections are added at the end of the post. WordPress keeps a revision, so you can go back.', 'llm-pulse' ) . '</p>';
						foreach ( $r['additions'] as $add ) {
							echo '<div class="llmpulse-item"><label><input type="checkbox" name="additions[]" value="' . esc_attr( $add['index'] ) . '" checked /> <strong>' . esc_html( $add['topic'] ) . '</strong></label><p class="description">' . esc_html( $add['placement'] ) . '</p><div class="llmpulse-result">' . wp_kses_post( Markdown::to_html( (string) $add['text'] ) ) . '</div></div>';
						}
						if ( ! empty( $r['seo']['meta_description_recommendations'] ) ) {
							echo '<label><input type="checkbox" name="seo" value="1" checked /> ' . esc_html__( 'Apply the suggested SEO title and meta description', 'llm-pulse' ) . '</label><p class="description">' . esc_html( (string) $r['seo']['meta_description_recommendations'] ) . '</p>';
						}
						View::form_end( __( 'Apply to the post', 'llm-pulse' ) );
					}
				}
				if ( $post && 'publish' === $post->post_status && Capabilities::can_write() ) {
					View::form_start( 'content_optimize', array( 'id' => 'llmpulse-optimize' ) );
					echo '<input type="hidden" name="post_id" value="' . esc_attr( $post->ID ) . '" />';
					View::field( __( 'Instructions for GEO Writer (optional)', 'llm-pulse' ), '<textarea name="instructions" rows="2" class="large-text"></textarea>' );
					View::form_end( $task ? __( 'Analyze again', 'llm-pulse' ) : __( 'Analyze this page', 'llm-pulse' ), 'button button-primary' );
				}
			},
			array( 'id' => 'llmpulse-optimize-card' )
		);
	}

	/**
	 * Starts a GEO Writer update for a post.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function optimize( array $post ) {
		$id = Actions::int( $post, 'post_id' );
		$p  = get_post( $id );
		if ( ! $p || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'llm-pulse' ), 403 );
		}
		$body = array(
			'project_id'           => Api::pid(),
			'task_type'            => 'update',
			'custom_topic'         => wp_strip_all_tags( get_the_title( $p ) ),
			'existing_content'     => wp_strip_all_tags( (string) $p->post_content ),
			'existing_content_url' => get_permalink( $p ),
			'output_language_code' => I18n::post_language( $id ),
		);
		$instructions = Actions::textarea( $post, 'instructions' );
		if ( $instructions ) {
			$body['user_instructions'] = $instructions;
		}
		$task = Api::post( '/intelligence_tasks', $body );
		update_post_meta( $id, '_llmpulse_pending_task', \LLMPulse\Api\Api::task_ref( $task ) );
		Notices::flash( 'success', __( 'GEO Writer is analyzing this page. This takes a few minutes; the page refreshes when it is ready.', 'llm-pulse' ) );
		return View::page_url( 'content', array( 'post' => $id ) ) . '#llmpulse-optimize-card';
	}

	/**
	 * Applies the chosen update sections to the post.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function apply( array $post ) {
		$id = Actions::int( $post, 'post_id' );
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'llm-pulse' ), 403 );
		}
		$task_id = (string) get_post_meta( $id, '_llmpulse_pending_task', true );
		$task    = Api::fresh( '/intelligence_tasks/' . rawurlencode( $task_id ) );
		// Indexes start at 0, so they are read as plain digits rather than with Actions::ids().
		$indexes = array();
		foreach ( isset( $post['additions'] ) ? (array) $post['additions'] : array() as $value ) {
			if ( is_scalar( $value ) && ctype_digit( (string) $value ) ) {
				$indexes[] = (int) $value;
			}
		}
		$result = Importer::apply_update( $id, $task, $indexes, ! empty( $post['seo'] ) );
		if ( is_wp_error( $result ) ) {
			Notices::flash( 'error', $result->get_error_message() );
		} else {
			delete_post_meta( $id, '_llmpulse_pending_task' );
			Notices::flash( 'success', __( 'Changes applied. Review the post and publish when ready; the previous version is in its revisions.', 'llm-pulse' ), (string) get_edit_post_link( $id, 'raw' ), __( 'Edit post', 'llm-pulse' ) );
		}
		return View::page_url( 'content', array( 'post' => $id ) );
	}
}
