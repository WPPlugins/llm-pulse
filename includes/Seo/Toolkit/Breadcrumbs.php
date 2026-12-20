<?php
/**
 * Breadcrumbs: trail builder (also used by the schema graph), shortcode and block.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Breadcrumbs feature.
 */
final class Breadcrumbs {

	/**
	 * Hooks.
	 */
	public static function register() {
		self::register_output();
	}

	/**
	 * The shortcode and block always answer, so content that uses them never
	 * shows raw text. With Yoast SEO or Rank Math active, their breadcrumbs
	 * are rendered instead (they also own the BreadcrumbList data).
	 */
	public static function register_output() {
		if ( ! shortcode_exists( 'llmpulse_breadcrumbs' ) ) {
			add_shortcode( 'llmpulse_breadcrumbs', array( __CLASS__, 'render' ) );
			add_action( 'init', array( __CLASS__, 'block' ) );
		}
	}

	/**
	 * Registers a server-rendered block.
	 */
	public static function block() {
		register_block_type(
			'llmpulse/breadcrumbs',
			array(
				'render_callback' => array( __CLASS__, 'render' ),
				'editor_script'   => 'llmpulse-blocks-editor',
			)
		);
	}

	/**
	 * Trail for the current request: [ [name, url], ... ].
	 *
	 * @return array
	 */
	public static function trail() {
		$trail = array( array( __( 'Home', 'llm-pulse' ), home_url( '/' ) ) );
		if ( is_front_page() ) {
			return $trail;
		}
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( 'post' === $post->post_type ) {
				$blog = (int) get_option( 'page_for_posts' );
				if ( $blog ) {
					$trail[] = array( wp_strip_all_tags( get_the_title( $blog ) ), get_permalink( $blog ) );
				}
				$cats = get_the_category( $post->ID );
				if ( $cats ) {
					foreach ( array_reverse( get_ancestors( $cats[0]->term_id, 'category' ) ) as $ancestor ) {
						$term    = get_term( $ancestor, 'category' );
						$trail[] = array( $term->name, get_term_link( $term ) );
					}
					$trail[] = array( $cats[0]->name, get_term_link( $cats[0] ) );
				}
			} elseif ( 'product' === $post->post_type && function_exists( 'wc_get_page_id' ) ) {
				$shop = (int) wc_get_page_id( 'shop' );
				if ( $shop > 0 ) {
					$trail[] = array( wp_strip_all_tags( get_the_title( $shop ) ), get_permalink( $shop ) );
				}
			} else {
				foreach ( array_reverse( get_post_ancestors( $post ) ) as $ancestor ) {
					$trail[] = array( wp_strip_all_tags( get_the_title( $ancestor ) ), get_permalink( $ancestor ) );
				}
			}
			$trail[] = array( wp_strip_all_tags( get_the_title( $post ) ), '' );
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			foreach ( array_reverse( get_ancestors( $term->term_id, $term->taxonomy ) ) as $ancestor ) {
				$t       = get_term( $ancestor, $term->taxonomy );
				$trail[] = array( $t->name, get_term_link( $t ) );
			}
			$trail[] = array( $term->name, '' );
		} elseif ( is_search() ) {
			/* translators: %s: search terms. */
			$trail[] = array( sprintf( __( 'Search results for "%s"', 'llm-pulse' ), get_search_query() ), '' );
		} elseif ( is_author() ) {
			$trail[] = array( get_the_author_meta( 'display_name', (int) get_queried_object_id() ), '' );
		} elseif ( is_404() ) {
			$trail[] = array( __( 'Page not found', 'llm-pulse' ), '' );
		}
		foreach ( $trail as $i => $crumb ) {
			if ( is_wp_error( $crumb[1] ) ) {
				$trail[ $i ][1] = '';
			}
		}
		/**
		 * Filters the breadcrumb trail.
		 *
		 * @param array $trail [ [name, url] ].
		 */
		return apply_filters( 'llmpulse_breadcrumbs', $trail );
	}

	/**
	 * Breadcrumb HTML.
	 *
	 * @return string
	 */
	public static function render() {
		if ( function_exists( 'yoast_breadcrumb' ) && Compat::owner( 'breadcrumbs' ) ) {
			return (string) yoast_breadcrumb( '<nav class="llmpulse-breadcrumbs">', '</nav>', false );
		}
		if ( function_exists( 'rank_math_get_breadcrumbs' ) && Compat::owner( 'breadcrumbs' ) ) {
			return (string) rank_math_get_breadcrumbs();
		}
		if ( ! Toolkit::active( 'breadcrumbs' ) && ! Toolkit::wanted( 'breadcrumbs' ) ) {
			return '';
		}
		$trail = self::trail();
		if ( count( $trail ) < 2 ) {
			return '';
		}
		$parts = array();
		foreach ( $trail as $crumb ) {
			$parts[] = $crumb[1] ? '<a href="' . esc_url( $crumb[1] ) . '">' . esc_html( $crumb[0] ) . '</a>' : '<span aria-current="page">' . esc_html( $crumb[0] ) . '</span>';
		}
		return '<nav class="llmpulse-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumbs', 'llm-pulse' ) . '">' . implode( ' <span class="sep" aria-hidden="true">›</span> ', $parts ) . '</nav>';
	}
}
