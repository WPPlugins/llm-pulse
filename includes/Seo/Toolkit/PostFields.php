<?php
/**
 * Per-post SEO fields, and reading them with fallbacks to the fields other SEO
 * plugins leave behind, so switching from (or to) Yoast SEO, Rank Math,
 * SEOPress or All in One SEO loses nothing.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Post meta for the SEO toolkit.
 */
final class PostFields {

	const TITLE       = '_llmpulse_seo_title';
	const DESCRIPTION = '_llmpulse_meta_description';
	const NOINDEX     = '_llmpulse_noindex';
	const NOFOLLOW    = '_llmpulse_nofollow';
	const CANONICAL   = '_llmpulse_canonical';
	const OG_IMAGE    = '_llmpulse_og_image';
	const SCHEMA_TYPE = '_llmpulse_schema_type';

	/**
	 * Registers the meta for the REST API (block editor).
	 */
	public static function register_meta() {
		$fields = array(
			self::TITLE       => array( 'string', 'sanitize_text_field' ),
			self::DESCRIPTION => array( 'string', 'sanitize_textarea_field' ),
			self::NOINDEX     => array( 'boolean', 'rest_sanitize_boolean' ),
			self::NOFOLLOW    => array( 'boolean', 'rest_sanitize_boolean' ),
			self::CANONICAL   => array( 'string', 'esc_url_raw' ),
			self::OG_IMAGE    => array( 'integer', 'absint' ),
			self::SCHEMA_TYPE => array( 'string', array( __CLASS__, 'sanitize_schema_type' ) ),
			CustomSchema::META => array( 'string', array( CustomSchema::class, 'sanitize' ) ),
			Analysis::META_FOCUS => array( 'string', 'sanitize_text_field' ),
		);
		foreach ( $fields as $key => $def ) {
			register_post_meta(
				'',
				$key,
				array(
					'type'              => $def[0],
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => $def[1],
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
						unset( $allowed, $meta_key );
						return current_user_can( 'edit_post', $post_id );
					},
				)
			);
		}
	}

	/**
	 * First non-empty meta value among keys.
	 *
	 * @param int      $post_id Post.
	 * @param string[] $keys    Keys in priority order.
	 * @param bool     $text    Title or description: skip values with any plugin's variables.
	 * @return string
	 */
	private static function first( $post_id, array $keys, $text = false ) {
		foreach ( $keys as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			$value = trim( $value );
			$vars  = $text ? self::has_variables( $value ) : ( false !== strpos( $value, '%%' ) || false !== strpos( $value, '%title%' ) );
			if ( ! $vars ) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * Whether a title or description holds variables only its own plugin can fill:
	 * %%title%% (Yoast SEO), %focuskw% (Rank Math, SEOPress), #post_title (All in One SEO).
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function has_variables( $value ) {
		return (bool) preg_match( '/%%[a-z_]+%%|%[a-z_]+%|#[a-z]+_[a-z_]+/i', (string) $value );
	}

	/**
	 * Custom SEO title of a post (ours, then other plugins' literal titles).
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	public static function title( $post_id ) {
		$own = trim( (string) get_post_meta( $post_id, self::TITLE, true ) );
		if ( '' !== $own ) {
			return $own; // May hold %title% %sep% %site% variables.
		}
		return self::first( $post_id, array( '_yoast_wpseo_title', 'rank_math_title', '_seopress_titles_title' ), true );
	}

	/**
	 * Schema types a page can declare.
	 *
	 * @return array type => label.
	 */
	public static function schema_types() {
		return array(
			''            => __( 'Default for this content type', 'llm-pulse' ),
			'none'        => __( 'None (WebPage only)', 'llm-pulse' ),
			'Article'     => 'Article',
			'BlogPosting' => 'BlogPosting',
			'NewsArticle' => 'NewsArticle',
			'TechArticle' => 'TechArticle',
			'WebPage'     => 'WebPage',
			'AboutPage'   => 'AboutPage',
			'ContactPage' => 'ContactPage',
			'FAQPage'     => 'FAQPage',
			'CollectionPage' => 'CollectionPage',
			'ProfilePage' => 'ProfilePage',
		);
	}

	/**
	 * Sanitizes a schema type.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function sanitize_schema_type( $value ) {
		return isset( self::schema_types()[ (string) $value ] ) ? (string) $value : '';
	}

	/**
	 * Meta description of a post: field, other plugins' field, excerpt, content.
	 *
	 * @param int  $post_id  Post.
	 * @param bool $fallback Build one from the content when none is set.
	 * @return string
	 */
	public static function description( $post_id, $fallback = true ) {
		$value = self::first( $post_id, array( self::DESCRIPTION, '_yoast_wpseo_metadesc', 'rank_math_description', '_seopress_titles_desc' ), true );
		if ( '' !== $value || ! $fallback ) {
			return $value;
		}
		$post = get_post( $post_id );
		if ( ! $post || '' !== (string) $post->post_password ) {
			return ''; // The excerpt and content of a password-protected post are not public.
		}
		$text = has_excerpt( $post ) ? $post->post_excerpt : wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $post->post_content ) ) );
		$text = trim( preg_replace( '/\s+/', ' ', $text ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > 158 ) {
			$cut  = mb_substr( $text, 0, 155 );
			$text = mb_substr( $cut, 0, (int) mb_strrpos( $cut, ' ' ) ) . '…';
		}
		return $text;
	}

	/**
	 * Whether a post asks not to be indexed (ours or other plugins' flags).
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	public static function noindex( $post_id ) {
		if ( get_post_meta( $post_id, self::NOINDEX, true ) ) {
			return true;
		}
		if ( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) ) {
			return true;
		}
		$rm = get_post_meta( $post_id, 'rank_math_robots', true );
		if ( is_array( $rm ) && in_array( 'noindex', $rm, true ) ) {
			return true;
		}
		return 'yes' === get_post_meta( $post_id, '_seopress_robots_index', true );
	}

	/**
	 * Whether links of a post should not be followed.
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	public static function nofollow( $post_id ) {
		if ( get_post_meta( $post_id, self::NOFOLLOW, true ) ) {
			return true;
		}
		if ( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow', true ) ) {
			return true;
		}
		$rm = get_post_meta( $post_id, 'rank_math_robots', true );
		return is_array( $rm ) && in_array( 'nofollow', $rm, true );
	}

	/**
	 * Custom canonical URL of a post.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	public static function canonical( $post_id ) {
		return esc_url_raw( self::first( $post_id, array( self::CANONICAL, '_yoast_wpseo_canonical', 'rank_math_canonical_url', '_seopress_robots_canonical' ) ) );
	}

	/**
	 * Where titles and descriptions are written: the plugin that owns them, so
	 * there is only ever one set of values that matters.
	 *
	 * @return array { owner, title, description } meta keys ('' when not writable).
	 */
	public static function write_target() {
		$active = Compat::active();
		$map    = array(
			'yoast'    => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ),
			'rankmath' => array( 'rank_math_title', 'rank_math_description' ),
			'seopress' => array( '_seopress_titles_title', '_seopress_titles_desc' ),
			'tsf'      => array( '_genesis_title', '_genesis_description' ),
		);
		foreach ( $map as $key => $keys ) {
			if ( isset( $active[ $key ] ) ) {
				return array(
					'owner'       => $active[ $key ],
					'title'       => $keys[0],
					'description' => $keys[1],
				);
			}
		}
		if ( $active ) {
			return array(
				'owner'       => reset( $active ),
				'title'       => '',
				'description' => '',
			);
		}
		return array(
			'owner'       => '',
			'title'       => self::TITLE,
			'description' => self::DESCRIPTION,
		);
	}
}
