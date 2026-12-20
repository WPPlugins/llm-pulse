<?php
/**
 * Serves /llms.txt and /llms-full.txt from WordPress: the files of an LLM
 * Pulse llms.txt report (synced daily, editable in WordPress and written back
 * to LLM Pulse), or files generated locally from the site's content.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * llms.txt endpoint and storage.
 */
final class LlmsTxt {

	const OPTION    = 'llmpulse_llms_txt';
	const QUERY_VAR = 'llmpulse_llms';

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'parse_request', array( __CLASS__, 'parse_request' ) );
		add_filter( 'redirect_canonical', array( __CLASS__, 'no_trailing_slash' ), 10, 2 );
	}

	/**
	 * Rewrite rules for both files.
	 */
	public static function add_rewrite_rules() {
		add_rewrite_rule( '^llms\.txt$', 'index.php?' . self::QUERY_VAR . '=main', 'top' );
		add_rewrite_rule( '^llms-full\.txt$', 'index.php?' . self::QUERY_VAR . '=full', 'top' );
	}

	/**
	 * Registers the query var.
	 *
	 * @param array $vars Vars.
	 * @return array
	 */
	public static function query_vars( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Keeps WordPress from redirecting /llms.txt to /llms.txt/.
	 *
	 * @param string $redirect  Redirect URL.
	 * @param string $requested Requested URL.
	 * @return string|false
	 */
	public static function no_trailing_slash( $redirect, $requested ) {
		if ( preg_match( '#/llms(-full)?\.txt$#', (string) wp_parse_url( $requested, PHP_URL_PATH ) ) ) {
			return false;
		}
		return $redirect;
	}

	/**
	 * Answers the request for a file, also without pretty permalinks.
	 *
	 * @param \WP $wp WordPress request.
	 */
	public static function parse_request( $wp ) {
		$which = isset( $wp->query_vars[ self::QUERY_VAR ] ) ? $wp->query_vars[ self::QUERY_VAR ] : '';
		if ( ! $which ) {
			$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw.
			$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
			if ( $home . '/llms.txt' === $path ) {
				$which = 'main';
			} elseif ( $home . '/llms-full.txt' === $path ) {
				$which = 'full';
			}
		}
		if ( ! in_array( $which, array( 'main', 'full' ), true ) ) {
			return;
		}
		if ( '' !== \LLMPulse\Seo\Toolkit\Compat::llms_txt_owner() ) {
			return; // Another SEO plugin serves llms.txt: never answer twice.
		}
		$body = 'off' === Settings::get( 'llms_txt_mode', 'off' ) ? '' : self::content( $which );
		if ( '' === trim( $body ) ) {
			if ( ! empty( $wp->query_vars[ self::QUERY_VAR ] ) ) {
				// Our rewrite rule matched: answer 404, not the front page as "llms.txt".
				$wp->query_vars = array( 'error' => '404' );
			}
			return;
		}
		/**
		 * Filters the llms.txt body before it is served.
		 *
		 * @param string $body  File body.
		 * @param string $which main|full.
		 */
		$body = apply_filters( 'llmpulse_llms_txt', $body, $which );
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: public, max-age=3600' );
		header( 'X-LLMPulse-Source: ' . self::source() );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text file (text/plain + nosniff).
		exit;
	}

	/**
	 * Stored state.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Where the served files come from: llmpulse|local|custom|none.
	 *
	 * @return string
	 */
	public static function source() {
		$state = self::state();
		return isset( $state['source'] ) ? $state['source'] : 'none';
	}

	/**
	 * Body of a file for the current mode.
	 *
	 * @param string $which main|full.
	 * @return string
	 */
	public static function content( $which ) {
		$state = self::state();
		$key   = 'full' === $which ? 'full' : 'main';
		if ( ! empty( $state[ $key ] ) ) {
			return (string) $state[ $key ];
		}
		if ( 'local' === Settings::get( 'llms_txt_mode' ) ) {
			$local = self::generate_local();
			return $local[ $key ];
		}
		return '';
	}

	/**
	 * Saves file bodies.
	 *
	 * @param array $data main, full, source, report_id, content_version.
	 */
	public static function store( array $data ) {
		$old   = self::state();
		$state = array_merge( $old, $data, array( 'updated_at' => time() ) );
		update_option( self::OPTION, $state, false );
		$changed = ( isset( $old['main'] ) ? $old['main'] : '' ) !== ( isset( $state['main'] ) ? $state['main'] : '' );
		if ( $changed ) {
			/**
			 * Fires when the served llms.txt changed.
			 *
			 * @param array $state New state.
			 */
			do_action( 'llmpulse_llms_txt_changed', $state );
		}
	}

	/**
	 * Pulls the files of the chosen (or latest) LLM Pulse llms.txt report.
	 *
	 * @param int $report_id Report id (0 = configured, else latest completed).
	 * @return bool Whether files were stored.
	 */
	public static function sync( $report_id = 0 ) {
		if ( 'llmpulse' !== Settings::get( 'llms_txt_mode' ) && ! $report_id ) {
			return false;
		}
		if ( ! Settings::is_connected() ) {
			return false;
		}
		try {
			$report_id = (int) ( $report_id ? $report_id : Settings::get( 'llms_txt_report_id', 0 ) );
			if ( ! $report_id ) {
				$list = Api::fresh(
					'/technical_geo_reports',
					array(
						'report_type' => 'llms_txt',
						'per_page'    => 20,
					)
				);
				foreach ( isset( $list['data'] ) ? $list['data'] : array() as $row ) {
					if ( 'completed' === $row['status'] && ! empty( $row['result_available'] ) ) {
						$report_id = (int) $row['id'];
						break;
					}
				}
			}
			if ( ! $report_id ) {
				return false;
			}
			$report = Api::fresh(
				'/technical_geo_reports/' . $report_id,
				array( 'report_type' => 'llms_txt' )
			);
			$data   = isset( $report['result_data'] ) && is_array( $report['result_data'] ) ? $report['result_data'] : array();
			if ( empty( $data['llms_txt_content'] ) ) {
				return false;
			}
			self::store(
				array(
					'main'            => (string) $data['llms_txt_content'],
					'full'            => isset( $data['llms_full_txt_content'] ) ? (string) $data['llms_full_txt_content'] : '',
					'source'          => 'llmpulse',
					'report_id'       => $report_id,
					'content_version' => isset( $data['content_version'] ) ? (string) $data['content_version'] : '',
					'edited'          => ! empty( $data['manually_edited_at'] ),
					'app_url'         => isset( $report['app_url'] ) ? $report['app_url'] : '',
					'synced_at'       => time(),
				)
			);
			Settings::update( array( 'llms_txt_report_id' => $report_id ) );
			return true;
		} catch ( ApiError $e ) {
			return false;
		}
	}

	/**
	 * Builds llms.txt files from the site's own content.
	 *
	 * @return array { main, full }
	 */
	public static function generate_local() {
		$name    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$tagline = wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES );
		$main    = '# ' . $name . "\n\n";
		$full    = $main;
		if ( $tagline ) {
			$main .= '> ' . $tagline . "\n\n";
			$full .= '> ' . $tagline . "\n\n";
		}
		$sections = array(
			'page' => __( 'Pages', 'llm-pulse' ),
			'post' => __( 'Articles', 'llm-pulse' ),
		);
		if ( post_type_exists( 'product' ) ) {
			$sections['product'] = __( 'Products', 'llm-pulse' );
		}
		foreach ( $sections as $type => $label ) {
			$posts = get_posts(
				array(
					'post_type'   => $type,
					'post_status' => 'publish',
					'numberposts' => (int) apply_filters( 'llmpulse_llms_txt_local_limit', 50, $type ),
					'orderby'     => 'page' === $type ? 'menu_order date' : 'date',
					'has_password' => false,
				)
			);
			if ( ! $posts ) {
				continue;
			}
			$main .= '## ' . $label . "\n\n";
			foreach ( $posts as $post ) {
				// Plain text: WordPress hands titles and excerpts over HTML-encoded ("It&#8217;s").
				$title   = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$excerpt = html_entity_decode( wp_strip_all_tags( get_the_excerpt( $post ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$main   .= '- [' . $title . '](' . get_permalink( $post ) . ')' . ( $excerpt ? ': ' . preg_replace( '/\s+/', ' ', wp_trim_words( $excerpt, 30, '…' ) ) : '' ) . "\n";
				$full   .= '## ' . $title . "\n\n" . 'URL: ' . get_permalink( $post ) . "\n\n" . trim( preg_replace( "/\n{3,}/", "\n\n", html_entity_decode( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) . "\n\n";
			}
			$main .= "\n";
		}
		return array(
			'main' => rtrim( $main ) . "\n",
			'full' => rtrim( $full ) . "\n",
		);
	}

	/**
	 * Public URLs of the files.
	 *
	 * @return array
	 */
	public static function urls() {
		return array(
			'main' => home_url( '/llms.txt' ),
			'full' => home_url( '/llms-full.txt' ),
		);
	}

	/**
	 * Whether a physical llms.txt file shadows the dynamic one.
	 *
	 * @return bool
	 */
	public static function physical_file_exists() {
		return file_exists( trailingslashit( ABSPATH ) . 'llms.txt' );
	}
}
