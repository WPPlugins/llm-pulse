<?php
/**
 * JSON-LD graph (only when no SEO plugin prints schema): Organization with the
 * brand's profiles from LLM Pulse (sameAs), WebSite with search, WebPage,
 * Article, BreadcrumbList and FAQPage detected in the content. Uses the same
 * @id conventions as the main SEO plugins so other pieces can reference it.
 * WooCommerce products keep WooCommerce's own Product data.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Schema feature.
 */
final class Schema {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'wp_head', array( __CLASS__, 'output' ), 20 );
	}

	/**
	 * Prints the graph.
	 */
	public static function output() {
		$graph = self::graph();
		if ( ! $graph ) {
			return;
		}
		echo '<script type="application/ld+json" class="llmpulse-schema">' . wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => $graph,
			),
			JSON_HEX_TAG | JSON_HEX_AMP
		) . '</script>' . "\n";
	}

	/**
	 * The graph pieces for the current request.
	 *
	 * @return array
	 */
	public static function graph() {
		$home  = home_url( '/' );
		$o     = Toolkit::options();
		$graph = array( self::organization(), self::website() );
		if ( is_singular() ) {
			$post   = get_queried_object();
			$url    = (string) get_permalink( $post );
			$crumbs = Breadcrumbs::trail();
			$page   = array(
				'@type'         => 'WebPage',
				'@id'           => $url . '#webpage',
				'url'           => $url,
				'name'          => wp_strip_all_tags( get_the_title( $post ) ),
				'isPartOf'      => array( '@id' => $home . '#website' ),
				'datePublished' => get_post_time( 'c', true, $post ),
				'dateModified'  => get_post_modified_time( 'c', true, $post ),
				'inLanguage'    => str_replace( '_', '-', get_locale() ),
			);
			$desc = PostFields::description( $post->ID );
			if ( $desc ) {
				$page['description'] = $desc;
			}
			$image = Toolkit::image( (int) get_post_thumbnail_id( $post ) );
			if ( $image ) {
				$graph[]                = array(
					'@type'      => 'ImageObject',
					'@id'        => $url . '#primaryimage',
					'url'        => $image,
					'contentUrl' => $image,
				);
				$page['primaryImageOfPage'] = array( '@id' => $url . '#primaryimage' );
			}
			if ( count( $crumbs ) > 1 ) {
				$page['breadcrumb'] = array( '@id' => $url . '#breadcrumb' );
				$graph[]            = self::breadcrumb_list( $crumbs, $url );
			}
			$type = self::type_for( $post );
			// The questions of a password-protected post are not public.
			$faq = ( ! empty( $o['faq_schema'] ) || 'FAQPage' === $type ) && '' === (string) $post->post_password ? self::faq( $post ) : array();
			if ( 'FAQPage' === $type ) {
				// A FAQPage needs its questions on the same node, and a page has only one.
				if ( $faq ) {
					$page['@type']      = array( 'WebPage', 'FAQPage' );
					$page['mainEntity'] = $faq;
				}
				$faq = array();
			} elseif ( in_array( $type, array( 'AboutPage', 'ContactPage', 'CollectionPage', 'ProfilePage' ), true ) ) {
				$page['@type'] = array( 'WebPage', $type );
			}
			$graph[] = $page;
			if ( in_array( $type, array( 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle' ), true ) ) {
				$article          = self::article( $post, $url, $image );
				$article['@type'] = $type;
				$graph[]          = $article;
			}
			if ( ! empty( $o['faq_schema'] ) ) {
				if ( $faq ) {
					$graph[] = array(
						'@type'      => 'FAQPage',
						'@id'        => $url . '#faq',
						'isPartOf'   => array( '@id' => $url . '#webpage' ),
						'mainEntity' => $faq,
					);
				}
			}
		}
		/**
		 * Filters the LLM Pulse schema graph.
		 *
		 * @param array $graph Pieces.
		 */
		return apply_filters( 'llmpulse_schema_graph', self::decode( array_values( array_filter( $graph ) ) ) );
	}

	/**
	 * Plain text for JSON-LD: titles and terms come HTML-encoded from WordPress
	 * ("Barista&#8217;s", "Tea &amp; Coffee"), and JSON-LD is not HTML.
	 *
	 * @param mixed $data Data.
	 * @return mixed
	 */
	public static function decode( $data ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				$data[ $key ] = self::decode( $value );
			}
			return $data;
		}
		return is_string( $data ) ? html_entity_decode( $data, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $data;
	}

	/**
	 * Organization piece.
	 *
	 * @return array
	 */
	public static function organization() {
		$o     = Toolkit::options();
		$type  = isset( self::org_types()[ $o['org_type'] ] ) ? (string) $o['org_type'] : 'Organization';
		$piece = array(
			'@type' => $type,
			'@id'   => home_url( '/#organization' ),
			'name'  => Toolkit::org_name(),
			'url'   => home_url( '/' ),
		);
		$logo = Toolkit::logo();
		if ( $logo ) {
			$piece[ 'Person' === $type ? 'image' : 'logo' ] = array(
				'@type' => 'ImageObject',
				'url'   => $logo,
			);
		}
		foreach ( array( 'org_description' => 'description', 'org_email' => 'email', 'org_phone' => 'telephone' ) as $key => $prop ) {
			if ( '' !== trim( (string) $o[ $key ] ) ) {
				$piece[ $prop ] = (string) $o[ $key ];
			}
		}
		$address = array_filter( (array) $o['org_address'] );
		if ( $address && 'Person' !== $type ) {
			$piece['address'] = array_merge(
				array( '@type' => 'PostalAddress' ),
				array_filter(
					array(
						'streetAddress'   => isset( $address['street'] ) ? $address['street'] : '',
						'addressLocality' => isset( $address['locality'] ) ? $address['locality'] : '',
						'addressRegion'   => isset( $address['region'] ) ? $address['region'] : '',
						'postalCode'      => isset( $address['postal'] ) ? $address['postal'] : '',
						'addressCountry'  => isset( $address['country'] ) ? $address['country'] : '',
					)
				)
			);
		}
		if ( self::is_local( $type ) ) {
			$geo = (array) $o['org_geo'];
			if ( isset( $geo['lat'], $geo['lng'] ) && is_numeric( $geo['lat'] ) && is_numeric( $geo['lng'] ) ) {
				$piece['geo'] = array(
					'@type'     => 'GeoCoordinates',
					'latitude'  => (float) $geo['lat'],
					'longitude' => (float) $geo['lng'],
				);
			}
			$hours = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $o['org_hours'] ) ) );
			if ( $hours ) {
				$piece['openingHours'] = array_values( $hours );
			}
			if ( '' !== trim( (string) $o['org_price_range'] ) ) {
				$piece['priceRange'] = (string) $o['org_price_range'];
			}
			if ( $logo ) {
				$piece['image'] = $logo;
			}
		}
		$same = Toolkit::same_as();
		if ( $same ) {
			$piece['sameAs'] = $same;
		}
		return $piece;
	}

	/**
	 * What the site represents.
	 *
	 * @return array type => label.
	 */
	public static function org_types() {
		return array(
			'Organization'                => __( 'Organization', 'llm-pulse' ),
			'Corporation'                 => __( 'Company', 'llm-pulse' ),
			'OnlineStore'                 => __( 'Online store', 'llm-pulse' ),
			'EducationalOrganization'     => __( 'Educational organization', 'llm-pulse' ),
			'NGO'                         => __( 'Non-profit', 'llm-pulse' ),
			'Person'                      => __( 'Person', 'llm-pulse' ),
			'LocalBusiness'               => __( 'Local business', 'llm-pulse' ),
			'Store'                       => __( 'Local business: shop', 'llm-pulse' ),
			'Restaurant'                  => __( 'Local business: restaurant', 'llm-pulse' ),
			'ProfessionalService'         => __( 'Local business: professional services', 'llm-pulse' ),
			'LegalService'                => __( 'Local business: legal services', 'llm-pulse' ),
			'FinancialService'            => __( 'Local business: financial services', 'llm-pulse' ),
			'MedicalBusiness'             => __( 'Local business: health', 'llm-pulse' ),
			'HomeAndConstructionBusiness' => __( 'Local business: home and construction', 'llm-pulse' ),
			'AutomotiveBusiness'          => __( 'Local business: automotive', 'llm-pulse' ),
			'LodgingBusiness'             => __( 'Local business: lodging', 'llm-pulse' ),
		);
	}

	/**
	 * Whether a type is a LocalBusiness.
	 *
	 * @param string $type Type.
	 * @return bool
	 */
	public static function is_local( $type ) {
		return in_array( $type, array( 'LocalBusiness', 'Store', 'Restaurant', 'ProfessionalService', 'LegalService', 'FinancialService', 'MedicalBusiness', 'HomeAndConstructionBusiness', 'AutomotiveBusiness', 'LodgingBusiness' ), true );
	}

	/**
	 * Schema type of a post: its own choice, then its content type's default.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function type_for( $post ) {
		$own = (string) get_post_meta( $post->ID, PostFields::SCHEMA_TYPE, true );
		if ( '' !== $own ) {
			return $own;
		}
		$map = (array) Toolkit::options()['type_schema'];
		if ( isset( $map[ $post->post_type ] ) ) {
			return (string) $map[ $post->post_type ];
		}
		return 'product' === $post->post_type ? 'none' : 'WebPage';
	}

	/**
	 * WebSite piece with search action.
	 *
	 * @return array
	 */
	public static function website() {
		return array(
			'@type'           => 'WebSite',
			'@id'             => home_url( '/#website' ),
			'url'             => home_url( '/' ),
			'name'            => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'description'     => wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ),
			'publisher'       => array( '@id' => home_url( '/#organization' ) ),
			'inLanguage'      => str_replace( '_', '-', get_locale() ),
			'potentialAction' => array(
				'@type'       => 'SearchAction',
				'target'      => array(
					'@type'       => 'EntryPoint',
					'urlTemplate' => home_url( '/?s={search_term_string}' ),
				),
				'query-input' => 'required name=search_term_string',
			),
		);
	}

	/**
	 * Article piece.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string   $url   URL.
	 * @param string   $image Image.
	 * @return array
	 */
	public static function article( $post, $url, $image ) {
		$author = get_userdata( (int) $post->post_author );
		$piece  = array(
			'@type'            => 'BlogPosting',
			'@id'              => $url . '#article',
			'headline'         => wp_strip_all_tags( get_the_title( $post ) ),
			'mainEntityOfPage' => array( '@id' => $url . '#webpage' ),
			'datePublished'    => get_post_time( 'c', true, $post ),
			'dateModified'     => get_post_modified_time( 'c', true, $post ),
			'publisher'        => array( '@id' => home_url( '/#organization' ) ),
			'wordCount'        => (int) preg_match_all( '/\S*[\p{L}\p{N}]\S*/u', wp_strip_all_tags( $post->post_content ) ), // str_word_count() counts no Cyrillic, Greek, Arabic...
			'inLanguage'       => str_replace( '_', '-', get_locale() ),
		);
		if ( $author ) {
			$piece['author'] = array(
				'@type' => 'Person',
				'name'  => $author->display_name,
				'url'   => get_author_posts_url( $author->ID ),
			);
		}
		if ( $image ) {
			$piece['image'] = array( '@id' => $url . '#primaryimage' );
		}
		$cats = wp_get_post_categories( $post->ID, array( 'fields' => 'names' ) );
		if ( $cats ) {
			$piece['articleSection'] = $cats;
		}
		return $piece;
	}

	/**
	 * BreadcrumbList piece.
	 *
	 * @param array  $crumbs Trail [name, url].
	 * @param string $url    Page URL.
	 * @return array
	 */
	public static function breadcrumb_list( array $crumbs, $url ) {
		$items = array();
		foreach ( array_values( $crumbs ) as $i => $c ) {
			$item = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => $c[0],
			);
			if ( $c[1] ) {
				$item['item'] = $c[1];
			}
			$items[] = $item;
		}
		return array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $url . '#breadcrumb',
			'itemListElement' => $items,
		);
	}

	/**
	 * Questions and answers found in a post: a FAQ section (heading named like
	 * a FAQ followed by question headings and answers, as GEO Writer writes
	 * them) or details blocks.
	 *
	 * @param \WP_Post $post Post.
	 * @return array Question entities.
	 */
	public static function faq( $post ) {
		$out    = array();
		$blocks = parse_blocks( $post->post_content );
		$in     = false;
		$q      = '';
		$a      = '';
		$push   = static function () use ( &$out, &$q, &$a ) {
			if ( '' !== $q && '' !== trim( $a ) ) {
				$out[] = array(
					'@type'          => 'Question',
					'name'           => html_entity_decode( $q, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'acceptedAnswer' => array(
						'@type' => 'Answer',
						'text'  => html_entity_decode( trim( $a ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					),
				);
			}
			$q = '';
			$a = '';
		};
		$faq_names = '/\b(faq|frequently asked|preguntas frecuentes|perguntas frequentes|häufig gestellte|questions fréquentes|foire aux questions)\b/iu';
		foreach ( $blocks as $block ) {
			$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
			$text = trim( wp_strip_all_tags( render_block( $block ) ) );
			if ( 'core/details' === $name ) {
				if ( preg_match( '#<summary[^>]*>(.*?)</summary>#is', $block['innerHTML'], $m ) ) {
					$q = trim( wp_strip_all_tags( $m[1] ) );
					$a = trim( preg_replace( '/^' . preg_quote( $q, '/' ) . '/u', '', $text ) );
					$push();
				}
				continue;
			}
			if ( 'core/heading' === $name ) {
				$level = isset( $block['attrs']['level'] ) ? (int) $block['attrs']['level'] : 2;
				if ( $level <= 2 ) {
					$push();
					$in = (bool) preg_match( $faq_names, $text );
					continue;
				}
				if ( $in ) {
					$push();
					$q = $text;
				}
				continue;
			}
			if ( $in && '' !== $q && $text ) {
				$a .= ( $a ? ' ' : '' ) . $text;
			}
		}
		$push();
		return array_slice( $out, 0, 20 );
	}
}
