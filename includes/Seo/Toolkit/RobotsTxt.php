<?php
/**
 * robots.txt editor: the site owner's own rules replace the WordPress default
 * (the AI crawler rules and the sitemap line are still added), plus a linter
 * and a tester that says whether a crawler may fetch a URL, following the
 * Robots Exclusion Protocol (RFC 9309: longest match wins, Allow wins ties,
 * "*" and "$" wildcards).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * robots.txt editor feature.
 */
final class RobotsTxt {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_filter( 'robots_txt', array( __CLASS__, 'filter' ), 5, 2 );
	}

	/**
	 * Replaces the default body with the custom one.
	 *
	 * @param string $output Body.
	 * @param string $public blog_public.
	 * @return string
	 */
	public static function filter( $output, $public ) {
		$custom = trim( (string) Toolkit::options()['robots_txt'] );
		if ( '' === $custom || '0' === (string) $public ) {
			return $output;
		}
		if ( ! preg_match( '/^\s*sitemap\s*:/im', $custom ) ) {
			$sitemap = self::sitemap_url();
			if ( $sitemap ) {
				$custom .= "\n\nSitemap: " . $sitemap;
			}
		}
		return $custom . "\n";
	}

	/**
	 * The sitemap index URL (core or the active SEO plugin).
	 *
	 * @return string
	 */
	public static function sitemap_url() {
		$yoast = defined( 'WPSEO_VERSION' ) && ( ! class_exists( '\WPSEO_Options' ) || \WPSEO_Options::get( 'enable_xml_sitemap', true ) );
		if ( $yoast || Compat::rank_math_module( 'sitemap' ) ) {
			return home_url( '/sitemap_index.xml' );
		}
		if ( function_exists( 'wp_sitemaps_get_server' ) && wp_sitemaps_get_server()->sitemaps_enabled() ) {
			return (string) get_sitemap_url( 'index' );
		}
		return '';
	}

	/**
	 * The WordPress default body.
	 *
	 * @return string
	 */
	public static function default_body() {
		$path = (string) wp_parse_url( site_url(), PHP_URL_PATH );
		return "User-agent: *\nDisallow: " . $path . "/wp-admin/\nAllow: " . $path . "/wp-admin/admin-ajax.php";
	}

	/**
	 * The robots.txt crawlers receive now.
	 *
	 * @return string
	 */
	public static function effective() {
		if ( self::physical_file() ) {
			return (string) file_get_contents( ABSPATH . 'robots.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		}
		$public = (string) get_option( 'blog_public' );
		$output = '0' === $public ? "User-agent: *\nDisallow: /\n" : self::default_body() . "\n";
		return (string) apply_filters( 'robots_txt', $output, $public ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	/**
	 * Whether a static robots.txt file hides the virtual one.
	 *
	 * @return bool
	 */
	public static function physical_file() {
		return file_exists( ABSPATH . 'robots.txt' );
	}

	/**
	 * Parses into groups.
	 *
	 * @param string $body Body.
	 * @return array { groups: [ { agents: [], rules: [[allow(bool), path]] } ], sitemaps: [], errors: [[line, message]] }
	 */
	public static function parse( $body ) {
		$groups   = array();
		$sitemaps = array();
		$errors   = array();
		$current  = null;
		$last     = '';
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $body ) as $n => $line ) {
			$line = trim( preg_replace( '/#.*$/', '', $line ) );
			if ( '' === $line ) {
				continue;
			}
			if ( ! preg_match( '/^([A-Za-z-]+)\s*:\s*(.*)$/', $line, $m ) ) {
				/* translators: %s: line text. */
				$errors[] = array( $n + 1, sprintf( __( 'Not a "field: value" line: %s', 'llm-pulse' ), $line ) );
				continue;
			}
			$field = strtolower( $m[1] );
			$value = trim( $m[2] );
			if ( 'user-agent' === $field ) {
				if ( 'user-agent' !== $last || null === $current ) {
					$groups[] = array(
						'agents' => array(),
						'rules'  => array(),
					);
					$current  = count( $groups ) - 1;
				}
				// The product token: "Googlebot/2.1" is the Googlebot group, as crawlers read it.
				$groups[ $current ]['agents'][] = strtolower( preg_match( '/^[A-Za-z_-]+/', $value, $token ) ? $token[0] : $value );
			} elseif ( in_array( $field, array( 'allow', 'disallow' ), true ) ) {
				if ( null === $current ) {
					$errors[] = array( $n + 1, __( 'Rule before any User-agent line: crawlers ignore it.', 'llm-pulse' ) );
				} elseif ( '' !== $value ) {
					$groups[ $current ]['rules'][] = array( 'allow' === $field, $value );
				}
			} elseif ( 'sitemap' === $field ) {
				$sitemaps[] = $value;
				if ( ! preg_match( '#^https?://#i', $value ) ) {
					$errors[] = array( $n + 1, __( 'Sitemap must be a full URL.', 'llm-pulse' ) );
				}
			} elseif ( ! in_array( $field, array( 'crawl-delay', 'host', 'clean-param', 'content-signal' ), true ) ) {
				/* translators: %s: directive. */
				$errors[] = array( $n + 1, sprintf( __( 'Unknown directive "%s".', 'llm-pulse' ), $m[1] ) );
			}
			$last = $field;
		}
		return array(
			'groups'   => $groups,
			'sitemaps' => $sitemaps,
			'errors'   => $errors,
		);
	}

	/**
	 * Warnings about a body.
	 *
	 * @param string $body Body.
	 * @return string[]
	 */
	public static function lint( $body ) {
		$parsed   = self::parse( $body );
		$warnings = array();
		foreach ( $parsed['errors'] as $e ) {
			/* translators: 1: line number, 2: message. */
			$warnings[] = sprintf( __( 'Line %1$d: %2$s', 'llm-pulse' ), $e[0], $e[1] );
		}
		foreach ( $parsed['groups'] as $g ) {
			if ( in_array( '*', $g['agents'], true ) ) {
				foreach ( $g['rules'] as $r ) {
					if ( ! $r[0] && '/' === $r[1] ) {
						$warnings[] = __( 'All crawlers are blocked from the whole site (User-agent: * / Disallow: /). Search engines and AI assistants will drop your pages.', 'llm-pulse' );
					}
					if ( ! $r[0] && preg_match( '#/wp-(content|includes)/?$#', $r[1] ) ) {
						$warnings[] = __( 'Blocking wp-content or wp-includes hides CSS, JavaScript and images that search engines need to render your pages.', 'llm-pulse' );
					}
				}
			}
		}
		if ( ! $parsed['sitemaps'] && ! self::sitemap_url() ) {
			$warnings[] = __( 'No sitemap is listed.', 'llm-pulse' );
		}
		return array_values( array_unique( $warnings ) );
	}

	/**
	 * Whether a user agent may fetch a path.
	 *
	 * @param string $body  robots.txt.
	 * @param string $agent Product token (Googlebot, GPTBot...).
	 * @param string $path  Path with query.
	 * @return array { allowed: bool, rule: string, group: string }
	 */
	public static function test( $body, $agent, $path ) {
		$parsed = self::parse( $body );
		$agent  = strtolower( trim( $agent ) );
		$rules  = array();
		$group  = '';
		foreach ( $parsed['groups'] as $g ) {
			if ( in_array( $agent, $g['agents'], true ) ) {
				$rules = array_merge( $rules, $g['rules'] );
				$group = $agent;
			}
		}
		if ( '' === $group ) {
			foreach ( $parsed['groups'] as $g ) {
				if ( in_array( '*', $g['agents'], true ) ) {
					$rules = array_merge( $rules, $g['rules'] );
					$group = '*';
				}
			}
		}
		$best = null;
		// RFC 9309 2.2.2: paths and rules are compared percent-encoded ("/café" is "/caf%C3%A9").
		$encoded = self::encode( $path );
		foreach ( $rules as $r ) {
			$pattern = self::encode( $r[1] );
			if ( self::matches( $pattern, $encoded ) ) {
				$len = strlen( $pattern );
				if ( null === $best || $len > $best[2] || ( $len === $best[2] && $r[0] && ! $best[0] ) ) {
					$best = array( $r[0], $r[1], $len );
				}
			}
		}
		if ( '/robots.txt' === explode( '?', $path, 2 )[0] ) {
			$best = null; // RFC 9309 2.2.2: /robots.txt itself is always allowed.
		}
		return array(
			'allowed' => null === $best || $best[0],
			'rule'    => null === $best ? '' : ( $best[0] ? 'Allow: ' : 'Disallow: ' ) . $best[1],
			'group'   => $group,
		);
	}

	/**
	 * Percent-encodes non-ASCII octets and upper-cases existing escapes.
	 *
	 * @param string $value Path or pattern.
	 * @return string
	 */
	private static function encode( $value ) {
		$value = (string) preg_replace_callback(
			'/%[0-9a-fA-F]{2}/',
			static function ( $m ) {
				return strtoupper( $m[0] );
			},
			(string) $value
		);
		return (string) preg_replace_callback(
			'/[\x80-\xFF]/',
			static function ( $m ) {
				return '%' . strtoupper( bin2hex( $m[0] ) );
			},
			$value
		);
	}

	/**
	 * Pattern match with * and $.
	 *
	 * @param string $pattern Pattern.
	 * @param string $path    Path.
	 * @return bool
	 */
	public static function matches( $pattern, $path ) {
		$anchored = '$' === substr( $pattern, -1 );
		$pattern  = $anchored ? substr( $pattern, 0, -1 ) : $pattern;
		$regex    = '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . ( $anchored ? '$' : '' ) . '#';
		return (bool) preg_match( $regex, $path );
	}
}
