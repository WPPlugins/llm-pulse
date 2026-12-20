<?php
/**
 * IndexNow: notifies participating search engines (Bing, which powers ChatGPT
 * search and Copilot, Yandex, Naver, Seznam) when a page is published, updated
 * or deleted. URLs are queued and sent in one batch, at most every minute.
 * Off when Rank Math Instant Indexing, AIOSEO or the IndexNow plugin do it.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

defined( 'ABSPATH' ) || exit;

/**
 * IndexNow feature.
 */
final class IndexNow {

	const QUEUE    = 'llmpulse_indexnow_queue';
	const HOOK     = 'llmpulse_indexnow_flush';
	const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'on_update' ), 10, 3 );
		add_action( self::HOOK, array( __CLASS__, 'flush' ) );
	}

	/**
	 * The site's key (created on first use).
	 *
	 * @return string
	 */
	public static function key() {
		$o = Toolkit::options();
		if ( preg_match( '/^[a-f0-9]{32}$/', (string) $o['indexnow_key'] ) ) {
			return (string) $o['indexnow_key'];
		}
		$key = bin2hex( random_bytes( 16 ) );
		Toolkit::save( array( 'indexnow_key' => $key ) );
		return $key;
	}

	/**
	 * Serves /<key>.txt (the ownership proof IndexNow fetches).
	 *
	 * @param \WP $wp Request.
	 */
	public static function serve_key( $wp ) {
		unset( $wp );
		if ( ! Toolkit::wanted( 'indexnow' ) ) {
			return;
		}
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw.
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$key  = self::key();
		if ( $home . '/' . $key . '.txt' !== $path ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		echo esc_html( $key );
		exit;
	}

	/**
	 * Queues on publish, unpublish and trash.
	 *
	 * @param string   $new  New status.
	 * @param string   $old  Old status.
	 * @param \WP_Post $post Post.
	 */
	public static function on_status( $new, $old, $post ) {
		if ( ( 'publish' === $new || 'publish' === $old ) && $new !== $old && self::eligible( $post ) ) {
			self::queue( 'publish' === $new ? get_permalink( $post ) : self::published_url( $post ) );
		}
	}

	/**
	 * The address a post had while published: once it is a draft or in the trash,
	 * get_permalink() gives "?p=123" or a "__trashed" slug instead of the URL that went away.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function published_url( $post ) {
		$was              = clone $post;
		$was->post_status = 'publish';
		$was->post_name   = preg_replace( '/__trashed$/', '', (string) $was->post_name );
		return (string) get_permalink( $was );
	}

	/**
	 * Queues on update of a published post.
	 *
	 * @param int      $id     Post id.
	 * @param \WP_Post $after  After.
	 * @param \WP_Post $before Before.
	 */
	public static function on_update( $id, $after, $before ) {
		unset( $id );
		if ( 'publish' === $after->post_status && 'publish' === $before->post_status && self::eligible( $after ) && ( $after->post_content !== $before->post_content || $after->post_title !== $before->post_title || $after->post_name !== $before->post_name ) ) {
			self::queue( get_permalink( $after ) );
			if ( $after->post_name !== $before->post_name ) {
				self::queue( get_permalink( $before ) ); // The old address now redirects.
			}
		}
	}

	/**
	 * Whether a post is worth notifying.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function eligible( $post ) {
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );
		return $type && $type->public && ! PostFields::noindex( $post->ID );
	}

	/**
	 * Adds a URL to the queue and schedules a flush.
	 *
	 * @param string $url URL.
	 */
	public static function queue( $url ) {
		if ( ! $url ) {
			return;
		}
		$queue   = get_option( self::QUEUE, array() );
		$queue   = is_array( $queue ) ? $queue : array();
		$queue[] = $url;
		update_option( self::QUEUE, array_values( array_unique( $queue ) ), false );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Sends the queued URLs.
	 *
	 * @return array Result.
	 */
	public static function flush() {
		$queue = get_option( self::QUEUE, array() );
		if ( ! is_array( $queue ) || ! $queue ) {
			return array( 'sent' => 0 );
		}
		delete_option( self::QUEUE );
		$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$key      = self::key();
		$endpoint = (string) apply_filters( 'llmpulse_indexnow_endpoint', self::ENDPOINT );
		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'    => wp_json_encode(
					array(
						'host'        => $host,
						'key'         => $key,
						'keyLocation' => home_url( '/' . $key . '.txt' ),
						'urlList'     => array_slice( array_values( $queue ), 0, 10000 ),
					)
				),
			)
		);
		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$o      = Toolkit::options();
		$log    = is_array( $o['indexnow_log'] ) ? $o['indexnow_log'] : array();
		array_unshift(
			$log,
			array(
				'time'   => time(),
				'count'  => count( $queue ),
				'status' => $status,
				'urls'   => array_slice( $queue, 0, 5 ),
			)
		);
		Toolkit::save( array( 'indexnow_log' => array_slice( $log, 0, 20 ) ) );
		return array(
			'sent'   => count( $queue ),
			'status' => $status,
		);
	}
}
