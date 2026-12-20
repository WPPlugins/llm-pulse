<?php
/**
 * URL normalization identical to LLM Pulse's Analytics::UrlNormalizer, so a
 * WordPress permalink hashes to the url_sha256 the citation endpoints use;
 * and mapping of cited URLs back to WordPress posts.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Support;

defined( 'ABSPATH' ) || exit;

/**
 * URL helpers.
 */
final class Url {

	const TRACKING = '/^(utm_|fbclid|gclid|yclid|mc_eid|mc_cid)/i';

	/**
	 * Normalizes like Analytics::UrlNormalizer.normalize: lowercase host, no
	 * fragment, tracking params dropped and the rest sorted by name, trailing
	 * slash removed except for the root, empty path becomes /.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function normalize( $url ) {
		$url   = (string) $url;
		$parts = wp_parse_url( $url );
		if ( false === $parts || empty( $parts['scheme'] ) ) {
			return $url;
		}
		$out = $parts['scheme'] . '://';
		if ( isset( $parts['user'] ) ) {
			$out .= $parts['user'] . ( isset( $parts['pass'] ) ? ':' . $parts['pass'] : '' ) . '@';
		}
		$host = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$out .= $host;
		if ( isset( $parts['port'] ) ) {
			$default = ( 'https' === $parts['scheme'] && 443 === (int) $parts['port'] ) || ( 'http' === $parts['scheme'] && 80 === (int) $parts['port'] );
			if ( ! $default ) {
				$out .= ':' . $parts['port'];
			}
		}
		$path = isset( $parts['path'] ) ? $parts['path'] : '';
		if ( '' !== $path && '/' !== $path && '/' === substr( $path, -1 ) ) {
			// Ruby's chomp('/') removes one slash only: "/a//" stays "/a/".
			$path = substr( $path, 0, -1 );
		}
		if ( '' === $path && '' !== $host ) {
			$path = '/';
		}
		$out .= $path;
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$pairs = array();
			foreach ( explode( '&', $parts['query'] ) as $pair ) {
				if ( '' === $pair ) {
					continue;
				}
				$kv    = explode( '=', $pair, 2 );
				$name  = urldecode( $kv[0] );
				$value = isset( $kv[1] ) ? urldecode( $kv[1] ) : '';
				if ( preg_match( self::TRACKING, $name ) ) {
					continue;
				}
				$pairs[] = array( $name, $value );
			}
			if ( $pairs ) {
				// Ruby's sort_by(&:first) is stable on equal keys; keep original order for ties.
				$indexed = array();
				foreach ( $pairs as $i => $p ) {
					$indexed[] = array( $p[0], $i, $p[1] );
				}
				usort(
					$indexed,
					static function ( $a, $b ) {
						$cmp = strcmp( $a[0], $b[0] );
						return 0 !== $cmp ? $cmp : $a[1] - $b[1];
					}
				);
				$encoded = array();
				foreach ( $indexed as $p ) {
					$encoded[] = self::www_form( $p[0] ) . '=' . self::www_form( $p[2] );
				}
				$out .= '?' . implode( '&', $encoded );
			}
		}
		return $out;
	}

	/**
	 * Ruby URI.encode_www_form_component equivalent.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function www_form( $value ) {
		// Ruby leaves *-._ and alphanumerics, encodes ~ and turns spaces into +.
		return str_replace( array( '%2A', '%20', '~' ), array( '*', '+', '%7E' ), rawurlencode( (string) $value ) );
	}

	/**
	 * url_sha256 of a URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function sha( $url ) {
		return hash( 'sha256', self::normalize( $url ) );
	}

	/**
	 * Hosts this site answers on (home and site URL, with and without www).
	 *
	 * @return string[]
	 */
	public static function own_hosts() {
		$hosts = array();
		foreach ( array( home_url(), site_url() ) as $url ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$port = wp_parse_url( $url, PHP_URL_PORT );
			if ( $host ) {
				$hosts[] = $host . ( $port ? ':' . $port : '' );
				$bare    = preg_replace( '/^www\./', '', $host );
				$hosts[] = $bare . ( $port ? ':' . $port : '' );
				$hosts[] = 'www.' . $bare . ( $port ? ':' . $port : '' );
			}
		}
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Whether a URL points at this site.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_own( $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		$port = wp_parse_url( (string) $url, PHP_URL_PORT );
		return '' !== $host && in_array( $host . ( $port ? ':' . $port : '' ), self::own_hosts(), true );
	}

	/**
	 * The post a URL of this site points at, 0 when none. Cached per request.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	public static function to_post_id( $url ) {
		static $memo = array();
		$url = (string) $url;
		if ( isset( $memo[ $url ] ) ) {
			return $memo[ $url ];
		}
		$id = 0;
		if ( self::is_own( $url ) ) {
			$id = (int) url_to_postid( $url );
			if ( ! $id ) {
				$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
				if ( '' === $path ) {
					// page_on_front is kept after switching to "Your latest posts": only a static front page counts.
					$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
					$id    = $front ? $front : 0;
				} else {
					$segments = explode( '/', $path );
					$slug     = end( $segments );
					$types    = array_values( array_intersect( array( 'product', 'post', 'page' ), get_post_types( array( 'public' => true ) ) ) );
					$found    = get_posts(
						array(
							'name'             => sanitize_title( $slug ),
							'post_type'        => $types ? $types : array( 'post', 'page' ),
							'post_status'      => 'publish',
							'numberposts'      => 1,
							'fields'           => 'ids',
							'suppress_filters' => false,
						)
					);
					$id       = $found ? (int) $found[0] : 0;
				}
			}
		}
		$memo[ $url ] = $id;
		return $id;
	}

	/**
	 * Host the project should track for this site (no www).
	 *
	 * @return string
	 */
	public static function site_host() {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		return preg_replace( '/^www\./', '', $host ) . ( $port ? ':' . $port : '' );
	}
}
