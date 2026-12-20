<?php
/**
 * Webmaster tools verification meta tags.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Verification feature.
 */
final class Verification {

	/**
	 * Services: key => [label, meta name, where to get the code].
	 *
	 * @return array
	 */
	public static function services() {
		return array(
			'google'    => array( 'Google Search Console', 'google-site-verification', 'https://search.google.com/search-console' ),
			'bing'      => array( 'Bing Webmaster Tools', 'msvalidate.01', 'https://www.bing.com/webmasters' ),
			'yandex'    => array( 'Yandex Webmaster', 'yandex-verification', 'https://webmaster.yandex.com' ),
			'baidu'     => array( 'Baidu Webmaster Tools', 'baidu-site-verification', 'https://ziyuan.baidu.com' ),
			'naver'     => array( 'Naver Search Advisor', 'naver-site-verification', 'https://searchadvisor.naver.com' ),
			'pinterest' => array( 'Pinterest', 'p:domain_verify', 'https://www.pinterest.com/settings/claim' ),
			'facebook'  => array( 'Facebook (Meta) domain', 'facebook-domain-verification', 'https://business.facebook.com/settings/owned-domains' ),
		);
	}

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'wp_head', array( __CLASS__, 'output' ), 1 );
	}

	/**
	 * Extracts the code from a pasted value (the code itself or the whole meta tag).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function clean( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '/content=["\']([^"\']+)["\']/i', $value, $m ) ) {
			$value = $m[1];
		}
		return (string) preg_replace( '/[^A-Za-z0-9_\-\.=+\/:]/', '', $value );
	}

	/**
	 * Codes other SEO plugins hold: service => [plugin, code]. LLM Pulse
	 * prints its own code unless it is the very same one, so codes saved here
	 * keep working after an SEO plugin is installed (several verification
	 * tags are fine: each proves one owner) and no tag is printed twice.
	 *
	 * @return array
	 */
	public static function taken() {
		$out    = array();
		$active = Compat::active();
		$maps   = array(
			'yoast'    => array( 'wpseo', array( 'google' => 'googleverify', 'bing' => 'msverify', 'yandex' => 'yandexverify', 'baidu' => 'baiduverify' ) ),
			'rankmath' => array( 'rank-math-options-general', array( 'google' => 'google_verify', 'bing' => 'bing_verify', 'yandex' => 'yandex_verify', 'baidu' => 'baidu_verify', 'pinterest' => 'pinterest_verify' ) ),
			'seopress' => array( 'seopress_advanced_option_name', array( 'google' => 'seopress_advanced_advanced_google', 'bing' => 'seopress_advanced_advanced_bing', 'yandex' => 'seopress_advanced_advanced_yandex', 'baidu' => 'seopress_advanced_advanced_baidu', 'pinterest' => 'seopress_advanced_advanced_pinterest' ) ),
		);
		foreach ( $maps as $plugin => $map ) {
			if ( ! isset( $active[ $plugin ] ) ) {
				continue;
			}
			$opt = get_option( $map[0], array() );
			foreach ( $map[1] as $service => $key ) {
				if ( is_array( $opt ) && ! empty( $opt[ $key ] ) ) {
					$out[ $service ] = array( $active[ $plugin ], self::clean( $opt[ $key ] ) );
				}
			}
		}
		if ( isset( $active['yoast'] ) ) {
			// Yoast SEO keeps the Pinterest code with its social settings.
			$social = get_option( 'wpseo_social', array() );
			if ( is_array( $social ) && ! empty( $social['pinterestverify'] ) ) {
				$out['pinterest'] = array( $active['yoast'], self::clean( $social['pinterestverify'] ) );
			}
		}
		if ( isset( $active['aioseo'] ) ) {
			$o = json_decode( (string) get_option( 'aioseo_options', '' ), true );
			foreach ( array( 'google', 'bing', 'yandex', 'baidu', 'pinterest' ) as $service ) {
				if ( ! empty( $o['webmasterTools'][ $service ] ) ) {
					$out[ $service ] = array( $active['aioseo'], self::clean( $o['webmasterTools'][ $service ] ) );
				}
			}
		}
		return $out;
	}

	/**
	 * Prints the tags on the home page (where the services look for them).
	 */
	public static function output() {
		if ( ! is_front_page() ) {
			return;
		}
		$codes = (array) Toolkit::options()['verification'];
		$taken = self::taken();
		foreach ( self::services() as $key => $s ) {
			if ( ! empty( $codes[ $key ] ) && ! ( isset( $taken[ $key ] ) && $taken[ $key ][1] === $codes[ $key ] ) ) {
				echo '<meta name="' . esc_attr( $s[1] ) . '" content="' . esc_attr( $codes[ $key ] ) . '" />' . "\n";
			}
		}
	}
}
