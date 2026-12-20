<?php
/**
 * GEO Writer: create tasks, follow them, edit and revert their text, import
 * them as WordPress drafts or send them through LLM Pulse's WordPress
 * connection.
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
use LLMPulse\Content\Importer;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * GEO Writer page.
 */
final class GeoWriter extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'geo-writer';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'GEO Writer', 'llm-pulse' );
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/intelligence_tasks' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$w = Capabilities::WRITE;
		return array(
			'task_create' => array( $w, array( __CLASS__, 'create' ) ),
			'task_import' => array( $w, array( __CLASS__, 'import' ) ),
			'task_edit'   => array( $w, array( __CLASS__, 'edit' ) ),
			'task_revert' => array( $w, array( __CLASS__, 'revert' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		if ( $this->arg( 'task' ) ) {
			$this->detail( sanitize_text_field( $this->arg( 'task' ) ) );
			return;
		}
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'Your GEO Writer tasks', 'llm-pulse' ),
			function () {
				$type   = $this->arg( 'task_type' );
				$query  = array(
					'page'     => $this->paged(),
					'per_page' => 20,
				);
				if ( isset( I18n::task_types()[ $type ] ) ) {
					$query['task_type'] = $type;
				}
				$data = Api::get( '/intelligence_tasks', $query );
				echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-geo-writer" />';
				View::render_select( 'task_type', array_merge( array( '' => __( 'All types', 'llm-pulse' ) ), I18n::task_types() ), $type );
				echo ' <button class="button">' . esc_html__( 'Filter', 'llm-pulse' ) . '</button></form>';
				View::table(
					array(
						'title'  => array(
							'label'  => __( 'Task', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$id = \LLMPulse\Api\Api::task_ref( $r );
								return '<a href="' . esc_url( View::page_url( 'geo-writer', array( 'task' => $id ) ) ) . '"><strong>' . esc_html( $r['title'] ? $r['title'] : $r['prompt_text'] ) . '</strong></a><br><small>' . esc_html( isset( I18n::task_types()[ $r['task_type'] ] ) ? I18n::task_types()[ $r['task_type'] ] : $r['task_type'] ) . '</small>';
							},
						),
						'status' => array(
							'label'  => __( 'Status', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::status( $r['status'] );
							},
						),
						'words'  => array(
							'label'   => __( 'Words', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( isset( $r['word_count'] ) ? $r['word_count'] : null ) );
							},
						),
						'date'   => array(
							'label'  => __( 'Created', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::date( $r['created_at'] ) );
							},
						),
					),
					self::rows( $data ),
					array( 'empty' => __( 'No GEO Writer tasks yet. Create your first one.', 'llm-pulse' ) )
				);
				View::pagination( $this->paged(), 20, isset( $data['total'] ) ? $data['total'] : 0, $this->base_url( array( 'task_type' => $type ) ) );
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		if ( Capabilities::can_write() ) {
			$this->section(
				__( 'New task', 'llm-pulse' ),
				function () {
					$this->create_form();
				},
				array( 'id' => 'llmpulse-new-task' )
			);
		}
		echo '</div>';
	}

	/**
	 * Task creation form.
	 */
	private function create_form() {
		$account = Api::try_get( '/account' );
		$quota   = isset( $account['limits']['intelligence_tasks'] ) ? $account['limits']['intelligence_tasks'] : array();
		if ( isset( $quota['remaining'] ) && null !== $quota['remaining'] ) {
			echo '<p>';
			/* translators: %s: number of tasks. */
			View::render_badge( sprintf( _n( '%s task left this month', '%s tasks left this month', (int) $quota['remaining'], 'llm-pulse' ), number_format_i18n( (int) $quota['remaining'] ) ), 'info' );
			echo '</p>';
		}
		$prompts = array( '' => __( 'No prompt: use a topic', 'llm-pulse' ) );
		$summary = Api::try_get( '/metrics/prompt_summary', array( 'range' => 90, 'per_page' => 100, 'sort' => 'mention_rate', 'sort_dir' => 'asc' ) );
		foreach ( self::rows( $summary ) as $p ) {
			/* translators: 1: prompt, 2: mention rate. */
			$prompts[ $p['prompt_id'] ] = sprintf( __( '%1$s (%2$s)', 'llm-pulse' ), Format::excerpt( $p['prompt_text'], 70 ), Format::percent( $p['mention_rate'], 0 ) );
		}
		$langs = array();
		foreach ( array_unique( array_merge( array( Settings::get( 'project_language', I18n::site_language() ) ), I18n::site_languages() ) ) as $l ) {
			if ( $l ) {
				$langs[ $l ] = I18n::language( $l );
			}
		}
		$posts = array( '' => __( 'Choose a page to update', 'llm-pulse' ) );
		foreach ( get_posts( array( 'numberposts' => 100, 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish' ) ) as $p ) {
			$posts[ $p->ID ] = get_the_title( $p );
		}
		View::form_start( 'task_create', array( 'id' => 'llmpulse-task-create' ) );
		View::field( __( 'What do you need?', 'llm-pulse' ), View::select( 'task_type', array_diff_key( I18n::task_types(), array( 'product_listing' => 1 ) ), 'create' ) );
		View::field( __( 'Prompt to win', 'llm-pulse' ), View::select( 'prompt_id', $prompts, $this->arg( 'prompt' ), array( 'class' => 'llmpulse-wide-select' ) ), __( 'Sorted by lowest Mention Rate: the prompts where you most need content.', 'llm-pulse' ) );
		View::field( __( 'Or a topic', 'llm-pulse' ), '<input type="text" name="custom_topic" class="large-text" value="' . esc_attr( $this->arg( 'topic' ) ) . '" />' );
		View::field( __( 'Page to update (for content updates)', 'llm-pulse' ), View::select( 'post_id', $posts, '' ) );
		View::field( __( 'Instructions (optional)', 'llm-pulse' ), '<textarea name="user_instructions" rows="3" class="large-text"></textarea>' );
		View::field( __( 'Language', 'llm-pulse' ), View::select( 'output_language_code', $langs, Settings::get( 'project_language', I18n::site_language() ) ) );
		View::form_end( __( 'Create task', 'llm-pulse' ) );
	}

	/**
	 * Task detail.
	 *
	 * @param string $id Task id.
	 */
	private function detail( $id ) {
		$task = Api::fresh( '/intelligence_tasks/' . rawurlencode( $id ) );
		echo '<p><a href="' . esc_url( View::page_url( 'geo-writer' ) ) . '">← ' . esc_html__( 'All tasks', 'llm-pulse' ) . '</a></p>';
		$done = Api::task_ready( $task );
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			$task['title'] ? $task['title'] : __( 'GEO Writer task', 'llm-pulse' ),
			static function () use ( $task, $done, $id ) {
				echo '<div class="llmpulse-meta-list">';
				View::render_status( $task['status'] );
				echo '<span>' . esc_html( isset( I18n::task_types()[ $task['task_type'] ] ) ? I18n::task_types()[ $task['task_type'] ] : $task['task_type'] ) . '</span>';
				if ( ! empty( $task['word_count'] ) ) {
					/* translators: %s: words. */
					echo '<span>' . esc_html( sprintf( _n( '%s word', '%s words', (int) $task['word_count'], 'llm-pulse' ), number_format_i18n( (int) $task['word_count'] ) ) ) . '</span>';
				}
				if ( ! empty( $task['manually_edited_at'] ) ) {
					View::render_badge( __( 'Edited by hand', 'llm-pulse' ), 'info' );
				}
				echo '</div>';
				if ( ! $done ) {
					// Only a generation in flight is worth waiting for: a task the team moved to review or in progress comes without its result.
					if ( in_array( $task['status'], array( 'pending', 'processing' ), true ) ) {
						View::render_poller( '/status/task/' . rawurlencode( $id ), __( 'GEO Writer is writing. It reads the AI answers and cited pages for your prompt, then writes. This takes 2 to 5 minutes.', 'llm-pulse' ) );
					}
					if ( ! empty( $task['error_message'] ) ) {
						echo '<p class="description">' . esc_html( $task['error_message'] ) . '</p>';
					}
					return;
				}
				echo '<div class="llmpulse-result">' . wp_kses_post( Importer::blocks( $task ) ) . '</div>';
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'Use it', 'llm-pulse' ),
			function () use ( $task, $done, $id ) {
				if ( ! $done || ! Capabilities::can_write() ) {
					echo '<p class="description">' . esc_html__( 'Actions appear when the task is completed.', 'llm-pulse' ) . '</p>';
					return;
				}
				View::render_action_form(
					'task_import',
					array( 'id' => $id ),
					__( 'Create a WordPress draft', 'llm-pulse' ),
					array(
						'class' => 'button button-primary',
						'inner' => static function () {
							View::render_select(
								'post_type',
								array(
									'post' => __( 'Post', 'llm-pulse' ),
									'page' => __( 'Page', 'llm-pulse' ),
								),
								'post'
							);
							echo ' ';
						},
					)
				);
				$imported = get_posts(
					array(
						'post_type'   => 'any',
						'post_status' => 'any',
						'numberposts' => 5,
						'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small lookup.
							array(
								'key'     => '_llmpulse_task_id',
								'value'   => array_values( array_unique( array_filter( array( (string) $id, \LLMPulse\Api\Api::task_ref( $task ), isset( $task['public_id'] ) ? (string) $task['public_id'] : '' ) ) ) ), // Drafts imported before by public id too.
								'compare' => 'IN',
							),
						),
					)
				);
				foreach ( $imported as $p ) {
					echo '<p>';
					View::render_badge( __( 'Imported', 'llm-pulse' ), 'good' );
					/* translators: %s: post title. */
					echo ' <a href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '">' . esc_html( sprintf( __( 'Draft: %s', 'llm-pulse' ), get_the_title( $p ) ) ) . '</a></p>';
				}
				if ( ! empty( $task['manually_edited_at'] ) ) {
					View::render_action_form( 'task_revert', array( 'id' => $id ), __( 'Restore the generated version', 'llm-pulse' ), array( 'class' => 'button-link', 'confirm' => __( 'Discard every manual edit of this task?', 'llm-pulse' ) ) );
				}
				$this->edit_form( $task, $id );
			}
		);
		echo '</div>';
	}

	/**
	 * Edit form for the main text fields.
	 *
	 * @param array  $task Task.
	 * @param string $id   Task id.
	 */
	private function edit_form( array $task, $id ) {
		$data   = $task['result_data'];
		$fields = array();
		foreach ( array( 'title', 'meta_description', 'introduction', 'conclusion', 'overall_assessment', 'summary' ) as $k ) {
			if ( isset( $data[ $k ] ) && is_string( $data[ $k ] ) ) {
				$fields[ $k ] = $data[ $k ];
			}
		}
		foreach ( isset( $data['sections'] ) && is_array( $data['sections'] ) ? $data['sections'] : array() as $i => $section ) {
			if ( isset( $section['heading'] ) && is_string( $section['heading'] ) ) {
				$fields[ 'sections.' . $i . '.heading' ] = $section['heading'];
			}
			if ( isset( $section['content'] ) && is_string( $section['content'] ) ) {
				$fields[ 'sections.' . $i . '.content' ] = $section['content'];
			}
		}
		if ( ! $fields ) {
			return;
		}
		echo '<details><summary>' . esc_html__( 'Edit the text', 'llm-pulse' ) . '</summary>';
		View::form_start( 'task_edit', array( 'id' => 'llmpulse-task-edit' ) );
		echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '" /><input type="hidden" name="result_version" value="' . esc_attr( isset( $task['result_version'] ) ? $task['result_version'] : '' ) . '" />';
		foreach ( $fields as $path => $value ) {
			$rows = strlen( $value ) > 160 ? 6 : 2;
			View::field( $path, '<textarea name="edits[' . esc_attr( $path ) . ']" rows="' . (int) $rows . '" class="large-text">' . esc_textarea( $value ) . '</textarea>' );
		}
		View::form_end( __( 'Save edits in LLM Pulse', 'llm-pulse' ), 'button' );
		echo '</details>';
	}

	/**
	 * Creates a task.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function create( array $post ) {
		$type = sanitize_key( Actions::text( $post, 'task_type' ) );
		if ( ! isset( I18n::task_types()[ $type ] ) || 'product_listing' === $type ) {
			$type = 'create';
		}
		$body   = array(
			'project_id' => Api::pid(),
			'task_type'  => $type,
		);
		$prompt = Actions::int( $post, 'prompt_id' );
		$topic  = Actions::text( $post, 'custom_topic' );
		if ( $prompt ) {
			$body['prompt_id'] = $prompt;
		}
		if ( $topic ) {
			$body['custom_topic'] = $topic;
		}
		$instr = Actions::textarea( $post, 'user_instructions' );
		if ( $instr ) {
			$body['user_instructions'] = $instr;
		}
		$lang = sanitize_key( Actions::text( $post, 'output_language_code' ) );
		if ( $lang ) {
			$body['output_language_code'] = $lang;
		}
		$post_id = Actions::int( $post, 'post_id' );
		if ( 'update' === $type && $post_id && current_user_can( 'edit_post', $post_id ) ) {
			$p                            = get_post( $post_id );
			$body['existing_content']     = wp_strip_all_tags( (string) $p->post_content );
			$body['existing_content_url'] = get_permalink( $p );
			if ( ! $prompt && ! $topic ) {
				$body['custom_topic'] = wp_strip_all_tags( get_the_title( $p ) );
			}
		}
		if ( ! $prompt && empty( $body['custom_topic'] ) && ! $instr ) {
			Notices::flash( 'error', __( 'Choose a prompt or write a topic.', 'llm-pulse' ) );
			return View::page_url( 'geo-writer' );
		}
		$task = Api::post( '/intelligence_tasks', $body );
		Notices::flash( 'success', __( 'Task created. GEO Writer is on it.', 'llm-pulse' ) );
		return View::page_url( 'geo-writer', array( 'task' => \LLMPulse\Api\Api::task_ref( $task ) ) );
	}

	/**
	 * Imports a task as a draft.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function import( array $post ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'llm-pulse' ), 403 );
		}
		$id   = sanitize_text_field( (string) $post['id'] );
		$task = Api::fresh( '/intelligence_tasks/' . rawurlencode( $id ) );
		$type   = sanitize_key( Actions::text( $post, 'post_type' ) );
		$type   = in_array( $type, array( 'post', 'page' ), true ) ? $type : 'post';
		$object = get_post_type_object( $type );
		if ( ! $object || ! current_user_can( $object->cap->create_posts ) ) {
			// Only a type the user may create themselves, as the REST import does.
			$type = 'post';
		}
		$new = Importer::create_draft( $task, $type );
		if ( is_wp_error( $new ) ) {
			Notices::flash( 'error', $new->get_error_message() );
			return null;
		}
		Notices::flash( 'success', __( 'Draft created. Review it, add images and publish when ready.', 'llm-pulse' ), (string) get_edit_post_link( $new, 'raw' ), __( 'Edit draft', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Saves text edits.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function edit( array $post ) {
		$id    = sanitize_text_field( (string) $post['id'] );
		$edits = array();
		foreach ( isset( $post['edits'] ) && is_array( $post['edits'] ) ? $post['edits'] : array() as $path => $value ) {
			if ( preg_match( '/^[a-z_]+(\.\d+\.[a-z_]+)?$/', (string) $path ) && is_string( $value ) ) {
				// Browsers submit textareas with CRLF line endings: normalize them so untouched fields are not reported as edited.
				$edits[ $path ] = sanitize_textarea_field( str_replace( array( "\r\n", "\r" ), "\n", $value ) );
			}
		}
		try {
			$result = Api::patch(
				'/intelligence_tasks/' . rawurlencode( $id ),
				array(
					'project_id'     => Api::pid(),
					'result_version' => Actions::text( $post, 'result_version' ),
					'edits'          => $edits,
				)
			);
		} catch ( ApiError $e ) {
			if ( 'ERR_STALE_CONTENT' === $e->error_code ) {
				Notices::flash( 'warning', __( 'The task was regenerated since you opened it. Your edits were not saved: review the new version and edit again.', 'llm-pulse' ) );
				return null;
			}
			throw $e;
		}
		$changed = isset( $result['changed_paths'] ) ? count( (array) $result['changed_paths'] ) : 0;
		/* translators: %d: fields. */
		Notices::flash( 'success', sprintf( _n( '%d field updated.', '%d fields updated.', $changed, 'llm-pulse' ), $changed ) );
		return null;
	}

	/**
	 * Reverts manual edits.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function revert( array $post ) {
		Api::post( '/intelligence_tasks/' . rawurlencode( sanitize_text_field( (string) $post['id'] ) ) . '/revert', array(), array( 'project_id' => Api::pid() ) );
		Notices::flash( 'success', __( 'The generated version is back.', 'llm-pulse' ) );
		return null;
	}
}
