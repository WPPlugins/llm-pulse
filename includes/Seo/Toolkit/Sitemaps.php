<?php
/**
 * Improves the WordPress core sitemap (wp-sitemap.xml) instead of replacing
 * it: last-modified dates, noindex content and empty taxonomies left out.
 * Never runs when an SEO plugin provides its own sitemap.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Sitemaps feature.
 */
final class Sitemaps {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_filter( 'wp_sitemaps_posts_entry', array( __CLASS__, 'post_entry' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'exclude_noindex' ) );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( __CLASS__, 'hide_empty' ) );
		add_filter( 'wp_sitemaps_add_provider', array( __CLASS__, 'drop_users' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies', array( __CLASS__, 'drop_noindex_taxonomies' ) );
	}

	/**
	 * Leaves out tag archives when they are noindex (Titles and meta): a sitemap
	 * must not list pages that ask not to be indexed.
	 *
	 * @param \WP_Taxonomy[] $taxonomies Taxonomies.
	 * @return \WP_Taxonomy[]
	 */
	public static function drop_noindex_taxonomies( $taxonomies ) {
		if ( Toolkit::active( 'meta' ) && ! empty( Toolkit::options()['noindex_tag'] ) ) {
			unset( $taxonomies['post_tag'] );
		}
		return $taxonomies;
	}

	/**
	 * Adds lastmod.
	 *
	 * @param array    $entry Entry.
	 * @param \WP_Post $post  Post.
	 * @return array
	 */
	public static function post_entry( $entry, $post ) {
		$entry['lastmod'] = get_post_modified_time( 'c', true, $post );
		return $entry;
	}

	/**
	 * Leaves out posts marked noindex (ours and other plugins' flags).
	 *
	 * @param array $args WP_Query args.
	 * @return array
	 */
	public static function exclude_noindex( $args ) {
		$args['has_password'] = false; // Password-protected pages show no content to crawlers (Yoast SEO and Rank Math leave them out too).
		$args['meta_query']   = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- sitemap generation.
			'relation' => 'AND',
			array(
				'relation' => 'OR',
				array(
					'key'     => PostFields::NOINDEX,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => PostFields::NOINDEX,
					'value'   => '1',
					'compare' => '!=',
				),
			),
			array(
				'relation' => 'OR',
				array(
					'key'     => '_yoast_wpseo_meta-robots-noindex',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_yoast_wpseo_meta-robots-noindex',
					'value'   => '1',
					'compare' => '!=',
				),
			),
			// The other flags PostFields::noindex() honours on the page itself.
			array(
				'relation' => 'OR',
				array(
					'key'     => 'rank_math_robots',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => 'rank_math_robots',
					'value'   => '"noindex"',
					'compare' => 'NOT LIKE',
				),
			),
			array(
				'relation' => 'OR',
				array(
					'key'     => '_seopress_robots_index',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_seopress_robots_index',
					'value'   => 'yes',
					'compare' => '!=',
				),
			),
		);
		return $args;
	}

	/**
	 * Hides empty terms.
	 *
	 * @param array $args Term query args.
	 * @return array
	 */
	public static function hide_empty( $args ) {
		$args['hide_empty'] = true;
		return $args;
	}

	/**
	 * Optionally drops the users sitemap (author archives are thin pages).
	 *
	 * @param \WP_Sitemaps_Provider $provider Provider.
	 * @param string                $name     Name.
	 * @return \WP_Sitemaps_Provider|false
	 */
	public static function drop_users( $provider, $name ) {
		if ( 'users' === $name && apply_filters( 'llmpulse_sitemap_drop_users', true ) ) {
			return false;
		}
		return $provider;
	}
}
