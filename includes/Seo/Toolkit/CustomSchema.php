<?php
/**
 * Custom structured data: site-wide JSON-LD and JSON-LD per page, with
 * templates and {{variables}} filled from the page. The JSON is decoded and
 * encoded again before output, so it can never break out of its script tag.
 * It only prints what the site owner wrote, so it is safe next to any SEO
 * plugin.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Custom schema feature.
 */
final class CustomSchema {

	const META = '_llmpulse_schema';

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'wp_head', array( __CLASS__, 'output' ), 21 );
	}

	/**
	 * Decodes and validates JSON-LD.
	 *
	 * @param string $json JSON.
	 * @return array|\WP_Error Decoded data.
	 */
	public static function parse( $json ) {
		$json = trim( (string) $json );
		if ( '' === $json ) {
			return array();
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			/* translators: %s: JSON parser message. */
			return new \WP_Error( 'llmpulse_schema_json', sprintf( __( 'This is not valid JSON: %s', 'llm-pulse' ), json_last_error_msg() ) );
		}
		$items = isset( $data['@graph'] ) ? $data['@graph'] : ( array_keys( $data ) === range( 0, count( $data ) - 1 ) ? $data : array( $data ) );
		foreach ( (array) $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['@type'] ) ) {
				return new \WP_Error( 'llmpulse_schema_type', __( 'Every item needs a "@type" (for example "FAQPage").', 'llm-pulse' ) );
			}
		}
		return $data;
	}

	/**
	 * Sanitizes stored JSON (invalid JSON is not saved).
	 *
	 * @param string $json JSON.
	 * @return string
	 */
	public static function sanitize( $json ) {
		$data = self::parse( $json );
		if ( is_wp_error( $data ) || ! $data ) {
			return '';
		}
		return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Variables available in templates.
	 *
	 * @param \WP_Post|null $post Post.
	 * @return array
	 */
	public static function variables( $post = null ) {
		$vars = array(
			'{{site_name}}' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'{{site_url}}'  => home_url( '/' ),
			'{{logo}}'      => Toolkit::logo(),
			'{{org_id}}'    => self::org_id(),
		);
		if ( $post instanceof \WP_Post ) {
			$author = get_userdata( (int) $post->post_author );
			$vars  += array(
				'{{title}}'          => wp_strip_all_tags( get_the_title( $post ) ),
				'{{url}}'            => (string) get_permalink( $post ),
				'{{description}}'    => PostFields::description( $post->ID ),
				'{{image}}'          => Toolkit::image( (int) get_post_thumbnail_id( $post ) ),
				'{{date_published}}' => (string) get_post_time( 'c', true, $post ),
				'{{date_modified}}'  => (string) get_post_modified_time( 'c', true, $post ),
				'{{author}}'         => $author ? $author->display_name : '',
			);
		}
		// JSON-LD is not HTML: "Barista&#8217;s" must reach it as "Barista’s".
		return Schema::decode( $vars );
	}

	/**
	 * Page variables on requests without a post (home, archives): the page's
	 * own title, address and description instead of the literal {{title}}.
	 *
	 * @return array
	 */
	private static function request_variables() {
		return Schema::decode(
			array(
				'{{title}}'          => is_front_page() ? wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) : wp_strip_all_tags( wp_get_document_title() ),
				'{{url}}'            => is_front_page() ? home_url( '/' ) : (string) get_pagenum_link( 1, false ),
				'{{description}}'    => Meta::current_description(),
				'{{image}}'          => '',
				'{{date_published}}' => '',
				'{{date_modified}}'  => '',
				'{{author}}'         => '',
			)
		);
	}

	/**
	 * The @id of what the site represents in the graph printed on the page:
	 * Yoast SEO and Rank Math use their own for a person.
	 *
	 * @return string
	 */
	public static function org_id() {
		if ( ! Toolkit::active( 'schema' ) ) {
			$active = Compat::active();
			if ( isset( $active['yoast'] ) && function_exists( 'YoastSEO' ) ) {
				try {
					$ref = YoastSEO()->meta->for_current_page()->site_represents_reference;
					if ( is_array( $ref ) && ! empty( $ref['@id'] ) ) {
						return (string) $ref['@id'];
					}
				} catch ( \Throwable $e ) {
					unset( $e ); // No page context (admin, CLI): keep the default.
				}
			} elseif ( isset( $active['rankmath'] ) ) {
				$titles = get_option( 'rank-math-options-titles', array() );
				if ( is_array( $titles ) && isset( $titles['knowledgegraph_type'] ) && 'person' === $titles['knowledgegraph_type'] ) {
					return home_url( '/#person' );
				}
			}
		}
		return home_url( '/#organization' );
	}

	/**
	 * Replaces {{variables}} in every string of the structure.
	 *
	 * @param mixed $data Data.
	 * @param array $vars Variables.
	 * @return mixed
	 */
	public static function fill( $data, array $vars ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$data[ $k ] = self::fill( $v, $vars );
			}
			return $data;
		}
		return is_string( $data ) ? strtr( $data, $vars ) : $data;
	}

	/**
	 * JSON-LD blocks for the current request.
	 *
	 * @return array[]
	 */
	public static function blocks() {
		$out  = array();
		$post = is_singular() ? get_queried_object() : null;
		$vars = self::variables( $post instanceof \WP_Post ? $post : null );
		if ( ! $post instanceof \WP_Post ) {
			$vars += self::request_variables();
		}
		$site = self::parse( Toolkit::options()['custom_schema'] );
		if ( is_array( $site ) && $site ) {
			$out[] = self::fill( $site, $vars );
		}
		if ( $post instanceof \WP_Post ) {
			$own = self::parse( get_post_meta( $post->ID, self::META, true ) );
			if ( is_array( $own ) && $own ) {
				$out[] = self::fill( $own, $vars );
			}
		}
		return $out;
	}

	/**
	 * Prints the blocks.
	 */
	public static function output() {
		foreach ( self::blocks() as $data ) {
			if ( ! isset( $data['@context'] ) && ! isset( $data[0] ) ) {
				$data = array( '@context' => 'https://schema.org' ) + $data;
			}
			echo '<script type="application/ld+json" class="llmpulse-custom-schema">' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>' . "\n";
		}
	}

	/**
	 * Ready-made templates: key => [label, JSON].
	 *
	 * @return array
	 */
	public static function templates() {
		$t = array(
			'FAQPage'             => array(
				'@context'   => 'https://schema.org',
				'@type'      => 'FAQPage',
				'mainEntity' => array(
					array(
						'@type'          => 'Question',
						'name'           => __( 'Question?', 'llm-pulse' ),
						'acceptedAnswer' => array(
							'@type' => 'Answer',
							'text'  => __( 'Answer.', 'llm-pulse' ),
						),
					),
				),
			),
			'HowTo'               => array(
				'@context' => 'https://schema.org',
				'@type'    => 'HowTo',
				'name'     => '{{title}}',
				'image'    => '{{image}}',
				'totalTime' => 'PT30M',
				'step'     => array(
					array(
						'@type' => 'HowToStep',
						'name'  => __( 'First step', 'llm-pulse' ),
						'text'  => __( 'What to do.', 'llm-pulse' ),
					),
				),
			),
			'Product'             => array(
				'@context'        => 'https://schema.org',
				'@type'           => 'Product',
				'name'            => '{{title}}',
				'description'     => '{{description}}',
				'image'           => '{{image}}',
				'brand'           => array(
					'@type' => 'Brand',
					'name'  => '{{site_name}}',
				),
				'offers'          => array(
					'@type'         => 'Offer',
					'price'         => '0.00',
					'priceCurrency' => 'EUR',
					'availability'  => 'https://schema.org/InStock',
					'url'           => '{{url}}',
				),
			),
			'Event'               => array(
				'@context'    => 'https://schema.org',
				'@type'       => 'Event',
				'name'        => '{{title}}',
				'description' => '{{description}}',
				'startDate'   => '2027-01-01T10:00:00+01:00',
				'endDate'     => '2027-01-01T12:00:00+01:00',
				'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
				'location'    => array(
					'@type'   => 'Place',
					'name'    => '',
					'address' => '',
				),
				'organizer'   => array( '@id' => '{{org_id}}' ),
			),
			'Service'             => array(
				'@context'    => 'https://schema.org',
				'@type'       => 'Service',
				'name'        => '{{title}}',
				'description' => '{{description}}',
				'provider'    => array( '@id' => '{{org_id}}' ),
				'areaServed'  => '',
				'url'         => '{{url}}',
			),
			'Course'              => array(
				'@context'    => 'https://schema.org',
				'@type'       => 'Course',
				'name'        => '{{title}}',
				'description' => '{{description}}',
				'provider'    => array(
					'@type' => 'Organization',
					'name'  => '{{site_name}}',
					'sameAs' => '{{site_url}}',
				),
			),
			'Recipe'              => array(
				'@context'           => 'https://schema.org',
				'@type'              => 'Recipe',
				'name'               => '{{title}}',
				'image'              => '{{image}}',
				'author'             => array(
					'@type' => 'Person',
					'name'  => '{{author}}',
				),
				'datePublished'      => '{{date_published}}',
				'prepTime'           => 'PT15M',
				'cookTime'           => 'PT30M',
				'recipeIngredient'   => array( '' ),
				'recipeInstructions' => array(
					array(
						'@type' => 'HowToStep',
						'text'  => '',
					),
				),
			),
			'SoftwareApplication' => array(
				'@context'            => 'https://schema.org',
				'@type'               => 'SoftwareApplication',
				'name'                => '{{title}}',
				'operatingSystem'     => 'Web',
				'applicationCategory' => 'BusinessApplication',
				'offers'              => array(
					'@type'         => 'Offer',
					'price'         => '0',
					'priceCurrency' => 'EUR',
				),
			),
			'VideoObject'         => array(
				'@context'     => 'https://schema.org',
				'@type'        => 'VideoObject',
				'name'         => '{{title}}',
				'description'  => '{{description}}',
				'thumbnailUrl' => '{{image}}',
				'uploadDate'   => '{{date_published}}',
				'contentUrl'   => '',
				'embedUrl'     => '',
			),
			'Review'              => array(
				'@context'     => 'https://schema.org',
				'@type'        => 'Review',
				'itemReviewed' => array(
					'@type' => 'Thing',
					'name'  => '',
				),
				'reviewRating' => array(
					'@type'       => 'Rating',
					'ratingValue' => '5',
					'bestRating'  => '5',
				),
				'author'       => array(
					'@type' => 'Person',
					'name'  => '{{author}}',
				),
			),
		);
		$out = array();
		foreach ( $t as $key => $data ) {
			$out[ $key ] = (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		return $out;
	}

	/**
	 * Links to validate a URL's structured data.
	 *
	 * @param string $url URL.
	 * @return array label => URL.
	 */
	public static function test_links( $url ) {
		return array(
			__( 'Google Rich Results Test', 'llm-pulse' ) => 'https://search.google.com/test/rich-results?url=' . rawurlencode( $url ),
			__( 'Schema.org validator', 'llm-pulse' )     => 'https://validator.schema.org/#url=' . rawurlencode( $url ),
		);
	}
}
