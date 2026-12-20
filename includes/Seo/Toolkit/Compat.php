<?php
/**
 * Detects other SEO plugins and decides, feature by feature, whether the LLM
 * Pulse SEO toolkit may print anything. A feature another plugin already
 * covers is never output twice: it stays off and, where that plugin offers
 * extension points, LLM Pulse augments it instead.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * SEO plugin compatibility.
 */
final class Compat {

	/**
	 * Known SEO plugins: key => [name, detector, features they cover].
	 *
	 * @return array
	 */
	public static function plugins() {
		$all = array( 'meta', 'social', 'schema', 'sitemaps', 'breadcrumbs', 'feed', 'robots_txt' );
		return array(
			'yoast'      => array( 'Yoast SEO', defined( 'WPSEO_VERSION' ), $all ),
			'rankmath'   => array( 'Rank Math SEO', self::rank_math_running(), $all ),
			'aioseo'     => array( 'All in One SEO', defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ), $all ),
			'seopress'   => array( 'SEOPress', defined( 'SEOPRESS_VERSION' ), array( 'meta', 'social', 'schema', 'sitemaps', 'breadcrumbs', 'robots_txt' ) ),
			'tsf'        => array( 'The SEO Framework', defined( 'THE_SEO_FRAMEWORK_VERSION' ), array( 'meta', 'social', 'schema', 'sitemaps', 'robots_txt' ) ),
			'slimseo'    => array( 'Slim SEO', defined( 'SLIM_SEO_VER' ), array( 'meta', 'social', 'schema', 'sitemaps', 'breadcrumbs', 'robots_txt' ) ),
			'squirrly'   => array( 'Squirrly SEO', defined( 'SQ_VERSION' ), array( 'meta', 'social', 'schema', 'sitemaps', 'robots_txt' ) ),
			'smartcrawl' => array( 'SmartCrawl', defined( 'SMARTCRAWL_VERSION' ), array( 'meta', 'social', 'schema', 'sitemaps', 'robots_txt' ) ),
		);
	}

	/**
	 * Active SEO plugins: key => name.
	 *
	 * @return array
	 */
	public static function active() {
		$out = array();
		foreach ( self::plugins() as $key => $p ) {
			if ( $p[1] ) {
				$out[ $key ] = $p[0];
			}
		}
		/**
		 * Filters the SEO plugins LLM Pulse considers active.
		 *
		 * @param array $out key => name.
		 */
		return apply_filters( 'llmpulse_seo_active_plugins', $out );
	}

	/**
	 * The plugin that already covers a feature, or ''.
	 *
	 * @param string $feature Feature key.
	 * @return string Plugin name.
	 */
	public static function owner( $feature ) {
		$active = self::active();
		foreach ( self::plugins() as $key => $p ) {
			if ( isset( $active[ $key ] ) && in_array( $feature, $p[2], true ) ) {
				return $p[0];
			}
		}
		if ( 'redirects' === $feature ) {
			$redirect_plugins = array(
				'Redirection'           => defined( 'REDIRECTION_VERSION' ),
				'Rank Math SEO'         => self::rank_math_module( 'redirections' ),
				'Yoast SEO Premium'     => defined( 'WPSEO_PREMIUM_VERSION' ) || defined( 'WPSEO_PREMIUM_FILE' ),
				'All in One SEO'        => function_exists( 'aioseoRedirects' ),
				'SEOPress PRO'          => defined( 'SEOPRESS_PRO_VERSION' ),
				'Safe Redirect Manager' => class_exists( 'SRM_Redirect' ),
				'Simple 301 Redirects'  => class_exists( 'Simple301redirects' ) || defined( 'SIMPLE301REDIRECTS_VERSION' ),
			);
			foreach ( $redirect_plugins as $name => $on ) {
				if ( $on ) {
					return $name;
				}
			}
		}
		if ( 'sitemaps' === $feature && ( class_exists( 'GoogleSitemapGeneratorLoader' ) || defined( 'SM_SUPPORTFEED_URL' ) ) ) {
			return 'XML Sitemaps';
		}
		if ( 'indexnow' === $feature ) {
			if ( self::rank_math_module( 'instant-indexing' ) ) {
				return 'Rank Math SEO';
			}
			if ( defined( 'WPSEO_PREMIUM_FILE' ) && class_exists( '\WPSEO_Options' ) && \WPSEO_Options::get( 'enable_index_now', true ) ) {
				return 'Yoast SEO Premium';
			}
			if ( defined( 'INDEXNOW_PLUGIN_VERSION' ) || class_exists( 'BWT_IndexNow_Admin_Routes' ) || function_exists( 'indexnow_init' ) ) {
				return 'IndexNow';
			}
			if ( defined( 'AIOSEO_VERSION' ) ) {
				return 'All in One SEO';
			}
		}
		return '';
	}

	/**
	 * Whether Rank Math is active and running: until its setup wizard is done
	 * (or its registration skipped) it loads no module and prints nothing.
	 *
	 * @return bool
	 */
	public static function rank_math_running() {
		if ( ! defined( 'RANK_MATH_VERSION' ) && ! class_exists( 'RankMath' ) ) {
			return false;
		}
		if ( is_callable( array( '\RankMath\Helper', 'is_invalid_registration' ) ) ) {
			return ! \RankMath\Helper::is_invalid_registration();
		}
		return true;
	}

	/**
	 * Whether a Rank Math module is on.
	 *
	 * @param string $module Module id.
	 * @return bool
	 */
	public static function rank_math_module( $module ) {
		if ( ! self::rank_math_running() ) {
			return false;
		}
		$modules = get_option( 'rank_math_modules', array() );
		return is_array( $modules ) && in_array( $module, $modules, true );
	}

	/**
	 * Whether another plugin serves /llms.txt (Yoast and Rank Math can).
	 *
	 * @return string Plugin name or ''.
	 */
	public static function llms_txt_owner() {
		if ( defined( 'WPSEO_VERSION' ) && class_exists( '\WPSEO_Options' ) && \WPSEO_Options::get( 'enable_llms_txt', false ) ) {
			return 'Yoast SEO';
		}
		if ( self::rank_math_module( 'llms-txt' ) ) {
			return 'Rank Math SEO';
		}
		if ( function_exists( 'aioseo' ) ) {
			try {
				$aioseo = aioseo();
				if ( isset( $aioseo->options->sitemap->llms ) && $aioseo->options->sitemap->llms->enable ) {
					return 'All in One SEO';
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // Older AIOSEO without llms.txt.
			}
		}
		if ( defined( 'SQ_VERSION' ) ) {
			$sq = json_decode( (string) get_option( 'sq_options', '' ), true );
			if ( is_array( $sq ) && ! empty( $sq['sq_auto_llms'] ) ) {
				return 'Squirrly SEO';
			}
		}
		/**
		 * Filters which plugin serves /llms.txt ('' for none).
		 *
		 * @param string $owner Plugin name.
		 */
		return (string) apply_filters( 'llmpulse_llms_txt_owner', '' );
	}
}
