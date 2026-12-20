<?php
/**
 * Recommendations: launch runs by type, review items by priority and mark
 * them completed, archived or active again.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Actions;
use LLMPulse\Admin\Notices;
use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Markdown;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Recommendations page.
 */
final class Recommendations extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'recommendations';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Recommendations', 'llm-pulse' );
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/recommendations' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$w = Capabilities::WRITE;
		return array(
			'recommendations_launch' => array( $w, array( __CLASS__, 'launch' ) ),
			'recommendation_item'    => array( $w, array( __CLASS__, 'item' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		$runs = self::rows( Api::get( '/recommendations', array( 'per_page' => 20 ) ) );
		$id   = (int) $this->arg( 'run' );
		if ( ! $id ) {
			foreach ( $runs as $r ) {
				if ( 'completed' === $r['status'] ) {
					$id = (int) $r['id'];
					break;
				}
			}
		}
		foreach ( $runs as $r ) {
			if ( in_array( $r['status'], array( 'pending', 'processing' ), true ) ) {
				/* translators: %s: type. */
				View::render_poller( '/status/recommendation/' . (int) $r['id'], sprintf( __( 'Generating %s recommendations (1 to 3 minutes)…', 'llm-pulse' ), isset( I18n::recommendation_types()[ $r['recommendation_type'] ] ) ? I18n::recommendation_types()[ $r['recommendation_type'] ] : $r['recommendation_type'] ) );
			}
		}
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'Recommendations', 'llm-pulse' ),
			function () use ( $id ) {
				if ( ! $id ) {
					View::empty_state( __( 'No recommendations yet. Generate your first set on the right.', 'llm-pulse' ) );
					return;
				}
				$status = in_array( $this->arg( 'item_status' ), array( 'active', 'completed', 'archived' ), true ) ? $this->arg( 'item_status' ) : 'active';
				$rec    = Api::get( '/recommendations/' . $id, array( 'item_status' => $status, 'resolve_source_refs' => 'true' ) );
				$counts = isset( $rec['item_counts'] ) ? $rec['item_counts'] : array();
				echo '<p>';
				foreach ( array( 'active' => __( 'To do', 'llm-pulse' ), 'completed' => __( 'Done', 'llm-pulse' ), 'archived' => __( 'Archived', 'llm-pulse' ) ) as $key => $label ) {
					echo '<a class="button' . ( $key === $status ? ' button-primary' : '' ) . '" href="' . esc_url( View::page_url( 'recommendations', array( 'run' => $id, 'item_status' => $key ) ) ) . '">' . esc_html( $label ) . ' (' . esc_html( number_format_i18n( isset( $counts[ $key ] ) ? (int) $counts[ $key ] : 0 ) ) . ')</a> ';
				}
				echo '</p>';
				$items = isset( $rec['items'] ) ? $rec['items'] : array();
				if ( ! $items ) {
					View::empty_state( __( 'Nothing here.', 'llm-pulse' ) );
				}
				foreach ( $items as $item ) {
					$prio = isset( $item['priority'] ) ? sanitize_key( $item['priority'] ) : 'medium';
					echo '<div class="llmpulse-item llmpulse-priority-' . esc_attr( $prio ) . '" data-item="' . esc_attr( $item['id'] ) . '">';
					echo '<h3>' . esc_html( $item['title'] ) . ' ';
					View::render_status( $prio );
					echo '</h3>';
					if ( ! empty( $item['description'] ) && is_string( $item['description'] ) ) {
						echo '<div class="llmpulse-result">' . wp_kses_post( Markdown::to_html( $item['description'] ) ) . '</div>';
					}
					$steps = isset( $item['action_items'] ) ? (array) $item['action_items'] : array();
					if ( $steps ) {
						echo '<ol>';
						foreach ( $steps as $s ) {
							echo '<li>' . esc_html( is_array( $s ) ? ( isset( $s['text'] ) ? $s['text'] : wp_json_encode( $s ) ) : (string) $s ) . '</li>';
						}
						echo '</ol>';
					}
					$refs = isset( $item['resolved_source_refs'] ) ? (array) $item['resolved_source_refs'] : array();
					if ( $refs ) {
						echo '<p class="description">' . esc_html__( 'Based on:', 'llm-pulse' ) . ' ';
						foreach ( array_slice( $refs, 0, 5 ) as $ref ) {
							$url = is_array( $ref ) && isset( $ref['url'] ) ? $ref['url'] : '';
							if ( $url ) {
								echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( \LLMPulse\Support\Format::host( $url ) ) . '</a> ';
							}
						}
						echo '</p>';
					}
					if ( Capabilities::can_write() ) {
						echo '<div class="llmpulse-item__actions">';
						if ( 'active' !== $status ) {
							View::render_action_form( 'recommendation_item', array( 'run' => $id, 'item' => $item['id'], 'status' => 'active' ), __( 'Move back to to-do', 'llm-pulse' ), array( 'inline' => true ) );
						} else {
							View::render_action_form( 'recommendation_item', array( 'run' => $id, 'item' => $item['id'], 'status' => 'completed' ), __( 'Mark done', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button button-primary' ) );
							View::render_action_form(
								'recommendation_item',
								array( 'run' => $id, 'item' => $item['id'], 'status' => 'archived' ),
								__( 'Archive', 'llm-pulse' ),
								array(
									'inline' => true,
									'inner'  => static function () {
										View::render_select(
											'reason',
											array(
												''             => __( 'Reason (optional)', 'llm-pulse' ),
												'not_relevant' => __( 'Not relevant', 'llm-pulse' ),
												'too_complex'  => __( 'Too complex', 'llm-pulse' ),
											)
										);
										echo ' ';
									},
								)
							);
							echo '<a class="button" href="' . esc_url( View::page_url( 'geo-writer', array( 'topic' => $item['title'] ) ) . '#llmpulse-new-task' ) . '">' . esc_html__( 'Write content for it', 'llm-pulse' ) . '</a>';
						}
						echo '</div>';
					}
					echo '</div>';
				}
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'Runs', 'llm-pulse' ),
			static function () use ( $runs, $id ) {
				if ( Capabilities::can_write() ) {
					View::form_start( 'recommendations_launch', array( 'id' => 'llmpulse-launch-recs' ) );
					View::field( __( 'Type', 'llm-pulse' ), View::select( 'recommendation_type', I18n::recommendation_types(), 'ai_visibility' ) );
					View::form_end( __( 'Generate recommendations', 'llm-pulse' ) );
				}
				echo '<ul>';
				foreach ( $runs as $r ) {
					$label = isset( I18n::recommendation_types()[ $r['recommendation_type'] ] ) ? I18n::recommendation_types()[ $r['recommendation_type'] ] : $r['recommendation_type'];
					echo '<li>' . ( (int) $r['id'] === $id ? '<strong>' : '' ) . '<a href="' . esc_url( View::page_url( 'recommendations', array( 'run' => $r['id'] ) ) ) . '">' . esc_html( $label ) . '</a>' . ( (int) $r['id'] === $id ? '</strong>' : '' ) . ' ';
					View::render_status( $r['status'] );
					echo ' <small>' . esc_html( Format::date( $r['created_at'] ) ) . '</small>';
					if ( ! empty( $r['high_priority_count'] ) ) {
						echo ' ';
						/* translators: %s: number of high priority recommendations. */
						View::render_badge( sprintf( _n( '%s high', '%s high', (int) $r['high_priority_count'], 'llm-pulse' ), number_format_i18n( (int) $r['high_priority_count'] ) ), 'bad' );
					}
					echo '</li>';
				}
				echo '</ul>';
			}
		);
		echo '</div>';
	}

	/**
	 * Launches a run.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function launch( array $post ) {
		$type = sanitize_key( Actions::text( $post, 'recommendation_type' ) );
		Api::post(
			'/recommendations',
			array(
				'project_id'          => Api::pid(),
				'recommendation_type' => isset( I18n::recommendation_types()[ $type ] ) ? $type : 'ai_visibility',
			)
		);
		Notices::flash( 'success', __( 'Generating recommendations. This page refreshes when they are ready.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Changes an item status.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function item( array $post ) {
		$status = sanitize_key( Actions::text( $post, 'status' ) );
		$body   = array(
			'project_id' => Api::pid(),
			'status'     => in_array( $status, array( 'completed', 'archived', 'active' ), true ) ? $status : 'completed',
		);
		$reason = sanitize_key( Actions::text( $post, 'reason' ) );
		if ( 'archived' === $body['status'] && in_array( $reason, array( 'not_relevant', 'too_complex', 'competitor' ), true ) ) {
			$body['reason'] = $reason;
		}
		Api::patch( '/recommendations/' . Actions::int( $post, 'run' ) . '/items/' . Actions::int( $post, 'item' ), $body );
		Notices::flash( 'success', __( 'Recommendation updated.', 'llm-pulse' ) );
		return null;
	}
}
