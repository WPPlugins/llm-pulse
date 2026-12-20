<?php
/**
 * Titles, meta description, robots and canonical (only when no SEO plugin
 * covers them). Builds on WordPress core: document title filters, the
 * wp_robots API and the core canonical, so themes keep working unchanged.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Meta tags feature.
 */
final class Meta {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_filter( 'pre_get_document_title', array( __CLASS__, 'title' ), 15 );
		add_filter( 'document_title_separator', array( __CLASS__, 'separator' ) );
		add_action( 'wp_head', array( __CLASS__, 'description_tag' ), 1 );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
		add_filter( 'get_canonical_url', array( __CLASS__, 'canonical' ), 10, 2 );
		add_action( 'wp_head', array( __CLASS__, 'home_canonical' ), 2 );
		add_action( 'template_redirect', array( __CLASS__, 'attachment_redirect' ), 1 );
	}

	/**
	 * Sends attachment pages to the file (thin pages search engines dislike).
	 */
	public static function attachment_redirect() {
		if ( ! is_attachment() || empty( Toolkit::options()['redirect_attachment'] ) ) {
			return;
		}
		$id     = (int) get_queried_object_id();
		$parent = (int) wp_get_post_parent_id( $id );
		$url    = $parent && 'publish' === get_post_status( $parent ) ? get_permalink( $parent ) : wp_get_attachment_url( $id );
		if ( $url ) {
			// The file may live on a CDN host, which wp_safe_redirect() would refuse.
			wp_redirect( $url, 301, 'LLM Pulse' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- URL built by WordPress from the attachment.
			exit;
		}
	}

	/**
	 * Separator.
	 *
	 * @return string
	 */
	public static function separator() {
		return Toolkit::separator();
	}

	/**
	 * Document title.
	 *
	 * @param string $title Title from earlier filters.
	 * @return string
	 */
	public static function title( $title ) {
		if ( '' !== $title ) {
			return $title;
		}
		$o = Toolkit::options();
		if ( is_front_page() && ! is_paged() ) {
			if ( '' !== trim( (string) $o['home_title'] ) ) {
				return self::render( (string) $o['home_title'], wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
			}
			if ( is_page() ) {
				$custom = PostFields::title( (int) get_queried_object_id() );
				return '' !== $custom ? self::render( $custom, wp_strip_all_tags( single_post_title( '', false ) ) ) : '';
			}
			return '';
		}
		if ( is_home() && ! is_front_page() ) {
			// The posts page uses the SEO title written for that page.
			$blog   = (int) get_option( 'page_for_posts' );
			$custom = $blog ? PostFields::title( $blog ) : '';
			return '' !== $custom ? self::render( self::paged( $custom ), wp_strip_all_tags( single_post_title( '', false ) ) ) : '';
		}
		if ( is_singular() ) {
			$id     = (int) get_queried_object_id();
			$custom = PostFields::title( $id );
			$plain  = wp_strip_all_tags( single_post_title( '', false ) );
			return self::render( self::paged( '' !== $custom ? $custom : (string) $o['title_template'] ), $plain );
		}
		$archive = self::paged( (string) $o['archive_template'] );
		if ( is_category() || is_tag() || is_tax() ) {
			return self::render( $archive, wp_strip_all_tags( single_term_title( '', false ) ) );
		}
		if ( is_post_type_archive() ) {
			return self::render( $archive, wp_strip_all_tags( post_type_archive_title( '', false ) ) );
		}
		if ( is_author() ) {
			$author = get_queried_object();
			return $author instanceof \WP_User ? self::render( $archive, $author->display_name ) : '';
		}
		return '';
	}

	/**
	 * Adds the page number to a template without %page% on page 2 and beyond,
	 * as WordPress does, so paginated archives do not share one title.
	 *
	 * @param string $template Template.
	 * @return string
	 */
	private static function paged( $template ) {
		$paged = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
		if ( $paged < 2 || false !== strpos( $template, '%page%' ) ) {
			return $template;
		}
		if ( false !== strpos( $template, '%title%' ) ) {
			return str_replace( '%title%', '%title% %sep% %page%', $template );
		}
		return false !== strpos( $template, '%site%' ) ? str_replace( '%site%', '%page% %sep% %site%', $template ) : $template . ' %sep% %page%';
	}

	/**
	 * Fills a title template: %title% %sep% %site% %tagline% %page%.
	 *
	 * @param string $template Template.
	 * @param string $title    Page title.
	 * @param string $site     Site name (default: site title).
	 * @return string
	 */
	public static function render( $template, $title, $site = null ) {
		$paged = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
		$out   = strtr(
			$template,
			array(
				'%title%'   => $title,
				'%sep%'     => Toolkit::separator(),
				'%site%'    => null === $site ? wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) : $site,
				'%tagline%' => wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ),
				/* translators: %d: page number. */
				'%page%'    => $paged > 1 ? sprintf( __( 'Page %d', 'llm-pulse' ), $paged ) : '',
			)
		);
		$sep = preg_quote( Toolkit::separator(), '/' );
		$out = preg_replace( '/(\s*' . $sep . '\s*){2,}/u', ' ' . Toolkit::separator() . ' ', $out );
		$out = preg_replace( '/^(\s*' . $sep . '\s*)+|(\s*' . $sep . '\s*)+$/u', '', $out );
		return trim( preg_replace( '/\s+/u', ' ', $out ) );
	}

	/**
	 * Description of the current request.
	 *
	 * @return string
	 */
	public static function current_description() {
		$o = Toolkit::options();
		if ( is_front_page() ) {
			if ( '' !== trim( (string) $o['home_description'] ) ) {
				return (string) $o['home_description'];
			}
			if ( is_page() ) {
				return PostFields::description( (int) get_queried_object_id() );
			}
			return wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES );
		}
		if ( is_home() ) {
			$blog = (int) get_option( 'page_for_posts' );
			return $blog ? PostFields::description( $blog ) : '';
		}
		if ( is_singular() ) {
			return PostFields::description( (int) get_queried_object_id() );
		}
		if ( is_category() || is_tag() || is_tax() ) {
			return wp_strip_all_tags( term_description() );
		}
		if ( is_author() ) {
			return wp_strip_all_tags( get_the_author_meta( 'description', (int) get_queried_object_id() ) );
		}
		return '';
	}

	/**
	 * Prints the meta description.
	 */
	public static function description_tag() {
		$desc = trim( self::current_description() );
		if ( '' !== $desc ) {
			echo '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
		}
	}

	/**
	 * Robots directives.
	 *
	 * @param array $robots Directives.
	 * @return array
	 */
	public static function robots( array $robots ) {
		$blog = is_home() && ! is_front_page() ? (int) get_option( 'page_for_posts' ) : 0;
		if ( is_singular() || $blog ) {
			$id = $blog ? $blog : (int) get_queried_object_id();
			if ( PostFields::noindex( $id ) ) {
				$robots['noindex'] = true;
				unset( $robots['max-image-preview'] );
			}
			if ( PostFields::nofollow( $id ) ) {
				$robots['nofollow'] = true;
			}
		}
		$o       = Toolkit::options();
		$noindex = ( is_author() && ! empty( $o['noindex_author'] ) )
			|| ( is_date() && ! empty( $o['noindex_date'] ) )
			|| ( is_tag() && ! empty( $o['noindex_tag'] ) )
			|| ( is_paged() && ( is_category() || is_tag() || is_author() || is_date() || is_tax() ) && ! empty( $o['noindex_paged'] ) );
		if ( ! $noindex && ! empty( $o['noindex_empty_terms'] ) && ( is_category() || is_tag() || is_tax() ) ) {
			$term    = get_queried_object();
			$noindex = $term instanceof \WP_Term && 0 === (int) $term->count;
		}
		if ( $noindex ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['max-image-preview'] );
		}
		return $robots;
	}

	/**
	 * Custom canonical of a post.
	 *
	 * @param string   $url  Canonical.
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function canonical( $url, $post ) {
		$custom = $post ? PostFields::canonical( $post->ID ) : '';
		return $custom ? $custom : $url;
	}

	/**
	 * Canonical for the blog home and term archives (core prints singular only).
	 */
	public static function home_canonical() {
		if ( is_singular() || is_404() || is_search() ) {
			return;
		}
		$url = '';
		if ( is_front_page() || is_home() ) {
			$blog = (int) get_option( 'page_for_posts' );
			$url  = is_front_page() ? home_url( '/' ) : ( $blog && ! is_paged() && PostFields::canonical( $blog ) ? PostFields::canonical( $blog ) : get_permalink( $blog ) );
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			$link = $term ? get_term_link( $term ) : '';
			$url  = is_wp_error( $link ) ? '' : $link;
		}
		if ( $url && is_paged() ) {
			$url = trailingslashit( $url ) . user_trailingslashit( 'page/' . (int) get_query_var( 'paged' ), 'paged' );
		}
		if ( $url ) {
			echo '<link rel="canonical" href="' . esc_url( $url ) . '" />' . "\n";
		}
	}
}
