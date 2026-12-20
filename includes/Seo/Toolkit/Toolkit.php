<?php
/**
 * The opt-in SEO toolkit: every feature is off until the site owner turns it
 * on, and a feature another SEO plugin already covers never runs (Compat).
 * With Yoast SEO, Rank Math and friends active, LLM Pulse augments their
 * output through their own filters instead of printing its own.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Feature registry and shared helpers.
 */
final class Toolkit {

	const OPTION = 'llmpulse_seo';

	/**
	 * Feature key => [label, description, class, group].
	 *
	 * @return array
	 */
	public static function features() {
		return array(
			'analysis'      => array( __( 'SEO and GEO traffic light', 'llm-pulse' ), __( 'Two scores for every page in the editor and the posts list: SEO (can search engines find it) and GEO (will AI assistants understand, trust and cite it), with the checks to fix. Prints nothing on your site, so it works next to any SEO plugin.', 'llm-pulse' ), Analysis::class, 'content' ),
			'meta'          => array( __( 'Titles, meta descriptions, robots and canonical', 'llm-pulse' ), __( 'Title templates, a description for every page (from the excerpt when you leave it empty), noindex, nofollow and canonical per page, and noindex rules for thin archives.', 'llm-pulse' ), Meta::class, 'appearance' ),
			'social'        => array( __( 'Open Graph and X cards', 'llm-pulse' ), __( 'Title, description and image when your pages are shared, with a default image.', 'llm-pulse' ), Social::class, 'appearance' ),
			'verification'  => array( __( 'Webmaster tools verification', 'llm-pulse' ), __( 'Verify the site in Google Search Console, Bing Webmaster Tools, Yandex, Baidu, Naver, Pinterest and Facebook without editing the theme.', 'llm-pulse' ), Verification::class, 'appearance' ),
			'feed'          => array( __( 'RSS feed protection', 'llm-pulse' ), __( 'Adds a link back to the original post in your feeds, so scraped copies credit you.', 'llm-pulse' ), Feed::class, 'appearance' ),
			'schema'        => array( __( 'Automatic structured data (JSON-LD)', 'llm-pulse' ), __( 'Organization or LocalBusiness with your profiles from LLM Pulse, WebSite, WebPage, Article, breadcrumbs and FAQ: the facts AI assistants read most reliably.', 'llm-pulse' ), Schema::class, 'schema' ),
			'custom_schema' => array( __( 'Custom structured data', 'llm-pulse' ), __( 'Your own JSON-LD, site-wide or per page, with ready templates (FAQ, HowTo, Product, Event, Service, Course, Recipe, Software, Video). Works alongside any SEO plugin.', 'llm-pulse' ), CustomSchema::class, 'schema' ),
			'breadcrumbs'   => array( __( 'Breadcrumbs', 'llm-pulse' ), __( 'A [llmpulse_breadcrumbs] shortcode and block with matching BreadcrumbList data.', 'llm-pulse' ), Breadcrumbs::class, 'schema' ),
			'sitemaps'      => array( __( 'Sitemap improvements', 'llm-pulse' ), __( 'Keeps the WordPress sitemap and adds last-modified dates, leaves out noindex pages and empty taxonomies.', 'llm-pulse' ), Sitemaps::class, 'crawling' ),
			'indexnow'      => array( __( 'IndexNow', 'llm-pulse' ), __( 'Tells Bing (behind ChatGPT search and Copilot), Yandex and others about new and updated pages within minutes.', 'llm-pulse' ), IndexNow::class, 'crawling' ),
			'robots_txt'    => array( __( 'robots.txt editor', 'llm-pulse' ), __( 'Write your own robots.txt rules from WordPress, with the sitemap line added for you. The AI crawler rules work with or without it.', 'llm-pulse' ), RobotsTxt::class, 'crawling' ),
			'redirects'     => array( __( 'Redirects and 404 monitor', 'llm-pulse' ), __( '301, 302, 307, 410 and 451 redirects (exact, prefix or pattern), automatic redirects when a permalink changes, and a log of missing pages, including the ones AI crawlers ask for.', 'llm-pulse' ), Redirects::class, 'crawling' ),
			'site_files'    => array( __( 'Verification files and ads.txt', 'llm-pulse' ), __( 'Serve ads.txt, app-ads.txt and the Google Search Console and Bing Webmaster Tools verification files without uploading anything.', 'llm-pulse' ), SiteFiles::class, 'appearance' ),
			'augment'       => array( __( 'Enrich your SEO plugin', 'llm-pulse' ), __( 'When Yoast SEO or Rank Math handle your SEO, add your LLM Pulse profiles (sameAs) to their Organization and FAQ data they do not produce.', 'llm-pulse' ), Augment::class, 'integration' ),
		);
	}

	/**
	 * Feature key => class, without labels: safe on plugins_loaded, before
	 * translations may load (WordPress 6.7+ warns otherwise).
	 *
	 * @return array
	 */
	public static function feature_classes() {
		return array(
			'analysis'      => Analysis::class,
			'meta'          => Meta::class,
			'social'        => Social::class,
			'verification'  => Verification::class,
			'feed'          => Feed::class,
			'schema'        => Schema::class,
			'custom_schema' => CustomSchema::class,
			'breadcrumbs'   => Breadcrumbs::class,
			'sitemaps'      => Sitemaps::class,
			'indexnow'      => IndexNow::class,
			'robots_txt'    => RobotsTxt::class,
			'redirects'     => Redirects::class,
			'site_files'    => SiteFiles::class,
			'augment'       => Augment::class,
		);
	}

	/**
	 * Feature groups.
	 *
	 * @return array
	 */
	public static function groups() {
		return array(
			'content'     => __( 'Content analysis', 'llm-pulse' ),
			'appearance'  => __( 'Search appearance', 'llm-pulse' ),
			'schema'      => __( 'Structured data', 'llm-pulse' ),
			'crawling'    => __( 'Crawling and indexing', 'llm-pulse' ),
			'integration' => __( 'Working with your SEO plugin', 'llm-pulse' ),
		);
	}

	/**
	 * Stored options merged over defaults.
	 *
	 * @return array
	 */
	public static function options() {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'             => array(),
			'title_template'      => '%title% %sep% %site%',
			'archive_template'    => '%title% %sep% %site%',
			'separator'           => '|',
			'home_title'          => '',
			'home_description'    => '',
			'noindex_author'      => false,
			'noindex_date'        => true,
			'noindex_tag'         => false,
			'noindex_paged'       => false,
			'noindex_empty_terms' => true,
			'redirect_attachment' => false,
			'og_image'            => 0,
			'twitter_site'        => '',
			'facebook_page'       => '',
			'org_type'            => 'Organization',
			'org_name'            => '',
			'org_logo'            => 0,
			'org_description'     => '',
			'org_email'           => '',
			'org_phone'           => '',
			'org_address'         => array(),
			'org_geo'             => array(),
			'org_hours'           => '',
			'org_price_range'     => '',
			'same_as'             => array(),
			'type_schema'         => array(
				'post' => 'BlogPosting',
				'page' => 'WebPage',
			),
			'custom_schema'       => '',
			'verification'        => array(),
			'feed_after'          => '',
			'robots_txt'          => '',
			'redirect_slugs'      => true,
			'log_404'             => true,
			'indexnow_key'        => '',
			'indexnow_log'        => array(),
			'faq_schema'          => true,
			'article_types'       => array( 'post' ),
			'keep_on_uninstall'   => true,
			'ads_txt'             => '',
			'app_ads_txt'         => '',
			'google_html_file'    => '',
			'bing_xml_code'       => '',
		);
	}

	/**
	 * Saves options.
	 *
	 * @param array $values Values.
	 */
	public static function save( array $values ) {
		update_option( self::OPTION, array_merge( self::options(), $values ), true );
	}

	/**
	 * Whether the owner turned a feature on.
	 *
	 * @param string $feature Feature.
	 * @return bool
	 */
	public static function wanted( $feature ) {
		$o = self::options();
		return ! empty( $o['enabled'][ $feature ] );
	}

	/**
	 * Whether a feature runs now: wanted and not covered by another plugin.
	 * "augment" is the opposite: it only runs alongside another plugin.
	 *
	 * @param string $feature Feature.
	 * @return bool
	 */
	public static function active( $feature ) {
		if ( ! self::wanted( $feature ) ) {
			return false;
		}
		if ( 'augment' === $feature ) {
			return (bool) array_intersect_key( Compat::active(), array( 'yoast' => 1, 'rankmath' => 1 ) );
		}
		return '' === Compat::owner( $feature );
	}

	/**
	 * Hooks the active features.
	 */
	public static function register() {
		add_action( 'init', array( PostFields::class, 'register_meta' ) );
		// Other SEO plugins are detected once every plugin has loaded.
		if ( did_action( 'plugins_loaded' ) && ! doing_action( 'plugins_loaded' ) ) {
			self::register_features();
		} else {
			add_action( 'plugins_loaded', array( __CLASS__, 'register_features' ), 20 );
		}
		// The IndexNow key file must answer even while the feature is being turned on.
		add_action( 'parse_request', array( IndexNow::class, 'serve_key' ), 1 );
	}

	/**
	 * Hooks the features that run now.
	 */
	public static function register_features() {
		foreach ( self::feature_classes() as $key => $class ) {
			if ( self::active( $key ) ) {
				$class::register();
			}
		}
		Breadcrumbs::register_output();
		if ( is_admin() ) {
			EditorPanel::register();
		}
	}

	/**
	 * Daily upkeep: brand profiles from LLM Pulse and the 404 log size.
	 */
	public static function daily() {
		if ( self::active( 'schema' ) || self::active( 'augment' ) ) {
			self::refresh_same_as();
		}
		if ( self::wanted( 'redirects' ) ) {
			Redirects::prune();
		}
	}

	/**
	 * Title separator.
	 *
	 * @return string
	 */
	public static function separator() {
		$o = self::options();
		return '' !== trim( (string) $o['separator'] ) ? (string) $o['separator'] : '|';
	}

	/**
	 * Organization name.
	 *
	 * @return string
	 */
	public static function org_name() {
		$o = self::options();
		if ( '' !== trim( (string) $o['org_name'] ) ) {
			return (string) $o['org_name'];
		}
		$project = Settings::get( 'project_name' );
		return $project ? (string) $project : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Profiles of the brand: manual ones plus LLM Pulse owned media profiles.
	 *
	 * @return string[]
	 */
	public static function same_as() {
		$o     = self::options();
		$urls  = is_array( $o['same_as'] ) ? $o['same_as'] : array();
		$from  = get_option( 'llmpulse_same_as', array() );
		$urls  = array_merge( $urls, is_array( $from ) ? $from : array() );
		$clean = array();
		foreach ( $urls as $u ) {
			$u = esc_url_raw( trim( (string) $u ) );
			if ( $u && 0 === strpos( $u, 'http' ) ) {
				$clean[] = $u;
			}
		}
		return array_values( array_unique( $clean ) );
	}

	/**
	 * Refreshes the LLM Pulse owned media profiles used for sameAs (daily cron, Brand save).
	 *
	 * @param bool $fresh Skip the cache.
	 */
	public static function refresh_same_as( $fresh = false ) {
		if ( ! Settings::is_connected() ) {
			return;
		}
		$path = '/projects/' . \LLMPulse\Api\Api::pid() . '/owned_media';
		$data = $fresh ? \LLMPulse\Api\Api::try_get( $path, array( 'project_id' => false ), 0 ) : \LLMPulse\Api\Api::try_get( $path, array( 'project_id' => false ), DAY_IN_SECONDS );
		if ( ! is_array( $data ) ) {
			return;
		}
		$urls = array();
		foreach ( isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array() as $key => $value ) {
			if ( is_string( $value ) && preg_match( '/_url$/', $key ) && $value ) {
				$urls[] = $value;
			} elseif ( is_array( $value ) && preg_match( '/_urls$/', $key ) ) {
				$urls = array_merge( $urls, array_filter( $value, 'is_string' ) );
			}
		}
		foreach ( isset( $data['settings']['reddit_subreddits'] ) ? (array) $data['settings']['reddit_subreddits'] : array() as $sub ) {
			// Only an "r/" prefix goes: ltrim() with "r/" also ate the first letters of "running".
			$urls[] = 'https://www.reddit.com/r/' . rawurlencode( (string) preg_replace( '#^/?r/#i', '', (string) $sub ) ) . '/';
		}
		update_option( 'llmpulse_same_as', array_values( array_unique( array_map( 'esc_url_raw', $urls ) ) ), false );
	}

	/**
	 * Image URL of an attachment id.
	 *
	 * @param int    $id   Attachment.
	 * @param string $size Size.
	 * @return string
	 */
	public static function image( $id, $size = 'full' ) {
		$src = $id ? wp_get_attachment_image_src( (int) $id, $size ) : false;
		return $src ? (string) $src[0] : '';
	}

	/**
	 * Logo of the organization: setting, custom logo, then site icon.
	 *
	 * @return string
	 */
	public static function logo() {
		$o  = self::options();
		$id = (int) $o['org_logo'];
		if ( ! $id ) {
			$id = (int) get_theme_mod( 'custom_logo' );
		}
		if ( ! $id ) {
			$id = (int) get_option( 'site_icon' );
		}
		return self::image( $id );
	}
}
