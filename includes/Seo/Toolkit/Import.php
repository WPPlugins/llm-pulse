<?php
/**
 * Moves SEO data from Yoast SEO, Rank Math, All in One SEO, SEOPress and The
 * SEO Framework into the LLM Pulse fields: per-page titles, descriptions,
 * robots, canonical and share images, site settings (separator, title
 * formats, home, organization, profiles, verification codes) and redirects
 * (Redirection, Rank Math, Yoast SEO Premium, and the per-page redirects of
 * SEOPress and The SEO Framework). It only fills empty fields unless asked to
 * overwrite, and never changes or deletes the other plugin's data, so
 * switching back is always possible.
 *
 * The key names and value formats were checked against each plugin storing
 * its own data (tests/acceptance/importers.sh).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

use LLMPulse\Install\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * SEO data importer.
 */
final class Import {

	/**
	 * Per-post keys of each source: field => meta key.
	 *
	 * @return array
	 */
	public static function post_keys() {
		return array(
			'yoast'    => array(
				'title'     => '_yoast_wpseo_title',
				'desc'      => '_yoast_wpseo_metadesc',
				'noindex'   => '_yoast_wpseo_meta-robots-noindex',
				'nofollow'  => '_yoast_wpseo_meta-robots-nofollow',
				'canonical' => '_yoast_wpseo_canonical',
				'og_image'  => '_yoast_wpseo_opengraph-image-id',
			),
			'rankmath' => array(
				'title'     => 'rank_math_title',
				'desc'      => 'rank_math_description',
				'robots'    => 'rank_math_robots',
				'canonical' => 'rank_math_canonical_url',
				'og_image'  => 'rank_math_facebook_image_id',
			),
			'aioseo'   => array(
				'title' => '_aioseo_title',
				'desc'  => '_aioseo_description',
			),
			'seopress' => array(
				'title'     => '_seopress_titles_title',
				'desc'      => '_seopress_titles_desc',
				'noindex'   => '_seopress_robots_index',
				'nofollow'  => '_seopress_robots_follow',
				'canonical' => '_seopress_robots_canonical',
				'og_image'  => '_seopress_social_fb_img_attachment_id',
			),
			'tsf'      => array(
				'title'       => '_genesis_title',
				'desc'        => '_genesis_description',
				'noindex'     => '_genesis_noindex',
				'nofollow'    => '_genesis_nofollow',
				'canonical'   => '_genesis_canonical_uri',
				'og_image'    => '_social_image_id',
				'no_blogname' => '_tsf_title_no_blogname',
			),
		);
	}

	/**
	 * Source names.
	 *
	 * @return array
	 */
	public static function names() {
		return array(
			'yoast'       => 'Yoast SEO',
			'rankmath'    => 'Rank Math SEO',
			'aioseo'      => 'All in One SEO',
			'seopress'    => 'SEOPress',
			'tsf'         => 'The SEO Framework',
			'redirection' => 'Redirection',
		);
	}

	/**
	 * Sources with data on this site: key => { name, posts, redirects, settings }.
	 *
	 * @return array
	 */
	public static function sources() {
		global $wpdb;
		$out = array();
		foreach ( self::post_keys() as $key => $keys ) {
			$list  = array_values( array_intersect_key( $keys, array_flip( array( 'title', 'desc' ) ) ) );
			$holes = implode( ', ', array_fill( 0, count( $list ), '%s' ) );
			$posts = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only import count.
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key IN ({$holes}) AND meta_value <> ''", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- dynamic IN () placeholders built from array count.
					$list
				)
			);
			if ( 'aioseo' === $key && self::table_exists( $wpdb->prefix . 'aioseo_posts' ) ) {
				$posts = max( $posts, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE (title IS NOT NULL AND title <> '') OR (description IS NOT NULL AND description <> '')", $wpdb->prefix . 'aioseo_posts' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only import count.
			}
			$settings  = (bool) self::settings_of( $key );
			$redirects = self::redirect_rows( $key );
			if ( $posts || $settings || $redirects ) {
				$out[ $key ] = array(
					'name'      => self::names()[ $key ],
					'posts'     => $posts,
					'settings'  => $settings,
					'redirects' => count( $redirects ),
					'active'    => isset( Compat::active()[ $key ] ),
				);
			}
		}
		$redirection = self::redirect_rows( 'redirection' );
		if ( $redirection ) {
			$out['redirection'] = array(
				'name'      => 'Redirection',
				'posts'     => 0,
				'settings'  => false,
				'redirects' => count( $redirection ),
				'active'    => defined( 'REDIRECTION_VERSION' ),
			);
		}
		return $out;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check.
	}

	/**
	 * Converts another plugin's title variables to ours; '' when unknown variables remain.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function convert_vars( $value ) {
		$value = (string) $value;
		$map   = array(
			'%%title%%'              => '%title%',
			'%%post_title%%'         => '%title%',
			'%%sep%%'                => '%sep%',
			'%%sitename%%'           => '%site%',
			'%%sitetitle%%'          => '%site%',
			'%%sitedesc%%'           => '%tagline%',
			'%%tagline%%'            => '%tagline%',
			'%%page%%'               => '%page%',
			'%%current_pagination%%' => '%page%',
			'%%term_title%%'         => '%title%',
			'%%_category_title%%'    => '%title%',
			'%%tag_title%%'          => '%title%',
			'%sitename%'             => '%site%',
			'%sitedesc%'             => '%tagline%',
			'%term%'                 => '%title%',
			'#post_title'            => '%title%',
			'#taxonomy_title'        => '%title%',
			'#separator_sa'          => '%sep%',
			'#site_title'            => '%site%',
			'#tagline'               => '%tagline%',
		);
		$value = strtr( $value, $map );
		$value = trim( preg_replace( '/\s+/', ' ', $value ) );
		if ( preg_match( '/%%[a-z_]+%%|%(?!title%|sep%|site%|tagline%|page%)[a-z_]+%|#[a-z_]+_[a-z_]+/i', $value ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * A name typed by hand: '' when it is made of variables (the default
	 * "#site_title" of All in One SEO, for example), so LLM Pulse falls back
	 * to the site or project name.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function literal( $value ) {
		$value = trim( (string) $value );
		return preg_match( '/%%?[a-z_]+%%?|#[a-z_]+/i', $value ) ? '' : $value;
	}

	/**
	 * Attachment id of an uploaded image URL (0 for external images).
	 *
	 * @param mixed $url URL.
	 * @return int
	 */
	private static function attachment_id( $url ) {
		$url = trim( (string) $url );
		return '' === $url ? 0 : absint( attachment_url_to_postid( $url ) );
	}

	/**
	 * X (Twitter) handle with @ from a handle or a profile URL.
	 *
	 * @param mixed $value Handle or URL.
	 * @return string
	 */
	private static function x_handle( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '#^https?://#i', $value ) ) {
			$value = trim( (string) wp_parse_url( $value, PHP_URL_PATH ), '/' );
			$value = explode( '/', $value )[0];
		}
		$value = ltrim( $value, '@' );
		return '' !== $value && preg_match( '/^\w{1,50}$/', $value ) ? '@' . $value : '';
	}

	/**
	 * Profile URLs: one per line or separated by spaces, http(s) only.
	 *
	 * @param mixed $value Text or list.
	 * @return string[]
	 */
	private static function urls( $value ) {
		$list = is_array( $value ) ? $value : preg_split( '/\s+/', (string) $value );
		$out  = array();
		foreach ( (array) $list as $url ) {
			$url = trim( (string) $url );
			if ( preg_match( '#^https?://#i', $url ) ) {
				$out[] = $url;
			}
		}
		return $out;
	}

	/**
	 * Reads a nested key ("a.b.c") of an array.
	 *
	 * @param array  $data Data.
	 * @param string $path Dotted path.
	 * @return mixed|null
	 */
	private static function dig( $data, $path ) {
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $data ) || ! isset( $data[ $key ] ) ) {
				return null;
			}
			$data = $data[ $key ];
		}
		return $data;
	}

	/**
	 * A JSON option of All in One SEO as an array.
	 *
	 * @param string $name Option.
	 * @return array|null
	 */
	private static function json_option( $name ) {
		$raw = get_option( $name, '' );
		$o   = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		return is_array( $o ) ? $o : null;
	}

	/**
	 * Per-post values of a source.
	 *
	 * @param string $source Source.
	 * @param int    $post_id Post.
	 * @return array title, desc, noindex, nofollow, canonical, og_image.
	 */
	public static function post_values( $source, $post_id ) {
		global $wpdb;
		$keys = self::post_keys()[ $source ];
		$get  = static function ( $field ) use ( $keys, $post_id ) {
			return isset( $keys[ $field ] ) ? get_post_meta( $post_id, $keys[ $field ], true ) : '';
		};
		$v    = array(
			'title'     => self::convert_vars( $get( 'title' ) ),
			'desc'      => self::convert_vars( $get( 'desc' ) ),
			'noindex'   => false,
			'nofollow'  => false,
			'canonical' => esc_url_raw( (string) $get( 'canonical' ) ),
			'og_image'  => absint( $get( 'og_image' ) ),
		);
		if ( 'rankmath' === $source ) {
			$robots        = (array) $get( 'robots' );
			$v['noindex']  = in_array( 'noindex', $robots, true );
			$v['nofollow'] = in_array( 'nofollow', $robots, true );
		} elseif ( 'seopress' === $source ) {
			$v['noindex']  = 'yes' === $get( 'noindex' );
			$v['nofollow'] = 'yes' === $get( 'nofollow' );
		} elseif ( 'aioseo' === $source ) {
			if ( self::table_exists( $wpdb->prefix . 'aioseo_posts' ) ) {
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d', $wpdb->prefix . 'aioseo_posts', $post_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only import.
				if ( $row ) {
					$v['title']     = $v['title'] ? $v['title'] : self::convert_vars( $row['title'] );
					$v['desc']      = $v['desc'] ? $v['desc'] : self::convert_vars( $row['description'] );
					$v['canonical'] = esc_url_raw( (string) $row['canonical_url'] );
					$v['noindex']   = empty( $row['robots_default'] ) && ! empty( $row['robots_noindex'] );
					$v['nofollow']  = empty( $row['robots_default'] ) && ! empty( $row['robots_nofollow'] );
					// Share images are URLs there; only an upload of this site has an id here.
					if ( isset( $row['og_image_type'], $row['og_image_custom_url'] ) && 'custom_image' === $row['og_image_type'] ) {
						$v['og_image'] = self::attachment_id( $row['og_image_custom_url'] );
					}
				}
			}
		} else {
			$v['noindex']  = in_array( (string) $get( 'noindex' ), array( '1', 'on', 'yes' ), true );
			$v['nofollow'] = in_array( (string) $get( 'nofollow' ), array( '1', 'on', 'yes' ), true );
		}
		if ( 'tsf' === $source && '' !== $v['title'] && ! $get( 'no_blogname' ) ) {
			// The SEO Framework adds the site title to a custom title unless the page or the site turns it off.
			$o = (array) get_option( 'autodescription-site-settings', array() );
			if ( empty( $o['title_rem_additions'] ) ) {
				$site       = isset( $o['site_title'] ) && '' !== self::literal( $o['site_title'] ) ? self::literal( $o['site_title'] ) : '%site%';
				$v['title'] = isset( $o['title_location'] ) && 'left' === $o['title_location'] ? "{$site} %sep% {$v['title']}" : "{$v['title']} %sep% {$site}";
			}
		}
		if ( '%title%' === $v['title'] ) {
			$v['title'] = '';
		}
		return $v;
	}

	/**
	 * Ids of the posts a source has data for, in batches by ascending id.
	 *
	 * @param string $source Source.
	 * @param int    $after  Last id of the previous batch.
	 * @param int    $limit  Batch size.
	 * @return int[]
	 */
	private static function post_ids( $source, $after, $limit ) {
		global $wpdb;
		$list  = array_values( self::post_keys()[ $source ] );
		$holes = implode( ', ', array_fill( 0, count( $list ), '%s' ) );
		$ids   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only import batch.
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- dynamic IN () placeholders built from array count.
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ({$holes}) AND post_id > %d ORDER BY post_id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- dynamic IN () placeholders built from array count.
				array_merge( $list, array( $after, $limit ) )
			)
		);
		if ( 'aioseo' === $source && self::table_exists( $wpdb->prefix . 'aioseo_posts' ) ) {
			$ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE post_id > %d ORDER BY post_id LIMIT %d', $wpdb->prefix . 'aioseo_posts', $after, $limit ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only import.
			$ids = array_unique( array_map( 'intval', $ids ) );
			sort( $ids );
			$ids = array_slice( $ids, 0, $limit );
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Copies per-post data.
	 *
	 * @param string $source    Source.
	 * @param bool   $overwrite Replace values already set in LLM Pulse.
	 * @param int    $limit     Posts read per batch (every post is imported).
	 * @return int Posts changed.
	 */
	public static function import_posts( $source, $overwrite = false, $limit = 500 ) {
		$changed = 0;
		$after   = 0;
		$limit   = max( 1, (int) $limit );
		do {
			$ids   = self::post_ids( $source, $after, $limit );
			$batch = count( $ids );
			foreach ( $ids as $id ) {
				$after = max( $after, $id );
				if ( ! get_post( $id ) ) {
					continue;
				}
				$v     = self::post_values( $source, $id );
				$did   = false;
				$pairs = array(
					PostFields::TITLE       => $v['title'],
					PostFields::DESCRIPTION => $v['desc'],
					PostFields::CANONICAL   => $v['canonical'],
					PostFields::OG_IMAGE    => $v['og_image'] ? $v['og_image'] : '',
					PostFields::NOINDEX     => $v['noindex'] ? '1' : '',
					PostFields::NOFOLLOW    => $v['nofollow'] ? '1' : '',
				);
				foreach ( $pairs as $meta => $value ) {
					if ( '' === (string) $value ) {
						continue;
					}
					$current = get_post_meta( $id, $meta, true );
					if ( ( '' === (string) $current || $overwrite ) && (string) $current !== (string) $value ) {
						update_post_meta( $id, $meta, $value );
						$did = true;
					}
				}
				$changed += $did ? 1 : 0;
			}
		} while ( $batch === $limit );
		return $changed;
	}

	/**
	 * Site settings of a source mapped to the toolkit options.
	 *
	 * @param string $source Source.
	 * @return array Option values.
	 */
	public static function settings_of( $source ) {
		$out  = array();
		$seps = array(
			'sc-dash'   => '-',
			'sc-ndash'  => '–',
			'sc-mdash'  => '—',
			'sc-colon'  => ':',
			'sc-middot' => '·',
			'sc-bull'   => '•',
			'sc-star'   => '*',
			'sc-smstar' => '⋆',
			'sc-pipe'   => '|',
			'sc-tilde'  => '~',
			'sc-laquo'  => '«',
			'sc-raquo'  => '»',
			'sc-lt'     => '<',
			'sc-gt'     => '>',
		);
		if ( 'yoast' === $source ) {
			$titles = (array) get_option( 'wpseo_titles', array() );
			$social = (array) get_option( 'wpseo_social', array() );
			$main   = (array) get_option( 'wpseo', array() );
			if ( ! $titles && ! $social && ! $main ) {
				return array();
			}
			$person                  = isset( $titles['company_or_person'] ) && 'person' === $titles['company_or_person'];
			$user                    = $person && ! empty( $titles['company_or_person_user_id'] ) ? get_userdata( (int) $titles['company_or_person_user_id'] ) : false;
			$out['separator']        = isset( $titles['separator'], $seps[ $titles['separator'] ] ) ? $seps[ $titles['separator'] ] : '';
			$out['title_template']   = isset( $titles['title-post'] ) ? self::convert_vars( $titles['title-post'] ) : '';
			$out['archive_template'] = isset( $titles['title-tax-category'] ) ? self::convert_vars( $titles['title-tax-category'] ) : '';
			$out['home_title']       = isset( $titles['title-home-wpseo'] ) ? self::convert_vars( $titles['title-home-wpseo'] ) : '';
			$out['home_description'] = isset( $titles['metadesc-home-wpseo'] ) ? self::convert_vars( $titles['metadesc-home-wpseo'] ) : '';
			$out['org_type']         = $person ? 'Person' : 'Organization';
			// A Person site is the WordPress user it names, with its own logo.
			$out['org_name']       = $person ? ( $user ? (string) $user->display_name : '' ) : ( isset( $titles['company_name'] ) ? (string) $titles['company_name'] : '' );
			$out['org_logo']       = absint( $person ? self::dig( $titles, 'person_logo_id' ) : self::dig( $titles, 'company_logo_id' ) );
			$out['noindex_author'] = ! empty( $titles['noindex-author-wpseo'] );
			$out['noindex_date']   = ! empty( $titles['noindex-archive-wpseo'] );
			$out['noindex_tag']    = ! empty( $titles['noindex-tax-post_tag'] );
			$out['twitter_site']   = isset( $social['twitter_site'] ) && $social['twitter_site'] ? '@' . ltrim( (string) $social['twitter_site'], '@' ) : '';
			$out['og_image']       = isset( $social['og_default_image_id'] ) ? absint( $social['og_default_image_id'] ) : 0;
			$out['facebook_page']  = isset( $social['facebook_site'] ) ? (string) $social['facebook_site'] : '';
			$out['same_as']        = array_values( array_filter( array_merge( isset( $social['other_social_urls'] ) ? (array) $social['other_social_urls'] : array(), array( $out['facebook_page'] ) ) ) );
			$out['verification']   = array(
				'google'    => isset( $main['googleverify'] ) ? $main['googleverify'] : '',
				'bing'      => isset( $main['msverify'] ) ? $main['msverify'] : '',
				'yandex'    => isset( $main['yandexverify'] ) ? $main['yandexverify'] : '',
				'baidu'     => isset( $main['baiduverify'] ) ? $main['baiduverify'] : '',
				// Yoast keeps the Pinterest code with the social settings.
				'pinterest' => isset( $social['pinterestverify'] ) ? $social['pinterestverify'] : ( isset( $main['pinterestverify'] ) ? $main['pinterestverify'] : '' ),
			);
		} elseif ( 'rankmath' === $source ) {
			$titles  = (array) get_option( 'rank-math-options-titles', array() );
			$general = (array) get_option( 'rank-math-options-general', array() );
			if ( ! $titles && ! $general ) {
				return array();
			}
			$out['separator']        = isset( $titles['title_separator'] ) ? html_entity_decode( (string) $titles['title_separator'] ) : '';
			$out['title_template']   = isset( $titles['pt_post_title'] ) ? self::convert_vars( $titles['pt_post_title'] ) : '';
			$out['archive_template'] = isset( $titles['tax_category_title'] ) ? self::convert_vars( $titles['tax_category_title'] ) : '';
			$out['home_title']       = isset( $titles['homepage_title'] ) ? self::convert_vars( $titles['homepage_title'] ) : '';
			$out['home_description'] = isset( $titles['homepage_description'] ) ? self::convert_vars( $titles['homepage_description'] ) : '';
			$out['org_type']         = isset( $titles['knowledgegraph_type'] ) && 'person' === $titles['knowledgegraph_type'] ? 'Person' : 'Organization';
			$out['org_name']         = isset( $titles['knowledgegraph_name'] ) ? (string) $titles['knowledgegraph_name'] : '';
			$out['org_logo']         = isset( $titles['knowledgegraph_logo_id'] ) ? absint( $titles['knowledgegraph_logo_id'] ) : 0;
			$out['og_image']         = isset( $titles['open_graph_image_id'] ) ? absint( $titles['open_graph_image_id'] ) : 0;
			$out['twitter_site']     = isset( $titles['twitter_author_names'] ) && $titles['twitter_author_names'] ? '@' . ltrim( (string) $titles['twitter_author_names'], '@' ) : '';
			$out['facebook_page']    = isset( $titles['social_url_facebook'] ) ? (string) $titles['social_url_facebook'] : '';
			$extra                   = isset( $titles['social_additional_profiles'] ) ? preg_split( '/\s+/', (string) $titles['social_additional_profiles'] ) : array();
			$out['same_as']          = array_values( array_filter( array_merge( $extra, array( $out['facebook_page'] ) ) ) );
			$out['robots_txt']       = isset( $general['robots_txt_content'] ) ? (string) $general['robots_txt_content'] : '';
			$out['verification']     = array(
				'google'    => isset( $general['google_verify'] ) ? $general['google_verify'] : '',
				'bing'      => isset( $general['bing_verify'] ) ? $general['bing_verify'] : '',
				'yandex'    => isset( $general['yandex_verify'] ) ? $general['yandex_verify'] : '',
				'baidu'     => isset( $general['baidu_verify'] ) ? $general['baidu_verify'] : '',
				'pinterest' => isset( $general['pinterest_verify'] ) ? $general['pinterest_verify'] : '',
			);
		} elseif ( 'seopress' === $source ) {
			$titles   = (array) get_option( 'seopress_titles_option_name', array() );
			$social   = (array) get_option( 'seopress_social_option_name', array() );
			$advanced = (array) get_option( 'seopress_advanced_option_name', array() );
			if ( ! $titles && ! $social && ! $advanced ) {
				return array();
			}
			$s                       = static function ( $key ) use ( $social ) {
				return isset( $social[ $key ] ) ? trim( (string) $social[ $key ] ) : '';
			};
			$x                       = self::x_handle( $s( 'seopress_social_accounts_twitter' ) );
			$out['separator']        = isset( $titles['seopress_titles_sep'] ) ? html_entity_decode( (string) $titles['seopress_titles_sep'] ) : '';
			$out['title_template']   = self::convert_vars( self::dig( $titles, 'seopress_titles_single_titles.post.title' ) );
			$out['archive_template'] = self::convert_vars( self::dig( $titles, 'seopress_titles_tax_titles.category.title' ) );
			$out['home_title']       = isset( $titles['seopress_titles_home_site_title'] ) ? self::convert_vars( $titles['seopress_titles_home_site_title'] ) : '';
			$out['home_description'] = isset( $titles['seopress_titles_home_site_desc'] ) ? self::convert_vars( $titles['seopress_titles_home_site_desc'] ) : '';
			$out['org_type']         = 'Person' === $s( 'seopress_social_knowledge_type' ) ? 'Person' : 'Organization';
			$out['org_name']         = $s( 'seopress_social_knowledge_name' );
			$out['org_logo']         = self::attachment_id( $s( 'seopress_social_knowledge_img' ) );
			$out['og_image']         = absint( $s( 'seopress_social_facebook_img_attachment_id' ) );
			$out['og_image']         = $out['og_image'] ? $out['og_image'] : self::attachment_id( $s( 'seopress_social_facebook_img' ) );
			$out['twitter_site']     = $x;
			$out['facebook_page']    = $s( 'seopress_social_accounts_facebook' );
			$out['same_as']          = array_values(
				array_unique(
					array_merge(
						self::urls( array( $s( 'seopress_social_accounts_facebook' ), $x ? 'https://x.com/' . ltrim( $x, '@' ) : '', $s( 'seopress_social_accounts_instagram' ), $s( 'seopress_social_accounts_youtube' ), $s( 'seopress_social_accounts_linkedin' ), $s( 'seopress_social_accounts_pinterest' ) ) ),
						self::urls( $s( 'seopress_social_accounts_extra' ) )
					)
				)
			);
			$out['verification']     = array(
				'google'    => isset( $advanced['seopress_advanced_advanced_google'] ) ? $advanced['seopress_advanced_advanced_google'] : '',
				'bing'      => isset( $advanced['seopress_advanced_advanced_bing'] ) ? $advanced['seopress_advanced_advanced_bing'] : '',
				'yandex'    => isset( $advanced['seopress_advanced_advanced_yandex'] ) ? $advanced['seopress_advanced_advanced_yandex'] : '',
				'baidu'     => isset( $advanced['seopress_advanced_advanced_baidu'] ) ? $advanced['seopress_advanced_advanced_baidu'] : '',
				'pinterest' => isset( $advanced['seopress_advanced_advanced_pinterest'] ) ? $advanced['seopress_advanced_advanced_pinterest'] : '',
			);
		} elseif ( 'aioseo' === $source ) {
			$o = self::json_option( 'aioseo_options' );
			if ( ! is_array( $o ) ) {
				return array();
			}
			$dynamic = (array) self::json_option( 'aioseo_options_dynamic' );
			// Translatable strings live in *_localized too, and win there, as in All in One SEO.
			$local                   = array_merge( (array) get_option( 'aioseo_options_localized', array() ), (array) get_option( 'aioseo_options_dynamic_localized', array() ) );
			$read                    = static function ( $data, $path ) use ( $local ) {
				$key = str_replace( '.', '_', $path );
				return isset( $local[ $key ] ) && '' !== (string) $local[ $key ] ? $local[ $key ] : self::dig( $data, $path );
			};
			$schema                  = (array) self::dig( $o, 'searchAppearance.global.schema' );
			$person                  = isset( $schema['siteRepresents'] ) && 'person' === $schema['siteRepresents'];
			$urls                    = (array) self::dig( $o, 'social.profiles.urls' );
			$user                    = $person && isset( $schema['person'] ) && is_numeric( $schema['person'] ) ? get_userdata( (int) $schema['person'] ) : false;
			$out['separator']        = html_entity_decode( (string) self::dig( $o, 'searchAppearance.global.separator' ) );
			$out['title_template']   = self::convert_vars( $read( $dynamic, 'searchAppearance.postTypes.post.title' ) );
			$out['archive_template'] = self::convert_vars( $read( $dynamic, 'searchAppearance.taxonomies.category.title' ) );
			$out['home_title']       = self::convert_vars( $read( $o, 'searchAppearance.global.siteTitle' ) );
			$out['home_description'] = self::convert_vars( $read( $o, 'searchAppearance.global.metaDescription' ) );
			$out['org_type']         = $person ? 'Person' : 'Organization';
			$out['org_name']         = $person ? ( $user ? (string) $user->display_name : self::literal( self::dig( $schema, 'personName' ) ) ) : self::literal( self::dig( $schema, 'organizationName' ) );
			$out['org_logo']         = self::attachment_id( $person ? self::dig( $schema, 'personLogo' ) : self::dig( $schema, 'organizationLogo' ) );
			$out['og_image']         = self::attachment_id( self::dig( $o, 'social.facebook.general.defaultImagePosts' ) );
			$out['twitter_site']     = self::x_handle( isset( $urls['twitterUrl'] ) ? $urls['twitterUrl'] : '' );
			$out['facebook_page']    = isset( $urls['facebookPageUrl'] ) ? (string) $urls['facebookPageUrl'] : '';
			$out['same_as']          = array_values( array_unique( array_merge( self::urls( array_values( $urls ) ), self::urls( self::dig( $o, 'social.profiles.additionalUrls' ) ) ) ) );
			$tools                   = isset( $o['webmasterTools'] ) ? $o['webmasterTools'] : array();
			$out['verification']     = array(
				'google'    => isset( $tools['google'] ) ? $tools['google'] : '',
				'bing'      => isset( $tools['bing'] ) ? $tools['bing'] : '',
				'yandex'    => isset( $tools['yandex'] ) ? $tools['yandex'] : '',
				'baidu'     => isset( $tools['baidu'] ) ? $tools['baidu'] : '',
				'pinterest' => isset( $tools['pinterest'] ) ? $tools['pinterest'] : '',
			);
		} elseif ( 'tsf' === $source ) {
			$o = get_option( 'autodescription-site-settings', array() );
			if ( ! is_array( $o ) || ! $o ) {
				return array();
			}
			$g    = static function ( $key ) use ( $o ) {
				return isset( $o[ $key ] ) ? trim( (string) $o[ $key ] ) : '';
			};
			$tsf  = array(
				'hyphen' => '-',
				'pipe'   => '|',
				'ndash'  => '–',
				'mdash'  => '—',
				'bull'   => '•',
				'middot' => '·',
				'lsaquo' => '‹',
				'rsaquo' => '›',
				'frasl'  => '⁄',
				'laquo'  => '«',
				'raquo'  => '»',
				'le'     => '≤',
				'ge'     => '≥',
				'lt'     => '<',
				'gt'     => '>',
			);
			$site = '' !== self::literal( $g( 'site_title' ) ) ? self::literal( $g( 'site_title' ) ) : '%site%';
			// Home: its title (or the site title), plus the tagline when that addition is on.
			$home = '' !== $g( 'homepage_title' ) ? $g( 'homepage_title' ) : $site;
			if ( ! empty( $o['homepage_tagline'] ) ) {
				$tag  = '' !== $g( 'homepage_title_tagline' ) ? $g( 'homepage_title_tagline' ) : '%tagline%';
				$home = 'left' === $g( 'home_title_location' ) ? "{$tag} %sep% {$home}" : "{$home} %sep% {$tag}";
			}
			$x                       = self::x_handle( $g( 'twitter_site' ) );
			$out['separator']        = isset( $tsf[ $g( 'title_separator' ) ] ) ? $tsf[ $g( 'title_separator' ) ] : '';
			$out['home_title']       = $home;
			$out['home_description'] = $g( 'homepage_description' );
			$out['org_type']         = 'person' === $g( 'knowledge_type' ) ? 'Person' : 'Organization';
			$out['org_name']         = $g( 'knowledge_name' );
			$out['org_logo']         = absint( $g( 'knowledge_logo_id' ) );
			$out['og_image']         = absint( $g( 'social_image_fb_id' ) );
			$out['twitter_site']     = $x;
			$out['facebook_page']    = preg_match( '#^https?://#i', $g( 'facebook_publisher' ) ) ? $g( 'facebook_publisher' ) : '';
			$out['same_as']          = self::urls( array_map( $g, array( 'knowledge_facebook', 'knowledge_twitter', 'knowledge_instagram', 'knowledge_youtube', 'knowledge_linkedin', 'knowledge_pinterest', 'knowledge_soundcloud', 'knowledge_tumblr', 'knowledge_tiktok' ) ) );
			$out['noindex_author']   = ! empty( $o['author_noindex'] );
			$out['noindex_date']     = ! empty( $o['date_noindex'] );
			$out['noindex_tag']      = ! empty( $o['noindex_taxonomies']['post_tag'] );
			$out['verification']     = array(
				'google'    => $g( 'google_verification' ),
				'bing'      => $g( 'bing_verification' ),
				'yandex'    => $g( 'yandex_verification' ),
				'baidu'     => $g( 'baidu_verification' ),
				'pinterest' => $g( 'pint_verification' ),
				'facebook'  => $g( 'facebook_verification' ),
			);
		}
		if ( isset( $out['verification'] ) ) {
			$out['verification'] = array_filter( array_map( array( Verification::class, 'clean' ), $out['verification'] ) );
		}
		return array_filter(
			$out,
			static function ( $v ) {
				return '' !== $v && array() !== $v && 0 !== $v;
			}
		);
	}

	/**
	 * Copies site settings into empty toolkit options.
	 *
	 * @param string $source    Source.
	 * @param bool   $overwrite Replace values already set.
	 * @return int Settings changed.
	 */
	public static function import_settings( $source, $overwrite = false ) {
		$found    = self::settings_of( $source );
		$current  = Toolkit::options();
		$defaults = Toolkit::defaults();
		$changes  = array();
		foreach ( $found as $key => $value ) {
			if ( in_array( $key, array( 'same_as', 'verification' ), true ) ) {
				if ( 'same_as' === $key ) {
					$merged = array_values( array_unique( array_filter( array_merge( (array) $current[ $key ], array_map( 'esc_url_raw', (array) $value ) ) ) ) );
				} else {
					// Codes already set here win unless overwriting.
					$merged = $overwrite ? array_merge( (array) $current[ $key ], $value ) : array_merge( $value, array_filter( (array) $current[ $key ] ) );
				}
				if ( $merged !== $current[ $key ] ) {
					$changes[ $key ] = $merged;
				}
				continue;
			}
			$value = is_string( $value ) ? sanitize_textarea_field( $value ) : $value;
			if ( $value !== $current[ $key ] && ( $overwrite || $current[ $key ] === $defaults[ $key ] || '' === $current[ $key ] ) ) {
				$changes[ $key ] = $value;
			}
		}
		if ( $changes ) {
			Toolkit::save( $changes );
		}
		return count( $changes );
	}

	/**
	 * Per-page redirects (SEOPress and The SEO Framework keep them in post meta):
	 * one rule from the address of each published page.
	 *
	 * @param string $source seopress or tsf.
	 * @return array[]
	 */
	private static function post_redirect_rows( $source ) {
		global $wpdb;
		$key  = 'seopress' === $source ? '_seopress_redirections_value' : 'redirect';
		$rows = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' ORDER BY post_id LIMIT 5000", $key ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- read-only import.
			$id   = (int) $r['post_id'];
			$code = 301;
			if ( 'publish' !== get_post_status( $id ) ) {
				continue;
			}
			if ( 'seopress' === $source ) {
				// Only enabled redirects, and not those meant for logged-in users only.
				if ( 'yes' !== get_post_meta( $id, '_seopress_redirections_enabled', true ) || 'only_logged_in' === get_post_meta( $id, '_seopress_redirections_logged_status', true ) ) {
					continue;
				}
				$type = (int) get_post_meta( $id, '_seopress_redirections_type', true );
				$code = in_array( $type, Redirects::CODES, true ) ? $type : 301;
			}
			$link  = (string) get_permalink( $id );
			$path  = (string) wp_parse_url( $link, PHP_URL_PATH );
			$query = (string) wp_parse_url( $link, PHP_URL_QUERY );
			if ( '' !== $path ) {
				$rows[] = array( $path . ( '' !== $query ? '?' . $query : '' ), (string) $r['meta_value'], $code, 'exact' );
			}
		}
		return $rows;
	}

	/**
	 * Redirect rules of a source: [source, target, code, match_type].
	 *
	 * @param string $source Source.
	 * @return array[]
	 */
	public static function redirect_rows( $source ) {
		global $wpdb;
		$rows = array();
		if ( 'redirection' === $source && self::table_exists( $wpdb->prefix . 'redirection_items' ) ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT url, regex, action_type, action_code, action_data FROM %i WHERE status = 'enabled' LIMIT 5000", $wpdb->prefix . 'redirection_items' ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only import.
				$code   = (int) $r['action_code'];
				$target = 'url' === $r['action_type'] ? (string) $r['action_data'] : '';
				if ( 'url' !== $r['action_type'] && ! in_array( $code, array( 410, 451 ), true ) ) {
					continue;
				}
				if ( is_serialized( $target ) ) {
					continue; // Conditional redirects (by login, referrer...) are not supported.
				}
				$rows[] = array( (string) $r['url'], $target, $code, $r['regex'] ? 'regex' : 'exact' );
			}
		} elseif ( 'rankmath' === $source && self::table_exists( $wpdb->prefix . 'rank_math_redirections' ) ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT sources, url_to, header_code FROM %i WHERE status = 'active' LIMIT 5000", $wpdb->prefix . 'rank_math_redirections' ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only import.
				// Arrays only: never instantiate objects from another plugin's table.
				$sources = is_serialized( $r['sources'] ) ? @unserialize( trim( $r['sources'] ), array( 'allowed_classes' => false ) ) : $r['sources']; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- objects disabled; malformed data is skipped like maybe_unserialize() does.
				foreach ( is_array( $sources ) ? $sources : array() as $s ) {
					if ( ! is_array( $s ) || empty( $s['pattern'] ) ) {
						continue;
					}
					$cmp  = isset( $s['comparison'] ) ? $s['comparison'] : 'exact';
					$type = 'regex' === $cmp ? 'regex' : 'exact';
					if ( in_array( $cmp, array( 'contains', 'start', 'end' ), true ) ) {
						// Rank Math compares these as plain strings on the path without its
						// slashes ("Begins with" old-blog also matches /old-blogging): patterns here.
						$quoted       = preg_quote( untrailingslashit( (string) $s['pattern'] ), '#' );
						$type         = 'regex';
						$s['pattern'] = 'start' === $cmp ? '^/' . ltrim( $quoted, '/' ) : ( 'end' === $cmp ? $quoted . '/?$' : $quoted );
					} elseif ( 'regex' === $cmp ) {
						// Rank Math matches the path without its leading slash ("^old/(.*)"); ours has one.
						$s['pattern'] = preg_replace( '#^\^(?!/)#', '^/', (string) $s['pattern'] );
					}
					$rows[] = array( 'exact' === $type ? '/' . ltrim( $s['pattern'], '/' ) : $s['pattern'], (string) $r['url_to'], (int) $r['header_code'], $type );
				}
			}
		} elseif ( 'yoast' === $source ) {
			foreach ( (array) get_option( 'wpseo-premium-redirects-export-plain', array() ) as $from => $r ) {
				if ( is_array( $r ) && isset( $r['url'] ) ) {
					$rows[] = array( '/' . ltrim( (string) $from, '/' ), (string) $r['url'], isset( $r['type'] ) ? (int) $r['type'] : 301, 'exact' );
				}
			}
			foreach ( (array) get_option( 'wpseo-premium-redirects-export-regex', array() ) as $from => $r ) {
				if ( is_array( $r ) && isset( $r['url'] ) ) {
					$rows[] = array( (string) $from, (string) $r['url'], isset( $r['type'] ) ? (int) $r['type'] : 301, 'regex' );
				}
			}
		} elseif ( 'seopress' === $source || 'tsf' === $source ) {
			$rows = self::post_redirect_rows( $source );
		}
		return $rows;
	}

	/**
	 * Copies redirects. A rule LLM Pulse already has for the same address is
	 * kept unless overwriting, so a second run adds nothing.
	 *
	 * @param string $source    Source.
	 * @param bool   $overwrite Replace rules already set in LLM Pulse.
	 * @return array { added, errors, kept }
	 */
	public static function import_redirects( $source, $overwrite = false ) {
		global $wpdb;
		$table  = Installer::tables()['redirects'];
		$added  = 0;
		$errors = 0;
		$kept   = 0;
		foreach ( self::redirect_rows( $source ) as $r ) {
			$type = in_array( $r[3], Redirects::TYPES, true ) ? $r[3] : 'exact';
			$from = substr( 'regex' === $type ? trim( (string) $r[0] ) : Redirects::normalize( $r[0] ), 0, 255 );
			$id   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source = %s AND match_type = %s LIMIT 1', $table, $from, $type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table lookup.
			if ( $id && ! $overwrite ) {
				++$kept;
				continue;
			}
			$result = Redirects::save(
				array(
					'id'         => $id,
					'source'     => $r[0],
					'target'     => $r[1],
					'code'       => $r[2],
					'match_type' => $type,
					'origin'     => 'import',
					/* translators: %s: plugin name. */
					'note'       => sprintf( __( 'Imported from %s', 'llm-pulse' ), self::names()[ $source ] ),
				)
			);
			is_wp_error( $result ) ? ++$errors : ++$added;
		}
		return array(
			'added'  => $added,
			'errors' => $errors,
			'kept'   => $kept,
		);
	}
}
