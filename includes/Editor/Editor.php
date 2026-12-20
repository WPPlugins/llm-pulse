<?php
/**
 * Block editor sidebar ("LLM Pulse") and a classic editor metabox.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Editor;

use LLMPulse\Admin\PostsColumns;
use LLMPulse\Admin\View;
use LLMPulse\Content\CitationSync;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Editor integration.
 */
final class Editor {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'block_editor' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'metabox' ) );
	}

	/**
	 * Enqueues the sidebar in the block editor.
	 */
	public static function block_editor() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->post_type, PostsColumns::post_types(), true ) || ! Settings::is_connected() || ! ( Capabilities::can_view() || Capabilities::can_write() ) ) {
			return;
		}
		$deps = array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n', 'wp-blocks', 'wp-editor', 'wp-edit-post', 'wp-primitives' );
		wp_enqueue_script( 'llmpulse-editor', LLMPULSE_URL . 'assets/js/editor.js', $deps, LLMPULSE_VERSION, true );
		wp_set_script_translations( 'llmpulse-editor', 'llm-pulse', LLMPULSE_DIR . 'languages' );
		wp_enqueue_style( 'llmpulse-editor', LLMPULSE_URL . 'assets/css/editor.css', array(), LLMPULSE_VERSION );
		wp_localize_script(
			'llmpulse-editor',
			'llmpulseEditor',
			array(
				'canWrite' => Capabilities::can_write(),
				'icon'     => LLMPULSE_URL . 'assets/img/llmpulse-mark.svg',
				'adminUrl' => admin_url( 'admin.php' ),
				'metrics'  => array(
					'citations'     => I18n::metric( 'citations' ),
					'citation_rate' => I18n::metric( 'citation_rate' ),
					'responses'     => I18n::metric( 'citing_responses' ),
					'avg_position'  => I18n::metric( 'avg_position' ),
				),
			)
		);
	}

	/**
	 * Classic editor metabox (only where the block editor is not used).
	 *
	 * @param string $post_type Post type.
	 */
	public static function metabox( $post_type ) {
		if ( ! in_array( $post_type, PostsColumns::post_types(), true ) || ! Settings::is_connected() || ! Capabilities::can_view() ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return;
		}
		add_meta_box( 'llmpulse_insights', __( 'LLM Pulse: AI visibility of this page', 'llm-pulse' ), array( __CLASS__, 'render_metabox' ), $post_type, 'side', 'default' );
	}

	/**
	 * Metabox body.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function render_metabox( $post ) {
		$count  = get_post_meta( $post->ID, CitationSync::META_COUNT, true );
		$models = get_post_meta( $post->ID, CitationSync::META_MODELS, true );
		if ( 'publish' !== $post->post_status ) {
			echo '<p>' . esc_html__( 'Publish this page to see how AI assistants cite it.', 'llm-pulse' ) . '</p>';
		} else {
			/* translators: %s: number of AI answers. */
			echo '<p><strong>' . esc_html( sprintf( _n( 'Cited in %s AI answer in the last 90 days.', 'Cited in %s AI answers in the last 90 days.', (int) $count, 'llm-pulse' ), number_format_i18n( (int) $count ) ) ) . '</strong></p>';
			if ( is_array( $models ) && $models ) {
				echo '<ul>';
				foreach ( $models as $model => $n ) {
					echo '<li>';
					View::render_model( $model );
					echo ': ' . esc_html( number_format_i18n( (int) $n ) ) . '</li>';
				}
				echo '</ul>';
			}
		}
		echo '<p><a class="button" href="' . esc_url( View::page_url( 'content', array( 'post' => $post->ID ) ) ) . '">' . esc_html__( 'Full AI insights', 'llm-pulse' ) . '</a></p>';
		if ( Capabilities::can_write() && 'publish' === $post->post_status ) {
			// No nested form inside the post form: the Content page holds the action.
			echo '<p><a class="button button-primary" href="' . esc_url( View::page_url( 'content', array( 'post' => $post->ID ) ) . '#llmpulse-optimize' ) . '">' . esc_html__( 'Optimize for AI with GEO Writer', 'llm-pulse' ) . '</a></p>';
		}
	}
}
