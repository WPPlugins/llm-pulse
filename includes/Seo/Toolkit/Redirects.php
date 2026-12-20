<?php
/**
 * Redirects and 404 monitor.
 *
 * Redirects: exact paths (indexed lookup), prefixes ("/old-blog/*" keeps the
 * rest of the path) and patterns (regular expressions with $1 references).
 * 410 Gone and 451 answer without a target. When the permalink of a published
 * page changes, a 301 from the old address is added automatically.
 *
 * 404 monitor: one row per missing path with hit counts, the last referring
 * host and whether AI crawlers asked for it. No IP addresses are stored.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

use LLMPulse\Install\Installer;
use LLMPulse\Tracking\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Redirects feature.
 */
final class Redirects {

	const CODES        = array( 301, 302, 307, 308, 410, 451 );
	const TYPES        = array( 'exact', 'prefix', 'regex' );
	const RULES_CACHE  = 'llmpulse_redirect_rules';
	const MAX_404_ROWS = 5000;

	/**
	 * Whether this request was answered by a rule (410/451 are not "missing").
	 *
	 * @var bool
	 */
	private static $handled = false;

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'log_404' ), 99 );
		add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );
	}

	/**
	 * Normalizes a source path: leading slash, no host, no trailing slash
	 * (except the root), query kept.
	 *
	 * @param string $source    Path or URL.
	 * @param bool   $keep_case Keep the case of the path (for the parts a rule copies into its target).
	 * @return string
	 */
	public static function normalize( $source, $keep_case = false ) {
		$source = trim( (string) $source );
		if ( preg_match( '#^https?://#i', $source ) ) {
			$parts  = wp_parse_url( $source );
			$source = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		}
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( $home && 0 === strpos( $source, $home . '/' ) ) {
			$source = substr( $source, strlen( $home ) );
		}
		$source = '/' . ltrim( $source, '/' );
		$parts  = explode( '?', $source, 2 );
		$path   = '/' === $parts[0] ? '/' : rtrim( $parts[0], '/' );
		$path   = rawurldecode( $path );
		$path   = $keep_case ? $path : strtolower( $path );
		return $path . ( isset( $parts[1] ) && '' !== $parts[1] ? '?' . $parts[1] : '' );
	}

	/**
	 * Sanitizes a redirect source or target typed by a person or read from a
	 * CSV line: valid UTF-8, no markup, no control characters. Not
	 * sanitize_text_field(), which deletes percent-encoded octets
	 * ("/caf%C3%A9/" became "/caf/") and would break regex patterns.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function clean_text( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', wp_strip_all_tags( wp_check_invalid_utf8( (string) $value ) ) ) );
	}

	/**
	 * The request path relative to the home URL.
	 *
	 * @param bool $keep_case Keep the case of the path.
	 * @return string
	 */
	public static function request_path( $keep_case = false ) {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		return self::normalize( substr( (string) $uri, 0, 2000 ), $keep_case );
	}

	/**
	 * Finds the redirect for a path.
	 *
	 * @param string $path     Normalized path (with optional query).
	 * @param string $original The same path with its case kept: prefix and pattern
	 *                         rules copy from it, so "/Docs/API" keeps its capitals.
	 * @return array|null Row plus resolved target.
	 */
	public static function find( $path, $original = '' ) {
		global $wpdb;
		$table = Installer::tables()['redirects'];
		$bare  = explode( '?', $path, 2 )[0];
		$orig  = '' !== $original && strlen( $original ) === strlen( $path ) && strtolower( $original ) === strtolower( $path ) ? $original : $path;
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE match_type = 'exact' AND source IN (%s, %s) ORDER BY CHAR_LENGTH(source) DESC LIMIT 1", $table, $path, $bare ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- hot path uses the index.
		if ( $row ) {
			$row['resolved'] = $row['target'];
			return $row;
		}
		foreach ( self::pattern_rules() as $rule ) {
			if ( 'prefix' === $rule['match_type'] ) {
				$prefix = rtrim( str_replace( '*', '', $rule['source'] ), '/' );
				if ( $bare === $prefix || 0 === strpos( $bare, $prefix . '/' ) ) {
					$rest             = substr( explode( '?', $orig, 2 )[0], strlen( $prefix ) );
					$rule['resolved'] = false !== strpos( $rule['target'], '*' ) ? str_replace( '*', ltrim( $rest, '/' ), $rule['target'] ) : $rule['target'];
					return $rule;
				}
			} elseif ( 'regex' === $rule['match_type'] ) {
				$regex = '#' . str_replace( '#', '\#', $rule['source'] ) . '#i';
				if ( self::valid_regex( $rule['source'] ) && preg_match( $regex, $orig, $m ) ) {
					$rule['resolved'] = preg_replace_callback(
						'/\$(\d)/',
						static function ( $r ) use ( $m ) {
							return isset( $m[ (int) $r[1] ] ) ? $m[ (int) $r[1] ] : '';
						},
						$rule['target']
					);
					return $rule;
				}
			}
		}
		return null;
	}

	/**
	 * Whether a pattern compiles.
	 *
	 * @param string $pattern Pattern.
	 * @return bool
	 */
	public static function valid_regex( $pattern ) {
		return '' !== $pattern && false !== @preg_match( '#' . str_replace( '#', '\#', $pattern ) . '#i', '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- testing a user pattern.
	}

	/**
	 * Prefix and pattern rules (cached; usually few).
	 *
	 * @return array[]
	 */
	public static function pattern_rules() {
		$rules = get_transient( self::RULES_CACHE );
		if ( ! is_array( $rules ) ) {
			global $wpdb;
			$table = Installer::tables()['redirects'];
			$rules = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE match_type IN ('prefix','regex') ORDER BY CHAR_LENGTH(source) DESC LIMIT 500", $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in transient below.
			set_transient( self::RULES_CACHE, $rules, DAY_IN_SECONDS );
		}
		return $rules;
	}

	/**
	 * Redirects the request when a rule matches.
	 */
	public static function maybe_redirect() {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_preview() ) {
			return;
		}
		$path = self::request_path();
		$rule = self::find( $path, self::request_path( true ) );
		if ( ! $rule ) {
			return;
		}
		if ( isset( $rule['origin'] ) && 'slug' === $rule['origin'] && ! is_404() ) {
			// Rules added when an author renamed a post only answer addresses that are
			// gone (like WordPress's old-slug redirect): they never take over a live page.
			return;
		}
		self::hit( (int) $rule['id'] );
		self::$handled = true;
		$code          = (int) $rule['code'];
		if ( in_array( $code, array( 410, 451 ), true ) ) {
			status_header( $code );
			nocache_headers();
			global $wp_query;
			$wp_query->set_404();
			// WordPress would otherwise answer the 404 with a 301 to a guessed or old-slug URL.
			remove_action( 'template_redirect', 'redirect_canonical' );
			remove_action( 'template_redirect', 'wp_old_slug_redirect' );
			return; // The theme's 404 template renders with the 410/451 status.
		}
		$target = (string) $rule['resolved'];
		if ( '' === $target ) {
			return;
		}
		if ( 'prefix' === $rule['match_type'] && false !== strpos( (string) $rule['target'], '*' ) && false === strpos( $target, '?' ) && '/' !== substr( $target, -1 ) ) {
			// Keep the trailing slash of the request ("/old/post/" -> "/new/post/"), saving a second redirect.
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw.
			if ( '/' === substr( $uri, -1 ) ) {
				$target .= '/';
			}
		}
		if ( 0 === strpos( $target, '/' ) ) {
			$target = home_url( $target );
		}
		if ( self::normalize( $target ) === $path && self::is_own( $target ) ) {
			return; // Never loop.
		}
		// wp_redirect() sends "X-Redirect-By: LLM Pulse" itself.
		wp_redirect( esc_url_raw( $target ), $code, 'LLM Pulse' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- redirects to external targets are the purpose of this feature; targets are set by administrators.
		exit;
	}

	/**
	 * Whether a URL is on this site.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_own( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return ! $host || strtolower( (string) $host ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Counts a hit.
	 *
	 * @param int $id Rule id.
	 */
	private static function hit( $id ) {
		global $wpdb;
		$table = Installer::tables()['redirects'];
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_hit = %s WHERE id = %d', $table, current_time( 'mysql', true ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table write.
	}

	/**
	 * Records a missing page.
	 */
	public static function log_404() {
		if ( self::$handled || ! is_404() || empty( Toolkit::options()['log_404'] ) ) {
			return;
		}
		$path = self::request_path();
		if ( preg_match( '#\.(css|js|map|png|jpe?g|gif|webp|svg|ico|woff2?)$#i', explode( '?', $path, 2 )[0] ) && ! apply_filters( 'llmpulse_log_asset_404', false ) ) {
			return;
		}
		$ua       = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$bot      = Bots::match_crawler( $ua );
		$bot_slug = $bot ? (string) $bot['slug'] : '';
		$ref      = isset( $_SERVER['HTTP_REFERER'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), PHP_URL_HOST ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw.
		self::record_404( $path, $bot_slug, $ref );
	}

	/**
	 * Upserts a 404 row.
	 *
	 * @param string $path Path.
	 * @param string $bot  AI bot slug or ''.
	 * @param string $ref  Referrer host.
	 */
	public static function record_404( $path, $bot = '', $ref = '' ) {
		global $wpdb;
		$table = Installer::tables()['not_found'];
		$now   = current_time( 'mysql', true );
		$path  = substr( $path, 0, 500 );
		// A flood of random URLs must not grow the table between daily prunes:
		// past the cap only paths already recorded are counted.
		$rows = get_transient( 'llmpulse_404_rows' );
		if ( false === $rows ) {
			$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in transient below.
			set_transient( 'llmpulse_404_rows', $rows, 5 * MINUTE_IN_SECONDS );
		}
		if ( (int) $rows >= 2 * self::MAX_404_ROWS ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, bot_hits = bot_hits + %d, last_seen = %s WHERE path_hash = %s', $table, $bot ? 1 : 0, $now, sha1( $path ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table write.
			return;
		}
		$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table upsert.
			$wpdb->prepare(
				"INSERT INTO %i (path_hash, path, hits, bot_hits, last_bot, referrer_host, first_seen, last_seen) VALUES (%s, %s, 1, %d, %s, %s, %s, %s)
				ON DUPLICATE KEY UPDATE hits = hits + 1, bot_hits = bot_hits + VALUES(bot_hits), last_bot = IF(VALUES(last_bot) = '', last_bot, VALUES(last_bot)), referrer_host = IF(VALUES(referrer_host) = '', referrer_host, VALUES(referrer_host)), last_seen = VALUES(last_seen)",
				$table,
				sha1( $path ),
				$path,
				$bot ? 1 : 0,
				substr( $bot, 0, 40 ),
				substr( strtolower( $ref ), 0, 120 ),
				$now,
				$now
			)
		);
		if ( 1 === (int) $affected ) {
			// A new row (an update reports 2): keep the cached count honest so the cap holds.
			set_transient( 'llmpulse_404_rows', (int) $rows + 1, 5 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Adds a 301 when the permalink of a published post changes.
	 *
	 * @param int      $id     Post.
	 * @param \WP_Post $after  After.
	 * @param \WP_Post $before Before.
	 */
	public static function on_post_updated( $id, $after, $before ) {
		if ( empty( Toolkit::options()['redirect_slugs'] ) || 'publish' !== $before->post_status || wp_is_post_revision( $id ) ) {
			return;
		}
		$type = get_post_type_object( $after->post_type );
		if ( ! $type || ! $type->public || 'attachment' === $after->post_type ) {
			return;
		}
		$old = get_permalink( $before );
		$new = 'publish' === $after->post_status ? get_permalink( $after ) : '';
		if ( 'trash' === $after->post_status ) {
			$old = str_replace( '__trashed', '', (string) $old );
		}
		if ( ! $old || ! $new || self::normalize( $old ) === self::normalize( $new ) ) {
			return;
		}
		// A redirect from the new address (an older rename) would loop. Only rules
		// added by renames are removed or replaced: an administrator's rule stays.
		self::delete_by_source( self::normalize( $new ), 'slug' );
		global $wpdb;
		$table = Installer::tables()['redirects'];
		$owner = $wpdb->get_var( $wpdb->prepare( "SELECT origin FROM %i WHERE source = %s AND match_type = 'exact' LIMIT 1", $table, self::normalize( $old ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table lookup.
		if ( null !== $owner && 'slug' !== $owner ) {
			return;
		}
		// Targets starting with "/" are relative to the home URL (also in a subdirectory).
		$home   = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$target = wp_make_link_relative( $new );
		if ( '' !== $home && 0 === strpos( $target, $home . '/' ) ) {
			$target = substr( $target, strlen( $home ) );
		}
		$from = wp_make_link_relative( $old );
		if ( '' !== $home && 0 === strpos( $from, $home . '/' ) ) {
			$from = substr( $from, strlen( $home ) );
		}
		// Earlier renames now point here too, so visitors never go through a chain.
		$wpdb->update( $table, array( 'target' => $target ), array( 'target' => $from, 'origin' => 'slug', 'match_type' => 'exact' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		self::save(
			array(
				'source'     => $old,
				'target'     => $target,
				'code'       => 301,
				'match_type' => 'exact',
				'origin'     => 'slug',
				/* translators: %d: post ID. */
				'note'       => sprintf( __( 'Permalink of post #%d changed', 'llm-pulse' ), $id ),
			)
		);
	}

	/**
	 * Validates and stores a redirect (updates the rule with the same source).
	 *
	 * @param array $r source, target, code, match_type, origin, note, id.
	 * @return int|\WP_Error Rule id.
	 */
	public static function save( array $r ) {
		global $wpdb;
		$table = Installer::tables()['redirects'];
		$type  = isset( $r['match_type'] ) && in_array( $r['match_type'], self::TYPES, true ) ? $r['match_type'] : 'exact';
		$code  = isset( $r['code'] ) && in_array( (int) $r['code'], self::CODES, true ) ? (int) $r['code'] : 301;
		$src   = self::clean_text( isset( $r['source'] ) ? $r['source'] : '' );
		$src   = 'regex' === $type ? $src : self::normalize( $src );
		$dest  = self::clean_text( isset( $r['target'] ) ? $r['target'] : '' );
		if ( '' === $src || ( 'regex' === $type && ! self::valid_regex( $src ) ) ) {
			return new \WP_Error( 'llmpulse_redirect_source', __( 'The source is empty or not a valid pattern.', 'llm-pulse' ) );
		}
		if ( ( 'exact' === $type && '/' === $src ) || ( 'prefix' === $type && '' === trim( str_replace( '*', '', $src ), '/' ) ) ) {
			return new \WP_Error( 'llmpulse_redirect_home', __( 'The home page cannot be redirected here.', 'llm-pulse' ) );
		}
		if ( ! in_array( $code, array( 410, 451 ), true ) ) {
			if ( '' === $dest ) {
				return new \WP_Error( 'llmpulse_redirect_target', __( 'A redirect needs a target.', 'llm-pulse' ) );
			}
			$dest = 0 === strpos( $dest, '/' ) ? '/' . ltrim( $dest, '/' ) : esc_url_raw( $dest, array( 'http', 'https' ) );
			if ( '' === $dest ) {
				return new \WP_Error( 'llmpulse_redirect_target', __( 'The target must be a path starting with / or an http(s) URL.', 'llm-pulse' ) );
			}
			if ( 'exact' === $type && self::is_own( $dest ) && self::normalize( $dest ) === $src ) {
				return new \WP_Error( 'llmpulse_redirect_loop', __( 'The source and the target are the same page.', 'llm-pulse' ) );
			}
			if ( 'prefix' === $type && self::is_own( $dest ) ) {
				// "/x" -> "/x/y" would match its own target again and loop.
				$prefix = rtrim( str_replace( '*', '', $src ), '/' );
				$to     = explode( '?', self::normalize( str_replace( '*', '', $dest ) ), 2 )[0];
				if ( $to === $prefix || 0 === strpos( $to, $prefix . '/' ) ) {
					return new \WP_Error( 'llmpulse_redirect_loop', __( 'The source and the target are the same page.', 'llm-pulse' ) );
				}
			}
		} else {
			$dest = '';
		}
		$data = array(
			'source'     => substr( $src, 0, 255 ),
			'match_type' => $type,
			'target'     => substr( $dest, 0, 500 ),
			'code'       => $code,
			'origin'     => isset( $r['origin'] ) ? sanitize_key( $r['origin'] ) : 'manual',
			'note'       => isset( $r['note'] ) ? substr( sanitize_text_field( $r['note'] ), 0, 190 ) : '',
		);
		$id = ! empty( $r['id'] ) ? (int) $r['id'] : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source = %s AND match_type = %s LIMIT 1', $table, $data['source'], $type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table lookup.
		if ( $id ) {
			$wpdb->update( $table, $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		} else {
			$data['created_at'] = current_time( 'mysql', true );
			$wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			$id = (int) $wpdb->insert_id;
		}
		if ( 'exact' !== $type ) {
			delete_transient( self::RULES_CACHE );
		}
		// The page is no longer missing.
		$wpdb->delete( Installer::tables()['not_found'], array( 'path_hash' => sha1( $data['source'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		return $id;
	}

	/**
	 * Deletes rules.
	 *
	 * @param int[] $ids Ids.
	 * @return int Deleted.
	 */
	public static function delete( array $ids ) {
		global $wpdb;
		$table = Installer::tables()['redirects'];
		$n     = 0;
		foreach ( array_filter( array_map( 'absint', $ids ) ) as $id ) {
			$n += (int) $wpdb->delete( $table, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		}
		delete_transient( self::RULES_CACHE );
		return $n;
	}

	/**
	 * Deletes an exact rule by source.
	 *
	 * @param string $source Normalized source.
	 * @param string $origin Only rules of this origin ('' for any).
	 */
	public static function delete_by_source( $source, $origin = '' ) {
		global $wpdb;
		$where = array( 'source' => $source, 'match_type' => 'exact' );
		if ( '' !== $origin ) {
			$where['origin'] = $origin;
		}
		$wpdb->delete( Installer::tables()['redirects'], $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
	}

	/**
	 * Lists rules.
	 *
	 * @param int    $page   Page.
	 * @param int    $per    Per page.
	 * @param string $search Search.
	 * @return array { rows, total }
	 */
	public static function rules( $page = 1, $per = 25, $search = '' ) {
		global $wpdb;
		$table  = Installer::tables()['redirects'];
		$offset = ( max( 1, $page ) - 1 ) * $per;
		if ( '' !== $search ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE (source LIKE %s OR target LIKE %s) ORDER BY id DESC LIMIT %d OFFSET %d', $table, $like, $like, $per, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin table listing.
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE (source LIKE %s OR target LIKE %s)', $table, $like, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin table count.
		} else {
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $table, $per, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin table listing.
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin table count.
		}
		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * Lists missing pages, most requested first.
	 *
	 * @param int  $page     Page.
	 * @param int  $per      Per page.
	 * @param bool $bots_only Only those AI crawlers asked for.
	 * @return array { rows, total }
	 */
	public static function not_found( $page = 1, $per = 25, $bots_only = false ) {
		global $wpdb;
		$table  = Installer::tables()['not_found'];
		$offset = ( max( 1, $page ) - 1 ) * $per;
		if ( $bots_only ) {
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE bot_hits > 0 ORDER BY hits DESC, last_seen DESC LIMIT %d OFFSET %d', $table, $per, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin table listing.
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE bot_hits > 0', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin table count.
		} else {
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY hits DESC, last_seen DESC LIMIT %d OFFSET %d', $table, $per, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin table listing.
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin table count.
		}
		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * Deletes 404 rows (all when $ids is empty).
	 *
	 * @param int[] $ids Ids.
	 */
	public static function clear_404( array $ids = array() ) {
		global $wpdb;
		$table = Installer::tables()['not_found'];
		if ( ! $ids ) {
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table clear.
			return;
		}
		foreach ( array_filter( array_map( 'absint', $ids ) ) as $id ) {
			$wpdb->delete( $table, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		}
	}

	/**
	 * A 404 row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get_404( $id ) {
		global $wpdb;
		$table = Installer::tables()['not_found'];
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table lookup.
	}

	/**
	 * Keeps the 404 table small (daily cron).
	 */
	public static function prune() {
		global $wpdb;
		$table = Installer::tables()['not_found'];
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s', $table, gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table prune.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table count.
		if ( $count > self::MAX_404_ROWS ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i ORDER BY hits ASC, last_seen ASC LIMIT %d', $table, $count - self::MAX_404_ROWS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table prune.
		}
	}

	/**
	 * Exports rules as CSV lines.
	 *
	 * @return string
	 */
	public static function export_csv() {
		global $wpdb;
		$table = Installer::tables()['redirects'];
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT source, target, code, match_type FROM %i ORDER BY id', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table export.
		$out   = "source,target,code,match_type\n";
		foreach ( $rows as $r ) {
			$out .= implode(
				',',
				array_map(
					static function ( $v ) {
						$v = (string) $v;
						if ( preg_match( '/^[=+\-@\t\r]/', $v ) ) {
							$v = "'" . $v; // CSV formula injection guard.
						}
						return '"' . str_replace( '"', '""', $v ) . '"';
					},
					$r
				)
			) . "\n";
		}
		return $out;
	}

	/**
	 * Imports rules from CSV text (source,target[,code[,match_type]]).
	 *
	 * @param string $csv CSV.
	 * @return array { added, errors }
	 */
	public static function import_csv( $csv ) {
		$added  = 0;
		$errors = 0;
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $csv ) as $i => $line ) {
			$cols = str_getcsv( $line, ',', '"', '' ); // RFC 4180, like export_csv(): quotes doubled, no backslash escapes.
			if ( ! $cols || '' === trim( (string) $cols[0] ) || ( 0 === $i && 'source' === strtolower( trim( $cols[0] ) ) ) ) {
				continue;
			}
			$result = self::save(
				array(
					'source'     => ltrim( $cols[0], "'" ),
					'target'     => isset( $cols[1] ) ? ltrim( $cols[1], "'" ) : '',
					'code'       => isset( $cols[2] ) ? (int) $cols[2] : 301,
					'match_type' => isset( $cols[3] ) ? trim( $cols[3] ) : 'exact',
					'origin'     => 'import',
				)
			);
			is_wp_error( $result ) ? ++$errors : ++$added;
		}
		return array(
			'added'  => $added,
			'errors' => $errors,
		);
	}
}
