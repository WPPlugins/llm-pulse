<?php
/**
 * Activity: verified webhook deliveries from LLM Pulse.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Notices;
use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Rest\Webhooks;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;

defined( 'ABSPATH' ) || exit;

/**
 * Activity page.
 */
final class Activity extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'activity';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Activity', 'llm-pulse' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		return array(
			'activity_read' => array( Capabilities::VIEW, array( __CLASS__, 'mark_read' ) ),
			'dismiss_alert' => array( Capabilities::MANAGE, array( __CLASS__, 'dismiss_alert' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		$type   = array_key_exists( $this->arg( 'event' ), I18n::webhook_events() ) ? $this->arg( 'event' ) : '';
		$page   = $this->paged();
		$events = Webhooks::events( 50, ( $page - 1 ) * 50, $type );
		$total  = Webhooks::count( $type );
		$subs   = Webhooks::local();
		$this->section(
			__( 'What happened in LLM Pulse', 'llm-pulse' ),
			static function () use ( $events, $type, $subs, $page, $total ) {
				if ( ! $subs ) {
					echo '<div class="llmpulse-error llmpulse-error--info"><p>' . esc_html__( 'This site does not receive LLM Pulse events yet. Choose events in Settings > Notifications.', 'llm-pulse' ) . ' <a href="' . esc_url( View::page_url( 'settings', array( 'tab' => 'notifications' ) ) ) . '">' . esc_html__( 'Notifications', 'llm-pulse' ) . '</a></p></div>';
				}
				echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-activity" />';
				View::render_select( 'event', array_merge( array( '' => __( 'All events', 'llm-pulse' ) ), I18n::webhook_events() ), $type );
				echo ' <button class="button">' . esc_html__( 'Filter', 'llm-pulse' ) . '</button></form>';
				View::render_action_form( 'activity_read', array(), __( 'Mark all as read', 'llm-pulse' ), array( 'inline' => true ) );
				View::table(
					array(
						'when'    => array( 'label' => __( 'When', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( Format::ago( strtotime( $r['received_at'] . ' UTC' ) ) ); } ),
						'event'   => array( 'label' => __( 'Event', 'llm-pulse' ), 'render' => static function ( $r ) { return View::badge( $r['event_type'], $r['is_read'] ? 'neutral' : 'brand' ); } ),
						'summary' => array(
							'label'  => __( 'Details', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$payload = json_decode( (string) $r['payload'], true );
								$data    = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
								$link    = '';
								$answer  = ! empty( $data['prompt_execution_id'] ) ? (int) $data['prompt_execution_id'] : ( 'prompt_execution.completed' === $r['event_type'] && ! empty( $data['id'] ) ? (int) $data['id'] : 0 );
								if ( $answer ) {
									$link = ' <a href="' . esc_url( View::page_url( 'answers', array( 'answer' => $answer ) ) ) . '">' . esc_html__( 'Answer', 'llm-pulse' ) . '</a>';
								} elseif ( 0 === strpos( $r['event_type'], 'intelligence_task' ) && ! empty( $data['id'] ) ) {
									$link = ' <a href="' . esc_url( View::page_url( 'geo-writer', array( 'task' => \LLMPulse\Api\Api::task_ref( $data ) ) ) ) . '">' . esc_html__( 'Task', 'llm-pulse' ) . '</a>';
								} elseif ( 0 === strpos( $r['event_type'], 'geo_audit' ) && ! empty( $data['audit_id'] ) ) {
									$link = ' <a href="' . esc_url( View::page_url( 'geo-audits', array( 'audit' => $data['audit_id'] ) ) ) . '">' . esc_html__( 'Audit', 'llm-pulse' ) . '</a>';
								}
								return esc_html( $r['summary'] ) . $link;
							},
						),
					),
					$events,
					array( 'empty' => __( 'No events received yet.', 'llm-pulse' ) )
				);
				View::pagination( $page, 50, $total, View::page_url( 'activity', array( 'event' => $type ) ) );
			}
		);
	}

	/**
	 * Marks everything read.
	 *
	 * @return null
	 */
	public static function mark_read() {
		Webhooks::mark_all_read();
		Notices::flash( 'success', __( 'All events marked as read.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Dismisses a GEO alert notice.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function dismiss_alert( array $post ) {
		\LLMPulse\Notifications\Alerts::dismiss( sanitize_key( isset( $post['key'] ) ? (string) $post['key'] : '' ) );
		return null;
	}
}
