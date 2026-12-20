<?php
/**
 * Small files served from the site root without touching the server:
 * ads.txt and app-ads.txt, and the verification files of Google Search
 * Console (googleXXXX.html) and Bing Webmaster Tools (BingSiteAuth.xml).
 * A real file with the same name always wins.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * Site files feature.
 */
final class SiteFiles {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'parse_request', array( __CLASS__, 'serve' ), 0 );
	}

	/**
	 * The plugin that manages ads.txt, or ''.
	 *
	 * @return string
	 */
	public static function ads_owner() {
		if ( defined( 'ADVADS_VERSION' ) ) {
			return 'Advanced Ads';
		}
		if ( defined( 'ADS_TXT_MANAGER_VERSION' ) || function_exists( 'tenup_display_ads_txt' ) ) {
			return 'Ads.txt Manager';
		}
		return '';
	}

	/**
	 * Files to serve: path => [body, content type].
	 *
	 * @return array
	 */
	public static function files() {
		$o     = Toolkit::options();
		$files = array();
		if ( '' === self::ads_owner() ) {
			foreach ( array( 'ads_txt' => 'ads.txt', 'app_ads_txt' => 'app-ads.txt' ) as $key => $name ) {
				if ( '' !== trim( (string) $o[ $key ] ) ) {
					$files[ $name ] = array( (string) $o[ $key ] . "\n", 'text/plain' );
				}
			}
		}
		$google = (string) $o['google_html_file'];
		if ( preg_match( '/^google[a-z0-9]{8,40}\.html$/', $google ) ) {
			$files[ $google ] = array( 'google-site-verification: ' . $google, 'text/html' );
		}
		$bing = (string) $o['bing_xml_code'];
		if ( preg_match( '/^[A-F0-9]{16,64}$/i', $bing ) ) {
			$files['BingSiteAuth.xml'] = array( '<?xml version="1.0"?>' . "\n" . '<users>' . "\n\t" . '<user>' . strtoupper( $bing ) . '</user>' . "\n" . '</users>', 'application/xml' );
		}
		return $files;
	}

	/**
	 * Answers requests for the files.
	 *
	 * @param \WP $wp Request.
	 */
	public static function serve( $wp ) {
		unset( $wp );
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw.
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' === $path || 0 !== strpos( $path, $home . '/' ) ) {
			return;
		}
		$name  = substr( $path, strlen( $home ) + 1 );
		$files = self::files();
		if ( ! isset( $files[ $name ] ) ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: ' . $files[ $name ][1] . '; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		if ( 'text/html' === $files[ $name ][1] ) {
			echo esc_html( $files[ $name ][0] );
		} elseif ( 'application/xml' === $files[ $name ][1] ) {
			$bing = strtoupper( (string) Toolkit::options()['bing_xml_code'] );
			echo '<?xml version="1.0"?>' . "\n" . '<users>' . "\n\t" . '<user>' . esc_html( $bing ) . '</user>' . "\n" . '</users>';
		} else {
			echo $files[ $name ][0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text file (text/plain + nosniff) built from validated values.
		}
		exit;
	}

	/**
	 * Cleans an ads.txt body (one record per line, no markup).
	 *
	 * @param string $body Body.
	 * @return string
	 */
	public static function clean_ads( $body ) {
		$lines = array();
		foreach ( preg_split( '/\r\n|\r|\n/', wp_strip_all_tags( wp_check_invalid_utf8( (string) $body ) ) ) as $line ) {
			$lines[] = rtrim( $line );
		}
		return trim( substr( implode( "\n", $lines ), 0, 100000 ) );
	}

	/**
	 * Whether a real file hides a virtual one.
	 *
	 * @param string $name File name.
	 * @return bool
	 */
	public static function physical( $name ) {
		return file_exists( ABSPATH . $name );
	}
}
