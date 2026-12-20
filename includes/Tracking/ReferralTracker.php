<?php
/**
 * Visits that arrive from AI assistants (ChatGPT, Perplexity, Gemini, Claude...).
 * A tiny beacon runs in the browser so it also works behind page caches; only
 * the AI source, the landing page and the date are stored. WooCommerce orders
 * placed after an AI visit are attributed to that assistant.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Tracking;

use LLMPulse\Install\Installer;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * AI referral tracking and attribution.
 */
final class ReferralTracker {

	const COOKIE = 'llmpulse_ai_src';

	/**
	 * Hooks.
	 */
	public static function register() {
		if ( ! Settings::get( 'referral_tracking', false ) ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'beacon' ) );
	}

	/**
	 * Prints the beacon (only fires when the referrer or utm_source is an AI assistant).
	 */
	public static function beacon() {
		if ( is_admin() || is_preview() || is_customize_preview() ) {
			return;
		}
		$hosts = array();
		$slugs = array();
		foreach ( Bots::referrers() as $host => $info ) {
			$hosts[] = $host;
			$slugs[] = $info[0];
		}
		$config = array(
			'endpoint' => esc_url_raw( rest_url( 'llmpulse/v1/track/referral' ) ),
			'hosts'    => array_values( array_unique( $hosts ) ),
			'sources'  => array_values( array_unique( $slugs ) ),
			'postId'   => is_singular() ? (int) get_queried_object_id() : 0,
			'cookie'   => self::COOKIE,
			'days'     => (int) apply_filters( 'llmpulse_attribution_days', 30 ),
		);
		wp_register_script( 'llmpulse-beacon', '', array(), LLMPULSE_VERSION, array( 'in_footer' => true ) );
		wp_enqueue_script( 'llmpulse-beacon' );
		wp_add_inline_script( 'llmpulse-beacon', 'window.llmpulseBeacon=' . wp_json_encode( $config ) . ';' . self::beacon_js() );
	}

	/**
	 * Beacon source (no dependencies, ~1 KB).
	 *
	 * @return string
	 */
	private static function beacon_js() {
		return '(function(c){try{var r=document.referrer||"",u=new URLSearchParams(location.search).get("utm_source")||"",h="";'
			. 'try{h=r?new URL(r).hostname.replace(/^www\\./,""):""}catch(e){}'
			. 'var hit=c.hosts.some(function(k){return h===k||h.slice(-k.length-1)==="."+k})||c.hosts.indexOf(u.toLowerCase())>-1||c.sources.indexOf(u.toLowerCase())>-1;'
			. 'if(!hit||h===location.hostname)return;'
			. 'try{document.dispatchEvent(new CustomEvent("llmpulse:ai_referral",{detail:{host:h,source:(u||h).toLowerCase()}}))}catch(e){}'
			. 'var d={referrer:r,utm_source:u,landing:location.pathname+location.search,post_id:c.postId};'
			. 'var b=JSON.stringify(d);if(navigator.sendBeacon){navigator.sendBeacon(c.endpoint,new Blob([b],{type:"application/json"}))}else{fetch(c.endpoint,{method:"POST",headers:{"Content-Type":"application/json"},body:b,keepalive:true})}'
			. '}catch(e){}})(window.llmpulseBeacon);';
	}

	/**
	 * Records one AI referral (REST callback, public, validated).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function record( \WP_REST_Request $request ) {
		if ( ! Settings::get( 'referral_tracking', false ) ) {
			return new \WP_REST_Response( array( 'recorded' => false ), 200 );
		}
		$referrer = esc_url_raw( (string) $request->get_param( 'referrer' ) );
		$utm      = sanitize_text_field( (string) $request->get_param( 'utm_source' ) );
		$match    = Bots::match_referrer( $referrer, $utm );
		if ( ! $match ) {
			return new \WP_REST_Response( array( 'recorded' => false ), 200 );
		}
		// Cheap flood guard: at most 300 referrals a minute site-wide.
		$bucket = 'llmpulse_ref_rate_' . gmdate( 'YmdHi' );
		$count  = (int) get_transient( $bucket );
		if ( $count >= (int) apply_filters( 'llmpulse_referral_rate_limit', 300 ) ) {
			return new \WP_REST_Response( array( 'recorded' => false ), 429 );
		}
		set_transient( $bucket, $count + 1, 2 * MINUTE_IN_SECONDS );

		$landing = substr( esc_url_raw( (string) $request->get_param( 'landing' ) ), 0, 500 );
		$post_id = absint( $request->get_param( 'post_id' ) );
		if ( $post_id && 'publish' !== get_post_status( $post_id ) ) {
			$post_id = 0;
		}
		if ( ! $post_id && '' !== $landing ) {
			$post_id = \LLMPulse\Support\Url::to_post_id( home_url( (string) wp_parse_url( $landing, PHP_URL_PATH ) ) );
		}
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table write.
		$wpdb->insert(
			$t['referrals'],
			array(
				'visit_at'      => gmdate( 'Y-m-d H:i:s' ),
				'source'        => $match['source'],
				'referrer_host' => substr( $match['host'], 0, 120 ),
				'landing'       => $landing,
				'post_id'       => $post_id,
			),
			array( '%s', '%s', '%s', '%s', '%d' )
		);
		$response = new \WP_REST_Response(
			array(
				'recorded' => true,
				'source'   => $match['source'],
			),
			201
		);
		// First-party attribution cookie for WooCommerce orders (source only).
		if ( class_exists( 'WooCommerce' ) && apply_filters( 'llmpulse_attribution_cookie', true ) && ! headers_sent() ) {
			$days = (int) apply_filters( 'llmpulse_attribution_days', 30 );
			setcookie( self::COOKIE, $match['source'] . '|' . time(), time() + $days * DAY_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
		}
		return $response;
	}

	/**
	 * AI source attributed to the current visitor (cookie), if any.
	 *
	 * @return string
	 */
	public static function current_source() {
		if ( empty( $_COOKIE[ self::COOKIE ] ) || ! Settings::get( 'referral_tracking', false ) ) {
			return '';
		}
		$parts = explode( '|', sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) );
		return sanitize_key( $parts[0] );
	}

	/**
	 * Aggregates for the Traffic page.
	 *
	 * @param int $days Window.
	 * @return array
	 */
	public static function stats( $days = 30 ) {
		global $wpdb;
		$t     = Installer::tables();
		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table reads.
		$by_source = $wpdb->get_results( $wpdb->prepare( 'SELECT source, COUNT(*) AS visits, MAX(visit_at) AS last_seen FROM %i WHERE visit_at >= %s GROUP BY source ORDER BY visits DESC', $t['referrals'], $since ), ARRAY_A );
		$by_day    = $wpdb->get_results( $wpdb->prepare( 'SELECT DATE(visit_at) AS day, source, COUNT(*) AS visits FROM %i WHERE visit_at >= %s GROUP BY DATE(visit_at), source ORDER BY day', $t['referrals'], $since ), ARRAY_A );
		$landing   = $wpdb->get_results( $wpdb->prepare( 'SELECT landing, post_id, COUNT(*) AS visits, COUNT(DISTINCT source) AS sources FROM %i WHERE visit_at >= %s GROUP BY landing, post_id ORDER BY visits DESC LIMIT 25', $t['referrals'], $since ), ARRAY_A );
		// phpcs:enable
		$total = 0;
		foreach ( $by_source as $row ) {
			$total += (int) $row['visits'];
		}
		return array(
			'total'     => $total,
			'by_source' => $by_source,
			'by_day'    => $by_day,
			'landing'   => $landing,
		);
	}

	/**
	 * AI referrals that landed on one post.
	 *
	 * @param int $post_id Post.
	 * @param int $days    Window.
	 * @return array
	 */
	public static function for_post( $post_id, $days = 30 ) {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table read.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT source, COUNT(*) AS visits FROM %i WHERE post_id = %d AND visit_at >= %s GROUP BY source ORDER BY visits DESC', $t['referrals'], (int) $post_id, gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS ) ), ARRAY_A );
	}
}
