<?php
/**
 * RSS feed protection: credits the original post in every feed item.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Feed feature.
 */
final class Feed {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_filter( 'the_content_feed', array( __CLASS__, 'append' ) );
		add_filter( 'the_excerpt_rss', array( __CLASS__, 'append' ) );
	}

	/**
	 * Default text.
	 *
	 * @return string
	 */
	public static function default_text() {
		/* translators: 1: %post_link% placeholder, 2: %site_link% placeholder. Keep both placeholders as they are. */
		return sprintf( __( 'The post %1$s first appeared on %2$s.', 'llm-pulse' ), '%post_link%', '%site_link%' );
	}

	/**
	 * Adds the credit line.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function append( $content ) {
		if ( ! is_feed() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post ) {
			return $content;
		}
		$o    = Toolkit::options();
		$text = '' !== trim( (string) $o['feed_after'] ) ? (string) $o['feed_after'] : self::default_text();
		$html = strtr(
			esc_html( $text ),
			array(
				'%post_link%' => '<a href="' . esc_url( get_permalink( $post ) ) . '">' . esc_html( wp_strip_all_tags( get_the_title( $post ) ) ) . '</a>',
				'%site_link%' => '<a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) . '</a>',
			)
		);
		return $content . '<p>' . $html . '</p>';
	}
}
