<?php
/**
 * Open Graph and Twitter Card tags (only when no SEO plugin prints them).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Social tags feature.
 */
final class Social {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'wp_head', array( __CLASS__, 'tags' ), 5 );
	}

	/**
	 * Prints the tags.
	 */
	public static function tags() {
		$o     = Toolkit::options();
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title = wp_get_document_title();
		$desc  = Meta::current_description();
		$url   = '';
		$type  = 'website';
		$image = '';
		if ( is_singular() ) {
			$id    = (int) get_queried_object_id();
			$url   = (string) wp_get_canonical_url( $id );
			$type  = 'post' === get_post_type( $id ) ? 'article' : 'website';
			$custom = PostFields::title( $id );
			$plain  = wp_strip_all_tags( single_post_title( '', false ) );
			// The SEO title may hold %sep% %site% variables: fill them as in the title tag.
			$title = $custom ? Meta::render( $custom, $plain ) : $plain;
			$desc  = PostFields::description( $id );
			if ( is_front_page() ) {
				// A static front page shares what the title tag and description show.
				if ( '' !== trim( (string) $o['home_title'] ) ) {
					$title = Meta::render( (string) $o['home_title'], $site );
				}
				$desc = Meta::current_description();
			}
			$img   = (int) get_post_meta( $id, PostFields::OG_IMAGE, true );
			$image = Toolkit::image( $img ? $img : (int) get_post_thumbnail_id( $id ), 'large' );
		} elseif ( is_front_page() ) {
			$url = home_url( '/' );
		} elseif ( is_home() && get_option( 'page_for_posts' ) ) {
			$url = (string) get_permalink( (int) get_option( 'page_for_posts' ) );
		}
		if ( ! $image ) {
			$image = Toolkit::image( (int) $o['og_image'], 'large' );
		}
		$tags = array(
			'og:locale'    => get_locale(),
			'og:type'      => $type,
			'og:title'     => $title,
			'og:description' => $desc,
			'og:url'       => $url,
			'og:site_name' => $site,
			'og:image'     => $image,
		);
		if ( 'article' === $type ) {
			$tags['article:published_time'] = get_post_time( 'c', true, get_queried_object_id() );
			$tags['article:modified_time']  = get_post_modified_time( 'c', true, get_queried_object_id() );
		}
		foreach ( $tags as $property => $content ) {
			if ( '' !== (string) $content ) {
				echo '<meta property="' . esc_attr( $property ) . '" content="' . esc_attr( $content ) . '" />' . "\n";
			}
		}
		$twitter = array(
			'twitter:card'        => $image ? 'summary_large_image' : 'summary',
			'twitter:title'       => $title,
			'twitter:description' => $desc,
			'twitter:image'       => $image,
			'twitter:site'        => (string) $o['twitter_site'],
		);
		foreach ( $twitter as $name => $content ) {
			if ( '' !== (string) $content ) {
				echo '<meta name="' . esc_attr( $name ) . '" content="' . esc_attr( $content ) . '" />' . "\n";
			}
		}
	}
}
