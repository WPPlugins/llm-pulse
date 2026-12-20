<?php
/**
 * llmpulse/v1 REST routes used by the admin JS, the block editor sidebar and
 * the front-end beacon. Every route checks a plugin capability (except the
 * public beacon and webhook receiver); the API key never reaches the browser.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Rest;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Content\Importer;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Errors;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Markdown;
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller.
 */
final class Routes {

	const NS = 'llmpulse/v1';

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Registers routes.
	 */
	public static function routes() {
		$view  = array( __CLASS__, 'can_view' );
		$write = array( __CLASS__, 'can_write' );
		$routes = array(
			array( 'status/task/(?P<id>[\w-]+)', 'GET', 'task_status', $view ),
			array( 'status/report/(?P<type>[a-z_]+)/(?P<id>\d+)', 'GET', 'report_status', $view ),
			array( 'status/recommendation/(?P<id>\d+)', 'GET', 'recommendation_status', $view ),
			array( 'status/audit-run/(?P<audit>[\w-]+)/(?P<seq>\d+)', 'GET', 'audit_run_status', $view ),
			array( 'status/generation/(?P<id>[\w-]+)', 'GET', 'generation_status', $view ),
			array( 'status/reputation/(?P<id>[\w-]+)', 'GET', 'reputation_status', $view ),
			array( 'post/(?P<id>\d+)/insights', 'GET', 'post_insights', array( __CLASS__, 'can_edit_post' ) ),
			array( 'post/(?P<id>\d+)/optimize', 'POST', 'post_optimize', array( __CLASS__, 'can_write_post' ) ),
			array( 'post/(?P<id>\d+)/technical-report', 'POST', 'post_report', array( __CLASS__, 'can_write_post' ) ),
			array( 'post/(?P<id>\d+)/track-url', 'POST', 'post_track_url', array( __CLASS__, 'can_write_post' ) ),
			array( 'prompts', 'GET', 'prompts', $view ),
			array( 'tasks', 'POST', 'task_create', $write ),
			array( 'tasks/(?P<id>[\w-]+)', 'GET', 'task_get', $view ),
			array( 'tasks/(?P<id>[\w-]+)/import', 'POST', 'task_import', $write ),
			array( 'annotations', 'POST', 'annotation_create', $write ),
			array( 'support/ask', 'POST', 'support_ask', $view ),
			array( 'summary', 'GET', 'summary', $view ),
		);
		foreach ( $routes as $r ) {
			register_rest_route(
				self::NS,
				'/' . $r[0],
				array(
					'methods'             => $r[1],
					'callback'            => array( __CLASS__, $r[2] ),
					'permission_callback' => $r[3],
				)
			);
		}
		register_rest_route(
			self::NS,
			'/track/referral',
			array(
				'methods'             => 'POST',
				'callback'            => array( '\LLMPulse\Tracking\ReferralTracker', 'record' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'referrer'   => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'esc_url_raw',
					),
					'utm_source' => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'landing'    => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'esc_url_raw',
					),
					'post_id'    => array(
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Permission: view reports.
	 *
	 * @return bool
	 */
	public static function can_view() {
		return Capabilities::can_view();
	}

	/**
	 * Permission: write through LLM Pulse.
	 *
	 * @return bool
	 */
	public static function can_write() {
		return Capabilities::can_write();
	}

	/**
	 * Permission: edit this post and view reports.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function can_edit_post( \WP_REST_Request $request ) {
		return current_user_can( 'edit_post', (int) $request['id'] ) && ( Capabilities::can_view() || Capabilities::can_write() );
	}

	/**
	 * Permission: edit this post and write.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function can_write_post( \WP_REST_Request $request ) {
		return current_user_can( 'edit_post', (int) $request['id'] ) && Capabilities::can_write();
	}

	/**
	 * Wraps a callback: ApiError => JSON error with translated copy.
	 *
	 * @param callable $fn Callback.
	 * @return \WP_REST_Response
	 */
	private static function run( callable $fn ) {
		if ( ! Settings::is_connected() ) {
			$e = new ApiError( 'ERR_NOT_CONFIGURED' );
			return new \WP_REST_Response( array( 'error' => Errors::for_json( $e ) ), 409 );
		}
		try {
			$data = call_user_func( $fn );
			if ( is_array( $data ) && ! empty( $data['done'] ) ) {
				// A status poller saw async work finish: the page it reloads must not read stale cached lists.
				Api::bump();
			}
			return $data instanceof \WP_REST_Response ? $data : new \WP_REST_Response( $data, 200 );
		} catch ( ApiError $e ) {
			$status = $e->status >= 400 && $e->status < 600 ? $e->status : 502;
			return new \WP_REST_Response(
				array(
					'code'    => $e->error_code,
					'message' => Errors::describe( $e )['message'],
					'error'   => Errors::for_json( $e ),
				),
				$status
			);
		}
	}

	/**
	 * GEO Writer task status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function task_status( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				$task   = Api::fresh( '/intelligence_tasks/' . rawurlencode( (string) $request['id'] ) );
				$status = isset( $task['status'] ) ? $task['status'] : 'pending';
				return array(
					'status'       => $status,
					// Only pending and processing are a generation in flight; "blocked" is its final failure.
					'done'         => ! in_array( $status, array( 'pending', 'processing' ), true ),
					'status_label' => I18n::status( $status ),
				);
			}
		);
	}

	/**
	 * Technical GEO report status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function report_status( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				$report = Api::fresh( '/technical_geo_reports/' . (int) $request['id'], array( 'report_type' => sanitize_key( $request['type'] ) ) );
				$status = isset( $report['status'] ) ? $report['status'] : 'pending';
				$done   = in_array( $status, \LLMPulse\Admin\Pages\TechnicalGeo::FINAL_STATUSES, true );
				if ( $done ) {
					// The Technical GEO page stops polling this report (it only marks the newest report of each type itself).
					set_transient( 'llmpulse_tech_done_' . (int) $request['id'], 1, HOUR_IN_SECONDS );
				}
				return array(
					'status'       => $status,
					'done'         => $done,
					'status_label' => I18n::status( $status ),
				);
			}
		);
	}

	/**
	 * Recommendation run status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function recommendation_status( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				$run    = Api::fresh( '/recommendations/' . (int) $request['id'], array( 'resolve_source_refs' => 'false' ) );
				$status = isset( $run['status'] ) ? $run['status'] : 'pending';
				return array(
					'status'       => $status,
					'done'         => in_array( $status, array( 'completed', 'failed' ), true ),
					'status_label' => I18n::status( $status ),
				);
			}
		);
	}

	/**
	 * GEO audit run status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function audit_run_status( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				$run    = Api::fresh( '/geo_audits/' . rawurlencode( (string) $request['audit'] ) . '/runs/' . (int) $request['seq'] );
				$status = isset( $run['status'] ) ? $run['status'] : 'queued';
				return array(
					'status'       => $status,
					'done'         => in_array( $status, array( 'completed', 'failed', 'unreachable' ), true ),
					'status_label' => I18n::status( $status ),
				);
			}
		);
	}

	/**
	 * Prompt generation status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function generation_status( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				$gen    = Api::fresh( '/prompt_generations/' . rawurlencode( (string) $request['id'] ) );
				$status = isset( $gen['status'] ) ? $gen['status'] : 'pending';
				$key    = 'llmpulse_generation_' . get_current_user_id();
				if ( in_array( $status, array( 'completed', 'failed' ), true ) && (string) get_transient( $key ) === (string) $request['id'] ) {
					// Finished: the Suggestions tab must not show the poller (and reload) again.
					delete_transient( $key );
				}
				return array(
					'status'       => $status,
					'done'         => in_array( $status, array( 'completed', 'failed' ), true ),
					'status_label' => I18n::status( $status ),
				);
			}
		);
	}

	/**
	 * Reputation report status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function reputation_status( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				// The report's scores page: its state is under "report".
				$report = Api::fresh( '/reputation/reports/' . rawurlencode( (string) $request['id'] ), array( 'per_page' => 1 ) );
				$status = isset( $report['report']['status'] ) ? $report['report']['status'] : 'pending';
				return array(
					'status'       => $status,
					'done'         => in_array( $status, array( 'completed', 'failed' ), true ),
					'status_label' => I18n::status( $status ),
				);
			}
		);
	}

	/**
	 * Everything the editor sidebar shows for a post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function post_insights( \WP_REST_Request $request ) {
		$post_id = (int) $request['id'];
		return self::run(
			static function () use ( $post_id ) {
				return \LLMPulse\Content\PostInsights::get( $post_id );
			}
		);
	}

	/**
	 * Creates a GEO Writer content update for a post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function post_optimize( \WP_REST_Request $request ) {
		$post_id = (int) $request['id'];
		return self::run(
			static function () use ( $post_id, $request ) {
				$post = get_post( $post_id );
				$body = array(
					'project_id'           => Api::pid(),
					'task_type'            => 'update',
					'existing_content'     => wp_strip_all_tags( (string) apply_filters( 'the_content', $post->post_content ) ),
					'output_language_code' => I18n::post_language( $post_id ),
				);
				if ( 'publish' === $post->post_status ) {
					$body['existing_content_url'] = get_permalink( $post );
				}
				$prompt = absint( $request->get_param( 'prompt_id' ) );
				if ( $prompt ) {
					$body['prompt_id'] = $prompt;
				} else {
					$body['custom_topic'] = wp_strip_all_tags( get_the_title( $post ) );
				}
				$instructions = sanitize_textarea_field( (string) $request->get_param( 'instructions' ) );
				if ( $instructions ) {
					$body['user_instructions'] = $instructions;
				}
				$task = Api::post( '/intelligence_tasks', $body );
				update_post_meta( $post_id, '_llmpulse_pending_task', \LLMPulse\Api\Api::task_ref( $task ) );
				return $task;
			}
		);
	}

	/**
	 * Runs the technical GEO bundle on a post URL.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function post_report( \WP_REST_Request $request ) {
		$post_id = (int) $request['id'];
		return self::run(
			static function () use ( $post_id ) {
				$result = Api::post(
					'/technical_geo_reports',
					array(
						'project_id'           => Api::pid(),
						'url'                  => get_permalink( $post_id ),
						'output_language_code' => I18n::post_language( $post_id ),
					)
				);
				update_post_meta( $post_id, '_llmpulse_report_batch', isset( $result['batch_id'] ) ? $result['batch_id'] : '' );
				update_post_meta( $post_id, '_llmpulse_report_ids', isset( $result['report_ids'] ) ? $result['report_ids'] : array() );
				return $result;
			}
		);
	}

	/**
	 * Adds the post URL to a URL list (Citations > Lists).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function post_track_url( \WP_REST_Request $request ) {
		$post_id = (int) $request['id'];
		return self::run(
			static function () use ( $post_id, $request ) {
				return \LLMPulse\Admin\PostsColumns::add_to_url_list( array( $post_id ), absint( $request->get_param( 'list_id' ) ) );
			}
		);
	}

	/**
	 * Prompts for pickers.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function prompts( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				$data   = Api::get( '/metrics/prompt_summary', array( 'range' => 90, 'per_page' => 100, 'sort' => 'responses' ) );
				$search = strtolower( sanitize_text_field( (string) $request->get_param( 'search' ) ) );
				$out    = array();
				foreach ( isset( $data['data'] ) ? $data['data'] : array() as $row ) {
					if ( $search && false === strpos( strtolower( $row['prompt_text'] ), $search ) ) {
						continue;
					}
					$out[] = array(
						'id'           => (int) $row['prompt_id'],
						'text'         => $row['prompt_text'],
						'mention_rate' => $row['mention_rate'],
					);
				}
				return $out;
			}
		);
	}

	/**
	 * Creates a GEO Writer task.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function task_create( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				$type  = sanitize_key( (string) $request->get_param( 'task_type' ) );
				$types = array_keys( I18n::task_types() );
				if ( ! in_array( $type, $types, true ) || 'product_listing' === $type ) {
					$type = 'create';
				}
				$body = array(
					'project_id' => Api::pid(),
					'task_type'  => $type,
				);
				$prompt = absint( $request->get_param( 'prompt_id' ) );
				if ( $prompt ) {
					$body['prompt_id'] = $prompt;
				}
				foreach ( array( 'custom_topic', 'user_instructions' ) as $field ) {
					$value = sanitize_textarea_field( (string) $request->get_param( $field ) );
					if ( $value ) {
						$body[ $field ] = $value;
					}
				}
				$lang = sanitize_key( (string) $request->get_param( 'output_language_code' ) );
				if ( $lang ) {
					$body['output_language_code'] = $lang;
				}
				return Api::post( '/intelligence_tasks', $body );
			}
		);
	}

	/**
	 * A task with its result rendered as HTML and as blocks.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function task_get( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				$task = Api::fresh( '/intelligence_tasks/' . rawurlencode( (string) $request['id'] ) );
				if ( ! empty( $task['result_data'] ) ) {
					$task['blocks'] = Importer::blocks( $task );
					$task['html']   = wp_kses_post( $task['blocks'] );
				}
				return $task;
			}
		);
	}

	/**
	 * Imports a task as a WordPress draft.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function task_import( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				if ( ! current_user_can( 'edit_posts' ) ) {
					return new \WP_REST_Response( array( 'code' => 'forbidden' ), 403 );
				}
				$type   = sanitize_key( (string) $request->get_param( 'post_type' ) );
				$object = $type ? get_post_type_object( $type ) : null;
				if ( ! $object || ! $object->show_ui || ! current_user_can( $object->cap->create_posts ) ) {
					// Only content types the user may create themselves (never templates, styles, coupons...).
					$type = 'post';
				}
				$task = Api::fresh( '/intelligence_tasks/' . rawurlencode( (string) $request['id'] ) );
				$id   = Importer::create_draft( $task, $type );
				if ( is_wp_error( $id ) ) {
					return new \WP_REST_Response( array( 'code' => $id->get_error_code(), 'message' => $id->get_error_message() ), 500 );
				}
				return array(
					'post_id'  => $id,
					'edit_url' => get_edit_post_link( $id, 'raw' ),
				);
			}
		);
	}

	/**
	 * Creates an annotation.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function annotation_create( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
				if ( '' === $title ) {
					return new \WP_REST_Response( array( 'code' => 'invalid_title' ), 400 );
				}
				$body = array(
					'project_id'      => Api::pid(),
					'title'           => $title,
					'annotation_date' => gmdate( 'Y-m-d' ),
				);
				$desc = sanitize_textarea_field( (string) $request->get_param( 'description' ) );
				if ( $desc ) {
					$body['description'] = $desc;
				}
				return Api::post( '/annotations', $body );
			}
		);
	}

	/**
	 * Asks LLM Pulse support (MCP ask_support).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function support_ask( \WP_REST_Request $request ) {
		return self::run(
			static function () use ( $request ) {
				$question = sanitize_textarea_field( (string) $request->get_param( 'question' ) );
				if ( '' === $question ) {
					return new \WP_REST_Response( array( 'code' => 'empty' ), 400 );
				}
				$answer = Api::client()->tool(
					'ask_support',
					array( 'question' => $question )
				);
				// { answer, support_question_id, note }: the answer is Markdown, with its links inline.
				$text = isset( $answer['answer'] ) && is_string( $answer['answer'] ) ? $answer['answer'] : '';
				return array(
					'html' => Markdown::to_html( $text ),
				);
			}
		);
	}

	/**
	 * KPI summary for widgets.
	 *
	 * @return \WP_REST_Response
	 */
	public static function summary() {
		return self::run(
			static function () {
				$s = Api::get(
					'/metrics/summary',
					array(
						'metrics'     => 'visibility,ai_visibility_score,mentions,citations',
						'range'       => 30,
						'granularity' => \LLMPulse\Support\Metrics::granularity_for( 30 ),
						'brand_kind'  => 'non_brand',
					)
				);
				$out = array();
				foreach ( array( 'visibility', 'ai_visibility_score', 'mentions', 'citations' ) as $m ) {
					$out[ $m ] = array(
						'label' => I18n::metric( $m ),
						'value' => \LLMPulse\Support\Metrics::total( $s, $m ),
						'text'  => Format::metric( $m, \LLMPulse\Support\Metrics::total( $s, $m ) ),
					);
				}
				return $out;
			}
		);
	}
}
