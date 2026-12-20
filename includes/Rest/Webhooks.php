<?php
/**
 * LLM Pulse webhooks: subscriptions created from WordPress and the signed
 * receiver at wp-json/llmpulse/v1/webhook.
 *
 * Security: every delivery must carry X-LLMPulse-Signature = sha256 HMAC of
 * the raw body with the secret of one of this site's subscriptions (stored
 * encrypted); deliveries are deduplicated by X-LLMPulse-Delivery and by their
 * signed body (replays with a new delivery id are dropped); bodies are
 * size-capped; events of another project are ignored.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Rest;

use LLMPulse\Api\Api;
use LLMPulse\Install\Installer;
use LLMPulse\Support\Crypto;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Webhook subscriptions and receiver.
 */
final class Webhooks {

	const OPTION   = 'llmpulse_webhooks';
	const MAX_BODY = 1048576;

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Receiver route.
	 */
	public static function routes() {
		register_rest_route(
			Routes::NS,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'receive' ),
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);
	}

	/**
	 * The URL LLM Pulse posts to.
	 *
	 * @return string
	 */
	public static function target_url() {
		return (string) apply_filters( 'llmpulse_webhook_target_url', rest_url( Routes::NS . '/webhook' ) );
	}

	/**
	 * Local subscriptions: id => [event, secret (sealed), created_at].
	 *
	 * @return array
	 */
	public static function local() {
		$subs = get_option( self::OPTION, array() );
		return is_array( $subs ) ? $subs : array();
	}

	/**
	 * Subscribes this site to an event.
	 *
	 * @param string $event Event type.
	 * @return array Subscription.
	 */
	public static function subscribe( $event ) {
		$sub  = Api::post(
			'/webhooks',
			array(
				'project_id'  => Api::pid(),
				'event_type'  => $event,
				'target_url'  => self::target_url(),
			)
		);
		$subs = self::local();
		if ( ! empty( $sub['id'] ) ) {
			$existing = isset( $subs[ $sub['id'] ] ) ? $subs[ $sub['id'] ] : array();
			$secret   = ! empty( $sub['secret'] ) ? Crypto::encrypt( (string) $sub['secret'] ) : ( isset( $existing['secret'] ) ? $existing['secret'] : '' );
			$subs[ (int) $sub['id'] ] = array(
				'event'      => $event,
				'secret'     => $secret,
				'created_at' => time(),
			);
			update_option( self::OPTION, $subs, false );
		}
		return $sub;
	}

	/**
	 * Deletes a subscription in LLM Pulse and locally.
	 *
	 * @param int $id Subscription id.
	 */
	public static function unsubscribe( $id ) {
		try {
			Api::delete( '/webhooks/' . (int) $id );
		} catch ( \LLMPulse\Api\ApiError $e ) {
			// Already gone in LLM Pulse: only the local copy is left to forget.
			if ( 'ERR_NOT_FOUND' !== $e->error_code ) {
				throw $e;
			}
		}
		$subs = self::local();
		unset( $subs[ (int) $id ] );
		update_option( self::OPTION, $subs, false );
	}

	/**
	 * Forgets local subscriptions (disconnect).
	 */
	public static function forget_local() {
		delete_option( self::OPTION );
	}

	/**
	 * Deletes this site's subscriptions in LLM Pulse, best effort (disconnect):
	 * once the secrets are forgotten every delivery would be refused, while the
	 * settings would still show the events as active after reconnecting.
	 */
	public static function unsubscribe_all() {
		foreach ( array_keys( self::local() ) as $id ) {
			try {
				self::unsubscribe( (int) $id );
			} catch ( \LLMPulse\Api\ApiError $e ) {
				return; // API unreachable or credentials refused: do not wait on every subscription.
			}
		}
	}

	/**
	 * Receives one delivery.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function receive( \WP_REST_Request $request ) {
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > self::MAX_BODY ) {
			return new \WP_REST_Response( array( 'error' => 'too_large' ), 413 );
		}
		$signature = (string) $request->get_header( 'x_llmpulse_signature' );
		if ( ! self::verify( $raw, $signature ) ) {
			return new \WP_REST_Response( array( 'error' => 'invalid_signature' ), 401 );
		}
		$payload = json_decode( $raw, true );
		if ( ! is_array( $payload ) || empty( $payload['event'] ) ) {
			return new \WP_REST_Response( array( 'error' => 'invalid_payload' ), 400 );
		}
		$event = sanitize_text_field( (string) $payload['event'] );
		if ( ! array_key_exists( $event, I18n::webhook_events() ) ) {
			return new \WP_REST_Response( array( 'ignored' => 'unknown_event' ), 200 );
		}
		if ( ! empty( $payload['project_id'] ) && (int) $payload['project_id'] !== Settings::project_id() ) {
			return new \WP_REST_Response( array( 'ignored' => 'other_project' ), 200 );
		}
		$delivery = substr( sanitize_text_field( (string) $request->get_header( 'x_llmpulse_delivery' ) ), 0, 80 );
		if ( '' === $delivery ) {
			$delivery = 'sha-' . substr( hash( 'sha256', $raw ), 0, 40 );
		}
		$stored = self::store( $event, $delivery, $payload );
		if ( ! $stored ) {
			return new \WP_REST_Response( array( 'duplicate' => true ), 200 );
		}
		self::handle( $event, $payload, $stored );
		return new \WP_REST_Response( array( 'received' => true ), 200 );
	}

	/**
	 * Permission: only deliveries signed with a secret of this site get in.
	 * LLM Pulse calls this route as a server, so there is no WordPress user or
	 * nonce; the HMAC of the body proves the sender instead.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function authorize( \WP_REST_Request $request ) {
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > self::MAX_BODY ) {
			return new \WP_Error( 'llmpulse_too_large', 'too_large', array( 'status' => 413 ) );
		}
		if ( ! self::verify( $raw, (string) $request->get_header( 'x_llmpulse_signature' ) ) ) {
			return new \WP_Error( 'llmpulse_invalid_signature', 'invalid_signature', array( 'status' => 401 ) );
		}
		return true;
	}

	/**
	 * Checks the HMAC against every stored secret.
	 *
	 * @param string $raw       Raw body.
	 * @param string $signature Header value (sha256=<hex>).
	 * @return bool
	 */
	public static function verify( $raw, $signature ) {
		if ( 0 !== strpos( $signature, 'sha256=' ) ) {
			return false;
		}
		$given = strtolower( substr( $signature, 7 ) );
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $given ) ) {
			return false;
		}
		foreach ( self::local() as $sub ) {
			$secret = isset( $sub['secret'] ) ? Crypto::decrypt( $sub['secret'] ) : null;
			if ( $secret && hash_equals( hash_hmac( 'sha256', $raw, $secret ), $given ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stores the event; returns its row id, or 0 for a duplicate delivery.
	 *
	 * @param string $event    Event.
	 * @param string $delivery Delivery id.
	 * @param array  $payload  Payload.
	 * @return int
	 */
	public static function store( $event, $delivery, array $payload ) {
		global $wpdb;
		$t = Installer::tables();
		// The delivery header is not signed, so a captured delivery replayed with a
		// new header is caught by its (signed) body: the same body within 30 days.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table lookup.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE delivery_id = %s OR ( event_type = %s AND received_at >= %s AND SHA1( payload ) = %s ) LIMIT 1', $t['events'], $delivery, $event, gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ), sha1( (string) wp_json_encode( $payload ) ) ) );
		if ( $exists ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table write.
		$ok = $wpdb->insert(
			$t['events'],
			array(
				'received_at' => gmdate( 'Y-m-d H:i:s' ),
				'event_type'  => $event,
				'delivery_id' => $delivery,
				'project_id'  => isset( $payload['project_id'] ) ? (int) $payload['project_id'] : 0,
				'summary'     => substr( self::summary( $event, isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array() ), 0, 255 ),
				'payload'     => wp_json_encode( $payload ),
				'is_read'     => 0,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%d' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * One-line summary of an event (plain text).
	 *
	 * @param string $event Event.
	 * @param array  $data  Event data.
	 * @return string
	 */
	public static function summary( $event, array $data ) {
		$prompt = isset( $data['prompt_text'] ) ? wp_strip_all_tags( (string) $data['prompt_text'] ) : '';
		$model  = isset( $data['model'] ) ? I18n::model( (string) $data['model'] ) : '';
		switch ( $event ) {
			case 'mention.created':
				/* translators: 1: AI model, 2: prompt. */
				return sprintf( __( '%1$s mentioned your brand for "%2$s"', 'llm-pulse' ), $model, $prompt );
			case 'competitor_mention.created':
				/* translators: 1: AI model, 2: competitor, 3: prompt. */
				return sprintf( __( '%1$s mentioned %2$s for "%3$s"', 'llm-pulse' ), $model, ! empty( $data['competitor']['name'] ) && is_string( $data['competitor']['name'] ) ? wp_strip_all_tags( $data['competitor']['name'] ) : __( 'a competitor', 'llm-pulse' ), $prompt );
			case 'citation.created':
				/* translators: 1: AI model, 2: URL. */
				return sprintf( __( '%1$s cited %2$s', 'llm-pulse' ), $model, isset( $data['url'] ) ? esc_url_raw( (string) $data['url'] ) : __( 'your site', 'llm-pulse' ) );
			case 'prompt_execution.completed':
				/* translators: 1: AI model, 2: prompt. */
				return sprintf( __( '%1$s answered "%2$s"', 'llm-pulse' ), $model, $prompt );
			case 'sentiment.negative_detected':
				/* translators: 1: AI model, 2: prompt. */
				return sprintf( __( 'Negative sentiment in %1$s for "%2$s"', 'llm-pulse' ), $model, $prompt );
			case 'recommendation.completed':
				return __( 'New recommendations are ready', 'llm-pulse' );
			case 'intelligence_task.completed':
				/* translators: %s: task title. */
				return sprintf( __( 'GEO Writer finished "%s"', 'llm-pulse' ), isset( $data['title'] ) ? wp_strip_all_tags( (string) $data['title'] ) : '' );
			case 'intelligence_task.updated':
				/* translators: %s: task title. */
				return sprintf( __( 'GEO Writer task "%s" was edited', 'llm-pulse' ), isset( $data['title'] ) ? wp_strip_all_tags( (string) $data['title'] ) : '' );
			case 'geo_audit_run.completed':
				/* translators: 1: target, 2: score. */
				return sprintf( __( 'GEO audit of %1$s finished (score %2$s)', 'llm-pulse' ), isset( $data['target'] ) ? wp_strip_all_tags( (string) $data['target'] ) : '', isset( $data['score'] ) ? (string) $data['score'] : '–' );
			case 'geo_audit_alert.triggered':
				/* translators: %s: target. */
				return sprintf( __( 'GEO audit alert on %s', 'llm-pulse' ), isset( $data['target'] ) ? wp_strip_all_tags( (string) $data['target'] ) : '' );
			case 'tracking_run.completed':
				/* translators: 1: answers, 2: period start, 3: period end. */
				return sprintf( _n( 'Tracking run finished: %1$s answer (%2$s to %3$s)', 'Tracking run finished: %1$s answers (%2$s to %3$s)', isset( $data['succeeded_count'] ) ? (int) $data['succeeded_count'] : 0, 'llm-pulse' ), isset( $data['succeeded_count'] ) ? number_format_i18n( (int) $data['succeeded_count'] ) : '0', isset( $data['period_start'] ) ? $data['period_start'] : '', isset( $data['period_end'] ) ? $data['period_end'] : '' );
		}
		return $event;
	}

	/**
	 * Reacts to an event.
	 *
	 * @param string $event   Event.
	 * @param array  $payload Payload.
	 * @param int    $row_id  Stored row.
	 */
	public static function handle( $event, array $payload, $row_id ) {
		$data = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		switch ( $event ) {
			case 'tracking_run.completed':
				Api::bump();
				\LLMPulse\Cron\Scheduler::queue_citation_sync();
				break;
			case 'intelligence_task.completed':
				if ( Settings::get( 'auto_import_tasks' ) && isset( $data['task_type'] ) && 'create' === $data['task_type'] && ! empty( $data['id'] ) ) {
					try {
						$task = Api::fresh( '/intelligence_tasks/' . rawurlencode( \LLMPulse\Api\Api::task_ref( $data ) ) );
						if ( ! self::already_imported( $task ) ) {
							\LLMPulse\Content\Importer::create_draft( $task, 'post', self::default_author() );
						}
					} catch ( \LLMPulse\Api\ApiError $e ) {
						unset( $e );
					}
				}
				break;
			case 'geo_audit_alert.triggered':
				\LLMPulse\Notifications\Alerts::remember_geo_alert( $data );
				break;
			case 'recommendation.completed':
				Api::bump();
				break;
		}
		\LLMPulse\Notifications\Alerts::email_for_event( $event, self::summary( $event, $data ) );
		/**
		 * Fires for every verified LLM Pulse webhook delivery.
		 *
		 * @param string $event   Event type.
		 * @param array  $payload Payload.
		 * @param int    $row_id  Activity row id.
		 */
		do_action( 'llmpulse_webhook', $event, $payload, $row_id );
		do_action( 'llmpulse_webhook_' . str_replace( '.', '_', $event ), $payload, $row_id );
	}

	/**
	 * Whether a task was already imported as a post.
	 *
	 * @param array $task Task.
	 * @return bool
	 */
	private static function already_imported( array $task ) {
		$id    = \LLMPulse\Api\Api::task_ref( $task );
		$posts = get_posts(
			array(
				'post_type'   => 'any',
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- rare lookup.
					array(
						'key'     => '_llmpulse_task_id',
						'value'   => array_values( array_unique( array_filter( array( $id, isset( $task['public_id'] ) ? (string) $task['public_id'] : '' ) ) ) ), // Drafts imported by public id before 1.0.
						'compare' => 'IN',
					),
				),
			)
		);
		return ! empty( $posts );
	}

	/**
	 * Author for automatic imports: the first administrator.
	 *
	 * @return int
	 */
	private static function default_author() {
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		return $admins ? (int) $admins[0] : 0;
	}

	/**
	 * Unread activity count (cached for the request).
	 *
	 * @return int
	 */
	public static function unread_count() {
		static $count = null;
		if ( null !== $count ) {
			return $count;
		}
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table read.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_read = 0', $t['events'] ) );
		return $count;
	}

	/**
	 * Recent events.
	 *
	 * @param int    $limit Limit.
	 * @param int    $offset Offset.
	 * @param string $type  Event filter.
	 * @return array
	 */
	public static function events( $limit = 50, $offset = 0, $type = '' ) {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table read.
		if ( $type ) {
			return $wpdb->get_results( $wpdb->prepare( 'SELECT id, received_at, event_type, summary, payload, is_read FROM %i WHERE event_type = %s ORDER BY id DESC LIMIT %d OFFSET %d', $t['events'], $type, $limit, $offset ), ARRAY_A );
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT id, received_at, event_type, summary, payload, is_read FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $t['events'], $limit, $offset ), ARRAY_A );
		// phpcs:enable
	}

	/**
	 * Total events.
	 *
	 * @param string $type Event filter.
	 * @return int
	 */
	public static function count( $type = '' ) {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table read.
		if ( $type ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_type = %s', $t['events'], $type ) );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t['events'] ) );
		// phpcs:enable
	}

	/**
	 * Marks everything read.
	 */
	public static function mark_all_read() {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table write.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_read = 1 WHERE is_read = 0', $t['events'] ) );
	}
}
