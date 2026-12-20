<?php
/**
 * Works with Yoast SEO and Rank Math instead of against them: adds the brand's
 * profiles from LLM Pulse (sameAs) to their Organization and an FAQPage piece
 * when the content has a FAQ section and they do not already produce one.
 * Uses only their public filters; prints nothing of its own.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Augment feature.
 */
final class Augment {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_filter( 'wpseo_schema_organization_social_profiles', array( __CLASS__, 'yoast_profiles' ) );
		add_filter( 'wpseo_schema_person', array( __CLASS__, 'yoast_person' ), 10, 2 );
		add_filter( 'wpseo_schema_graph', array( __CLASS__, 'yoast_graph' ), 20 );
		// After Rank Math adds the publisher (10), before it folds FAQ data into WebPage (99).
		add_filter( 'rank_math/json_ld', array( __CLASS__, 'rank_math' ), 20, 2 );
	}

	/**
	 * Merges sameAs URLs.
	 *
	 * @param array $piece Organization piece.
	 * @return array
	 */
	public static function with_same_as( $piece ) {
		if ( ! is_array( $piece ) ) {
			return $piece;
		}
		$have           = isset( $piece['sameAs'] ) ? (array) $piece['sameAs'] : array();
		$piece['sameAs'] = array_values( array_unique( array_merge( $have, Toolkit::same_as() ) ) );
		if ( ! $piece['sameAs'] ) {
			unset( $piece['sameAs'] );
		}
		return $piece;
	}

	/**
	 * Yoast: social profiles of the Organization (company sites).
	 *
	 * @param array $profiles URLs.
	 * @return array
	 */
	public static function yoast_profiles( $profiles ) {
		return array_values( array_unique( array_merge( (array) $profiles, Toolkit::same_as() ) ) );
	}

	/**
	 * Yoast: the site's own Person (person sites have no Organization).
	 *
	 * @param array  $data    Piece.
	 * @param object $context Yoast meta tags context.
	 * @return array
	 */
	public static function yoast_person( $data, $context = null ) {
		$ref = is_object( $context ) && isset( $context->site_represents_reference ) ? $context->site_represents_reference : false;
		if ( is_array( $data ) && is_array( $ref ) && isset( $data['@id'], $ref['@id'] ) && $data['@id'] === $ref['@id'] ) {
			return self::with_same_as( $data );
		}
		return $data;
	}

	/**
	 * Yoast: adds FAQPage when the page has a FAQ section and no FAQ piece.
	 *
	 * @param array $graph Graph pieces.
	 * @return array
	 */
	public static function yoast_graph( $graph ) {
		return self::add_faq( $graph );
	}

	/**
	 * Rank Math: Organization sameAs and FAQ.
	 *
	 * @param array $data   Entities keyed by name.
	 * @param mixed $jsonld Rank Math JsonLD instance.
	 * @return array
	 */
	public static function rank_math( $data, $jsonld = null ) {
		unset( $jsonld );
		if ( ! is_array( $data ) ) {
			return $data;
		}
		if ( isset( $data['publisher'] ) && is_array( $data['publisher'] ) ) {
			$data['publisher'] = self::with_same_as( $data['publisher'] );
		}
		$with = self::add_faq( array_values( $data ) );
		if ( count( $with ) > count( $data ) ) {
			$data['llmpulse_faq'] = end( $with );
		}
		return $data;
	}

	/**
	 * Appends an FAQPage when none exists.
	 *
	 * @param array $graph Pieces.
	 * @return array
	 */
	public static function add_faq( $graph ) {
		if ( ! is_array( $graph ) || ! is_singular() || empty( Toolkit::options()['faq_schema'] ) ) {
			return $graph;
		}
		foreach ( $graph as $piece ) {
			$type = isset( $piece['@type'] ) ? (array) $piece['@type'] : array();
			if ( in_array( 'FAQPage', $type, true ) ) {
				return $graph;
			}
		}
		$post = get_queried_object();
		$faq  = $post instanceof \WP_Post && '' === (string) $post->post_password ? Schema::faq( $post ) : array();
		if ( $faq ) {
			$url     = (string) get_permalink( $post );
			$graph[] = array(
				'@type'      => 'FAQPage',
				'@id'        => $url . '#faq',
				'mainEntity' => $faq,
			);
		}
		return $graph;
	}
}
