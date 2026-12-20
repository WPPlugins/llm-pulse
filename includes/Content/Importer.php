<?php
/**
 * Turns GEO Writer results into WordPress content: new drafts from articles,
 * briefs and analyses, and edits applied to existing posts from content
 * updates. Every change goes through wp_update_post, so WordPress keeps a
 * revision to go back to.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Content;

use LLMPulse\Support\I18n;
use LLMPulse\Support\Markdown;

defined( 'ABSPATH' ) || exit;

/**
 * GEO Writer result => blocks.
 */
final class Importer {

	/**
	 * Serialized blocks for a task result.
	 *
	 * @param array $task Task (task_type, result_data).
	 * @return string
	 */
	public static function blocks( array $task ) {
		$data = isset( $task['result_data'] ) && is_array( $task['result_data'] ) ? $task['result_data'] : array();
		$type = isset( $task['task_type'] ) ? $task['task_type'] : 'create';
		if ( 'create' === $type ) {
			return self::article_blocks( $data );
		}
		return self::generic_blocks( $data );
	}

	/**
	 * Article (create task) as blocks.
	 *
	 * @param array $data Result.
	 * @return string
	 */
	public static function article_blocks( array $data ) {
		$labels = isset( $data['labels'] ) && is_array( $data['labels'] ) ? $data['labels'] : array();
		$out    = '';
		if ( ! empty( $data['introduction'] ) ) {
			$out .= Markdown::to_blocks( (string) $data['introduction'] );
		}
		foreach ( isset( $data['sections'] ) && is_array( $data['sections'] ) ? $data['sections'] : array() as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			if ( ! empty( $section['heading'] ) ) {
				$out .= Markdown::serialize(
					array(
						'type'  => 'heading',
						'level' => 2,
						'text'  => (string) $section['heading'],
					)
				);
			}
			if ( ! empty( $section['content'] ) ) {
				$out .= Markdown::to_blocks( (string) $section['content'], 3 );
			}
			if ( ! empty( $section['key_points'] ) && is_array( $section['key_points'] ) ) {
				$out .= Markdown::serialize(
					array(
						'type'    => 'list',
						'ordered' => false,
						'items'   => array_map( 'strval', $section['key_points'] ),
					)
				);
			}
		}
		if ( ! empty( $data['conclusion'] ) ) {
			$out .= Markdown::to_blocks( (string) $data['conclusion'] );
		}
		if ( ! empty( $data['key_takeaways'] ) && is_array( $data['key_takeaways'] ) ) {
			$out .= Markdown::serialize(
				array(
					'type'  => 'heading',
					'level' => 2,
					'text'  => ! empty( $labels['key_takeaways'] ) ? $labels['key_takeaways'] : __( 'Key takeaways', 'llm-pulse' ),
				)
			);
			$out .= Markdown::serialize(
				array(
					'type'    => 'list',
					'ordered' => false,
					'items'   => array_map( 'strval', $data['key_takeaways'] ),
				)
			);
		}
		$out .= self::faq_blocks( isset( $data['faq'] ) ? $data['faq'] : array(), ! empty( $labels['faq'] ) ? $labels['faq'] : '' );
		return $out;
	}

	/**
	 * FAQ as heading + question/answer blocks.
	 *
	 * @param array  $faq     Entries.
	 * @param string $heading Heading text.
	 * @return string
	 */
	public static function faq_blocks( $faq, $heading = '' ) {
		$faq = is_array( $faq ) ? array_filter(
			$faq,
			static function ( $e ) {
				return is_array( $e ) && ! empty( $e['question'] );
			}
		) : array();
		if ( ! $faq ) {
			return '';
		}
		$out = Markdown::serialize(
			array(
				'type'  => 'heading',
				'level' => 2,
				'text'  => $heading ? $heading : __( 'Frequently asked questions', 'llm-pulse' ),
			)
		);
		foreach ( $faq as $entry ) {
			$out .= Markdown::serialize(
				array(
					'type'  => 'heading',
					'level' => 3,
					'text'  => (string) $entry['question'],
				),
				3
			);
			$out .= Markdown::to_blocks( isset( $entry['answer'] ) ? (string) $entry['answer'] : '' );
		}
		return $out;
	}

	/**
	 * Any other result: walks the JSON with its labels as headings.
	 *
	 * @param array $data Result.
	 * @return string
	 */
	public static function generic_blocks( array $data ) {
		$labels = isset( $data['labels'] ) && is_array( $data['labels'] ) ? $data['labels'] : array();
		$out    = '';
		foreach ( $data as $key => $value ) {
			if ( in_array( $key, array( 'labels', 'title', 'confidence', 'sources_used', 'editor_notes' ), true ) || null === $value || '' === $value || array() === $value ) {
				continue;
			}
			$heading = isset( $labels[ $key ] ) && is_string( $labels[ $key ] ) ? $labels[ $key ] : ucfirst( str_replace( '_', ' ', (string) $key ) );
			$out    .= Markdown::serialize(
				array(
					'type'  => 'heading',
					'level' => 2,
					'text'  => $heading,
				)
			);
			$out    .= self::value_blocks( $value, $labels );
		}
		return $out;
	}

	/**
	 * Blocks of one value.
	 *
	 * @param mixed $value  Value.
	 * @param array $labels Labels.
	 * @return string
	 */
	private static function value_blocks( $value, array $labels ) {
		if ( is_scalar( $value ) ) {
			return Markdown::to_blocks( (string) $value );
		}
		if ( ! is_array( $value ) ) {
			return '';
		}
		$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( $is_list && count( array_filter( $value, 'is_scalar' ) ) === count( $value ) ) {
			return Markdown::serialize(
				array(
					'type'    => 'list',
					'ordered' => false,
					'items'   => array_map( 'strval', $value ),
				)
			);
		}
		$out = '';
		foreach ( $value as $k => $item ) {
			if ( is_array( $item ) && ! $is_list ) {
				$out .= Markdown::serialize(
					array(
						'type'  => 'heading',
						'level' => 3,
						'text'  => isset( $labels[ $k ] ) ? $labels[ $k ] : ucfirst( str_replace( '_', ' ', (string) $k ) ),
					),
					3
				);
				$out .= self::value_blocks( $item, $labels );
				continue;
			}
			if ( is_array( $item ) ) {
				$title = '';
				foreach ( array( 'title', 'topic', 'heading', 'section', 'name', 'question', 'phase', 'outlet' ) as $t ) {
					if ( ! empty( $item[ $t ] ) && is_string( $item[ $t ] ) ) {
						$title = $item[ $t ];
						unset( $item[ $t ] );
						break;
					}
				}
				if ( $title ) {
					$out .= Markdown::serialize(
						array(
							'type'  => 'heading',
							'level' => 3,
							'text'  => $title,
						),
						3
					);
				}
				$lines = array();
				foreach ( $item as $ik => $iv ) {
					$label = isset( $labels[ $ik ] ) ? $labels[ $ik ] : ucfirst( str_replace( '_', ' ', (string) $ik ) );
					if ( is_scalar( $iv ) ) {
						$lines[] = '**' . $label . ':** ' . $iv;
					} elseif ( is_array( $iv ) ) {
						$lines[] = '**' . $label . ':** ' . implode( '; ', array_map( 'strval', array_filter( $iv, 'is_scalar' ) ) );
					}
				}
				if ( $lines ) {
					$out .= Markdown::serialize(
						array(
							'type'    => 'list',
							'ordered' => false,
							'items'   => $lines,
						)
					);
				}
				continue;
			}
			$out .= Markdown::to_blocks( '**' . ( isset( $labels[ $k ] ) ? $labels[ $k ] : ucfirst( str_replace( '_', ' ', (string) $k ) ) ) . ':** ' . $item );
		}
		return $out;
	}

	/**
	 * Creates a WordPress draft from a task.
	 *
	 * @param array  $task      Task.
	 * @param string $post_type Post type.
	 * @param int    $author    Author id.
	 * @return int|\WP_Error Post id.
	 */
	public static function create_draft( array $task, $post_type = 'post', $author = 0 ) {
		$data  = isset( $task['result_data'] ) && is_array( $task['result_data'] ) ? $task['result_data'] : array();
		$title = ! empty( $data['title'] ) ? (string) $data['title'] : ( ! empty( $task['title'] ) ? (string) $task['title'] : __( 'GEO Writer draft', 'llm-pulse' ) );
		$id    = wp_insert_post(
			array(
				'post_type'    => post_type_exists( $post_type ) ? $post_type : 'post',
				'post_status'  => 'draft',
				'post_title'   => wp_strip_all_tags( $title ),
				'post_content' => self::blocks( $task ),
				'post_excerpt' => ! empty( $data['meta_description'] ) ? wp_strip_all_tags( (string) $data['meta_description'] ) : '',
				'post_author'  => $author ? $author : get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, '_llmpulse_task_id', \LLMPulse\Api\Api::task_ref( $task ) );
		update_post_meta( $id, '_llmpulse_task_type', isset( $task['task_type'] ) ? $task['task_type'] : '' );
		update_post_meta( $id, '_llmpulse_origin', 'geo_writer' );
		if ( ! empty( $task['prompt_id'] ) ) {
			update_post_meta( $id, '_llmpulse_prompt_id', (int) $task['prompt_id'] );
		}
		if ( ! empty( $data['meta_description'] ) ) {
			self::set_meta_description( $id, (string) $data['meta_description'] );
		}
		self::set_language( $id, isset( $task['output_language_code'] ) ? (string) $task['output_language_code'] : '' );
		/**
		 * Fires after a GEO Writer task became a WordPress draft.
		 *
		 * @param int   $id   Post id.
		 * @param array $task Task.
		 */
		do_action( 'llmpulse_task_imported', $id, $task );
		return $id;
	}

	/**
	 * Applies a content update task to an existing post.
	 *
	 * @param int   $post_id   Post.
	 * @param array $task      Update task.
	 * @param array $additions Indexes of content_additions to insert.
	 * @param bool  $seo       Apply SEO title and meta description.
	 * @return true|\WP_Error
	 */
	public static function apply_update( $post_id, array $task, array $additions, $seo = true ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error( 'llmpulse_no_post', __( 'Post not found.', 'llm-pulse' ) );
		}
		$data    = isset( $task['result_data'] ) && is_array( $task['result_data'] ) ? $task['result_data'] : array();
		$content = $post->post_content;
		$list    = isset( $data['content_additions'] ) && is_array( $data['content_additions'] ) ? $data['content_additions'] : array();
		$added   = 0;
		foreach ( $additions as $index ) {
			if ( empty( $list[ $index ]['draft_content'] ) ) {
				continue;
			}
			$item     = $list[ $index ];
			$content .= "\n\n" . ( ! empty( $item['topic'] ) ? Markdown::serialize(
				array(
					'type'  => 'heading',
					'level' => 2,
					'text'  => (string) $item['topic'],
				)
			) : '' ) . Markdown::to_blocks( (string) $item['draft_content'] );
			++$added;
		}
		$update = array(
			'ID'           => $post_id,
			'post_content' => $content,
		);
		$description = $seo && ! empty( $data['seo_updates']['meta_description_recommendations'] ) ? (string) $data['seo_updates']['meta_description_recommendations'] : '';
		$title       = $seo && ! empty( $data['seo_updates']['title_recommendations'] ) && is_string( $data['seo_updates']['title_recommendations'] ) ? $data['seo_updates']['title_recommendations'] : '';
		if ( '' !== $description && '' === trim( $post->post_excerpt ) ) {
			$update['post_excerpt'] = wp_strip_all_tags( $description );
		}
		// A post that was never revised (imported, created by code) has no
		// revision of its current text: keep one before changing it.
		if ( wp_revisions_enabled( $post ) && ! wp_get_post_revisions( $post_id, array( 'fields' => 'ids' ) ) ) {
			wp_save_post_revision( $post_id );
		}
		$result = wp_update_post( $update, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// The SEO fields change only with the content, never on a failed update.
		if ( '' !== $description ) {
			self::set_meta_description( $post_id, $description );
		}
		if ( '' !== $title ) {
			self::set_seo_title( $post_id, $title );
		}
		update_post_meta( $post_id, '_llmpulse_last_update_task', \LLMPulse\Api\Api::task_ref( $task ) );
		update_post_meta( $post_id, '_llmpulse_last_update_at', time() );
		/**
		 * Fires after a GEO Writer update was applied to a post.
		 *
		 * @param int   $post_id Post.
		 * @param array $task    Task.
		 * @param int   $added   Sections added.
		 */
		do_action( 'llmpulse_task_applied', $post_id, $task, $added );
		return true;
	}

	/**
	 * Writes the meta description into the active SEO plugin.
	 *
	 * @param int    $post_id     Post.
	 * @param string $description Description.
	 */
	public static function set_meta_description( $post_id, $description ) {
		$description = wp_strip_all_tags( $description );
		update_post_meta( $post_id, '_llmpulse_meta_description', $description );
		if ( defined( 'WPSEO_VERSION' ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_metadesc', $description );
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			update_post_meta( $post_id, 'rank_math_description', $description );
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			update_post_meta( $post_id, '_seopress_titles_desc', $description );
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			update_post_meta( $post_id, '_aioseo_description', $description );
		}
	}

	/**
	 * Writes the SEO title into the active SEO plugin.
	 *
	 * @param int    $post_id Post.
	 * @param string $title   Title.
	 */
	public static function set_seo_title( $post_id, $title ) {
		$title = wp_strip_all_tags( $title );
		update_post_meta( $post_id, '_llmpulse_seo_title', $title );
		if ( defined( 'WPSEO_VERSION' ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_title', $title );
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			update_post_meta( $post_id, 'rank_math_title', $title );
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			update_post_meta( $post_id, '_seopress_titles_title', $title );
		}
	}

	/**
	 * Assigns the post language on multilingual sites.
	 *
	 * @param int    $post_id Post.
	 * @param string $lang    Two-letter code.
	 */
	public static function set_language( $post_id, $lang ) {
		if ( ! $lang ) {
			return;
		}
		if ( 'polylang' === I18n::multilingual_plugin() && function_exists( 'pll_set_post_language' ) && function_exists( 'pll_languages_list' ) ) {
			foreach ( (array) pll_languages_list( array( 'fields' => 'slug' ) ) as $slug ) {
				if ( 0 === strpos( $slug, $lang ) ) {
					pll_set_post_language( $post_id, $slug );
					return;
				}
			}
		}
	}
}
