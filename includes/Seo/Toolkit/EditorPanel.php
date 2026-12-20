<?php
/**
 * SEO fields in the editor: a document panel in the block editor and a
 * metabox in the classic editor. Each part shows only when its feature is on
 * and no other SEO plugin owns it, so authors never see two SEO boxes.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Editor SEO panel.
 */
final class EditorPanel {

	const NONCE = 'llmpulse_seo_fields';

	/**
	 * Hooks.
	 */
	public static function register() {
		if ( ! self::parts() ) {
			return;
		}
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'block_editor' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'metabox' ), 10, 2 );
		add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
	}

	/**
	 * Active parts.
	 *
	 * @return array part => bool
	 */
	public static function parts() {
		return array_filter(
			array(
				'meta'          => Toolkit::active( 'meta' ),
				'social'        => Toolkit::active( 'social' ),
				'schema'        => Toolkit::active( 'schema' ),
				'custom_schema' => Toolkit::active( 'custom_schema' ),
				'analysis'      => Toolkit::active( 'analysis' ),
			)
		);
	}

	/**
	 * Post types that get the panel.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = get_post_types(
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		unset( $types['attachment'] );
		return array_values( (array) apply_filters( 'llmpulse_seo_post_types', $types ) );
	}

	/**
	 * Data for the scripts.
	 *
	 * @return array
	 */
	private static function data() {
		$o = Toolkit::options();
		return array(
			'parts'       => self::parts(),
			'template'    => (string) $o['title_template'],
			'separator'   => Toolkit::separator(),
			'site'        => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'tagline'     => wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ),
			'home'        => home_url( '/' ),
			'schemaTypes' => PostFields::schema_types(),
			'templates'   => CustomSchema::templates(),
			'prompts'     => self::prompts(),
			'labels'      => array(
				'good' => Analysis::status_label( 'good' ),
				'ok'   => Analysis::status_label( 'ok' ),
				'bad'  => Analysis::status_label( 'bad' ),
			),
			'keys'        => array(
				'title'       => PostFields::TITLE,
				'description' => PostFields::DESCRIPTION,
				'noindex'     => PostFields::NOINDEX,
				'nofollow'    => PostFields::NOFOLLOW,
				'canonical'   => PostFields::CANONICAL,
				'ogImage'     => PostFields::OG_IMAGE,
				'schemaType'  => PostFields::SCHEMA_TYPE,
				'schema'      => CustomSchema::META,
				'focus'       => Analysis::META_FOCUS,
			),
		);
	}

	/**
	 * Tracked prompts offered as targets (from the LLM Pulse cache; none when not connected).
	 *
	 * @return string[]
	 */
	private static function prompts() {
		if ( ! Toolkit::active( 'analysis' ) || ! \LLMPulse\Support\Settings::is_connected() ) {
			return array();
		}
		// The API pages at most 100 prompts per request.
		$data = \LLMPulse\Api\Api::try_get( '/dimensions/prompts', array( 'per_page' => 100 ), DAY_IN_SECONDS );
		$out  = array();
		foreach ( isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array() as $p ) {
			if ( is_array( $p ) && isset( $p['prompt_text'] ) && is_string( $p['prompt_text'] ) && '' !== $p['prompt_text'] ) {
				$out[] = $p['prompt_text'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Block editor panel.
	 */
	public static function block_editor() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->post_type, self::post_types(), true ) || ! post_type_supports( $screen->post_type, 'custom-fields' ) ) {
			return;
		}
		$deps = array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n', 'wp-editor', 'wp-block-editor', 'wp-core-data', 'wp-api-fetch' );
		wp_enqueue_script( 'llmpulse-seo-panel', LLMPULSE_URL . 'assets/js/seo-panel.js', $deps, LLMPULSE_VERSION, true );
		wp_set_script_translations( 'llmpulse-seo-panel', 'llm-pulse', LLMPULSE_DIR . 'languages' );
		wp_localize_script( 'llmpulse-seo-panel', 'llmpulseSeo', self::data() );
		wp_enqueue_style( 'llmpulse-editor', LLMPULSE_URL . 'assets/css/editor.css', array(), LLMPULSE_VERSION );
	}

	/**
	 * Classic editor metabox.
	 *
	 * @param string   $post_type Post type.
	 * @param \WP_Post $post      Post.
	 */
	public static function metabox( $post_type, $post = null ) {
		unset( $post );
		if ( ! in_array( $post_type, self::post_types(), true ) ) {
			return;
		}
		$screen = get_current_screen();
		// The block editor panel needs the fields in the REST API, which WordPress only
		// adds for types that support custom fields: the others keep this box.
		if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() && post_type_supports( $post_type, 'custom-fields' ) ) {
			return;
		}
		add_meta_box( 'llmpulse_seo', __( 'SEO (LLM Pulse)', 'llm-pulse' ), array( __CLASS__, 'render' ), $post_type, 'normal', 'high' );
		wp_enqueue_script( 'llmpulse-seo-metabox', LLMPULSE_URL . 'assets/js/seo-metabox.js', array(), LLMPULSE_VERSION, true );
	}

	/**
	 * Metabox body.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function render( $post ) {
		$parts = self::parts();
		wp_nonce_field( self::NONCE, '_llmpulse_seo_nonce' );
		$get = static function ( $key ) use ( $post ) {
			return get_post_meta( $post->ID, $key, true );
		};
		echo '<div class="llmpulse-seo-metabox">';
		if ( ! empty( $parts['analysis'] ) ) {
			$a = Analysis::for_post( $post );
			echo '<div class="llmpulse-analysis">';
			echo '<p class="llmpulse-analysis__lights">';
			Analysis::render_light( $a['seo']['score'], 'SEO' );
			echo ' ';
			Analysis::render_light( $a['geo']['score'], 'GEO' );
			echo '</p>';
			echo '<p><label for="llmpulse-seo-focus"><strong>' . esc_html__( 'Focus keyphrase or target prompt', 'llm-pulse' ) . '</strong></label><br><input type="text" id="llmpulse-seo-focus" name="llmpulse_seo[focus]" class="large-text" list="llmpulse-prompts" value="' . esc_attr( $get( Analysis::META_FOCUS ) ) . '" placeholder="' . esc_attr( Analysis::focus( $post->ID ) ) . '" /></p>';
			echo '<datalist id="llmpulse-prompts">';
			foreach ( self::prompts() as $prompt ) {
				echo '<option value="' . esc_attr( $prompt ) . '"></option>';
			}
			echo '</datalist>';
			foreach ( array( 'geo' => 'GEO', 'seo' => 'SEO' ) as $k => $label ) {
				echo '<details' . ( 'geo' === $k ? ' open' : '' ) . '><summary><strong>' . esc_html( $label ) . '</strong> · ' . esc_html( Analysis::status_label( $a[ $k ]['status'] ) ) . ' (' . (int) $a[ $k ]['score'] . ')</summary><ul class="llmpulse-checks">';
				foreach ( $a[ $k ]['checks'] as $c ) {
					echo '<li class="is-' . esc_attr( $c['status'] ) . '"><span class="llmpulse-light__dot" aria-hidden="true"></span> ' . esc_html( $c['text'] ) . '</li>';
				}
				echo '</ul></details>';
			}
			echo '<p class="description">' . esc_html__( 'Updated when you save.', 'llm-pulse' ) . '</p></div>';
		}
		if ( ! empty( $parts['meta'] ) ) {
			echo '<p><label for="llmpulse-seo-title"><strong>' . esc_html__( 'SEO title', 'llm-pulse' ) . '</strong></label><br><input type="text" id="llmpulse-seo-title" name="llmpulse_seo[title]" class="large-text" data-llmpulse-count="60" value="' . esc_attr( $get( PostFields::TITLE ) ) . '" placeholder="' . esc_attr( Meta::render( (string) Toolkit::options()['title_template'], wp_strip_all_tags( $post->post_title ) ) ) . '" /><span class="description">' . esc_html( sprintf( /* translators: %s: list of variables. */ __( 'Variables: %s.', 'llm-pulse' ), '%title%, %sep%, %site%, %tagline%, %page%' ) ) . '</span></p>';
			echo '<p><label for="llmpulse-seo-desc"><strong>' . esc_html__( 'Meta description', 'llm-pulse' ) . '</strong></label><br><textarea id="llmpulse-seo-desc" name="llmpulse_seo[description]" rows="3" class="large-text" data-llmpulse-count="158" placeholder="' . esc_attr( PostFields::description( $post->ID ) ) . '">' . esc_textarea( $get( PostFields::DESCRIPTION ) ) . '</textarea></p>';
			echo '<p><label><input type="checkbox" name="llmpulse_seo[noindex]" value="1"' . checked( (bool) $get( PostFields::NOINDEX ), true, false ) . ' /> ' . esc_html__( 'Hide from search engines (noindex)', 'llm-pulse' ) . '</label> &nbsp; <label><input type="checkbox" name="llmpulse_seo[nofollow]" value="1"' . checked( (bool) $get( PostFields::NOFOLLOW ), true, false ) . ' /> ' . esc_html__( 'Do not follow links (nofollow)', 'llm-pulse' ) . '</label></p>';
			echo '<p><label for="llmpulse-seo-canonical"><strong>' . esc_html__( 'Canonical URL', 'llm-pulse' ) . '</strong></label><br><input type="url" id="llmpulse-seo-canonical" name="llmpulse_seo[canonical]" class="large-text" value="' . esc_attr( $get( PostFields::CANONICAL ) ) . '" placeholder="' . esc_attr( (string) get_permalink( $post ) ) . '" /></p>';
		}
		if ( ! empty( $parts['social'] ) ) {
			echo '<p><label for="llmpulse-seo-og"><strong>' . esc_html__( 'Share image (attachment ID)', 'llm-pulse' ) . '</strong></label><br><input type="number" min="0" id="llmpulse-seo-og" name="llmpulse_seo[og_image]" class="small-text" value="' . esc_attr( $get( PostFields::OG_IMAGE ) ? $get( PostFields::OG_IMAGE ) : '' ) . '" /> <span class="description">' . esc_html__( 'Empty: the featured image.', 'llm-pulse' ) . '</span></p>';
		}
		if ( ! empty( $parts['schema'] ) ) {
			echo '<p><label for="llmpulse-seo-type"><strong>' . esc_html__( 'Structured data type', 'llm-pulse' ) . '</strong></label><br><select id="llmpulse-seo-type" name="llmpulse_seo[schema_type]">';
			foreach ( PostFields::schema_types() as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $get( PostFields::SCHEMA_TYPE ), $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></p>';
		}
		if ( ! empty( $parts['custom_schema'] ) ) {
			echo '<p><label for="llmpulse-seo-schema"><strong>' . esc_html__( 'Custom structured data (JSON-LD)', 'llm-pulse' ) . '</strong></label><br><textarea id="llmpulse-seo-schema" name="llmpulse_seo[schema]" rows="8" class="large-text code">' . esc_textarea( $get( CustomSchema::META ) ) . '</textarea><span class="description">' . esc_html( sprintf( /* translators: %s: list of variables. */ __( 'Variables: %s. Invalid JSON is not saved.', 'llm-pulse' ), '{{title}}, {{url}}, {{description}}, {{image}}, {{date_published}}, {{date_modified}}, {{author}}, {{site_name}}, {{site_url}}, {{logo}}, {{org_id}}' ) ) . '</span></p>';
			echo '<p><select class="llmpulse-schema-template" data-target="llmpulse-seo-schema"><option value="">' . esc_html__( 'Insert a template…', 'llm-pulse' ) . '</option>';
			foreach ( CustomSchema::templates() as $key => $json ) {
				echo '<option value="' . esc_attr( $json ) . '">' . esc_html( $key ) . '</option>';
			}
			echo '</select></p>';
		}
		echo '</div>';
	}

	/**
	 * Saves the classic metabox.
	 *
	 * @param int      $post_id Post.
	 * @param \WP_Post $post    Post.
	 */
	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['_llmpulse_seo_nonce'], $_POST['llmpulse_seo'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_llmpulse_seo_nonce'] ) ), self::NONCE ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! in_array( $post->post_type, self::post_types(), true ) ) {
			return;
		}
		if ( ! is_array( $_POST['llmpulse_seo'] ) ) {
			return;
		}
		$in = map_deep( wp_unslash( $_POST['llmpulse_seo'] ), 'sanitize_textarea_field' );
		// The canonical URL and the JSON-LD keep percent-encoded characters, which sanitize_textarea_field() deletes.
		$in['canonical'] = isset( $_POST['llmpulse_seo']['canonical'] ) && is_string( $_POST['llmpulse_seo']['canonical'] ) ? esc_url_raw( wp_unslash( $_POST['llmpulse_seo']['canonical'] ) ) : '';
		$in['schema']    = isset( $_POST['llmpulse_seo']['schema'] ) && is_string( $_POST['llmpulse_seo']['schema'] ) ? wp_strip_all_tags( wp_unslash( $_POST['llmpulse_seo']['schema'] ) ) : '';
		$parts = self::parts();
		$set   = static function ( $key, $value ) use ( $post_id ) {
			if ( '' === $value || false === $value || 0 === $value ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, $value );
			}
		};
		if ( ! empty( $parts['meta'] ) ) {
			$set( PostFields::TITLE, sanitize_text_field( isset( $in['title'] ) ? $in['title'] : '' ) );
			$set( PostFields::DESCRIPTION, sanitize_textarea_field( isset( $in['description'] ) ? $in['description'] : '' ) );
			$set( PostFields::NOINDEX, ! empty( $in['noindex'] ) ? '1' : '' );
			$set( PostFields::NOFOLLOW, ! empty( $in['nofollow'] ) ? '1' : '' );
			$set( PostFields::CANONICAL, esc_url_raw( isset( $in['canonical'] ) ? $in['canonical'] : '' ) );
		}
		if ( ! empty( $parts['social'] ) ) {
			$set( PostFields::OG_IMAGE, absint( isset( $in['og_image'] ) ? $in['og_image'] : 0 ) );
		}
		if ( ! empty( $parts['schema'] ) ) {
			$set( PostFields::SCHEMA_TYPE, PostFields::sanitize_schema_type( isset( $in['schema_type'] ) ? $in['schema_type'] : '' ) );
		}
		if ( ! empty( $parts['custom_schema'] ) ) {
			$set( CustomSchema::META, CustomSchema::sanitize( isset( $in['schema'] ) ? $in['schema'] : '' ) );
		}
		if ( ! empty( $parts['analysis'] ) ) {
			$set( Analysis::META_FOCUS, sanitize_text_field( isset( $in['focus'] ) ? $in['focus'] : '' ) );
		}
	}
}
