<?php
/**
 * Annotations: the project timeline (manual, automatic and platform events).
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
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Annotations page.
 */
final class Annotations extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'annotations';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Annotations', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function filter_names() {
		return array( 'range' );
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/annotations' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$w = Capabilities::WRITE;
		return array(
			'annotation_add'    => array( $w, array( __CLASS__, 'add' ) ),
			'annotation_update' => array( $w, array( __CLASS__, 'update' ) ),
			'annotation_delete' => array( $w, array( __CLASS__, 'delete' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'Timeline', 'llm-pulse' ),
			function () {
				$q    = $this->query_window();
				$data = Api::get( '/annotations', array( 'from' => $q['from'], 'to' => $q['to'], 'per_page' => 100 ) );
				$edit = (int) $this->arg( 'edit' );
				// Edit links keep the period: an annotation outside the default one would not be listed.
				$base = $this->base_url();
				View::table(
					array(
						'date'   => array( 'label' => __( 'Date', 'llm-pulse' ), 'render' => static function ( $r ) { return '<span style="color:' . esc_attr( ! empty( $r['color'] ) && sanitize_hex_color( (string) $r['color'] ) ? $r['color'] : '#6366f1' ) . '">●</span> ' . esc_html( Format::date( $r['annotation_date'] ) ); } ),
						'title'  => array(
							'label'  => __( 'Annotation', 'llm-pulse' ),
							'render' => static function ( $r ) use ( $edit ) {
								if ( $edit === (int) $r['id'] && ! empty( $r['editable'] ) ) {
									return View::action_form(
										'annotation_update',
										array( 'id' => $r['id'] ),
										__( 'Save', 'llm-pulse' ),
										array(
											'inner' => '<input type="text" name="title" value="' . esc_attr( $r['title'] ) . '" class="regular-text" /> <input type="date" name="annotation_date" value="' . esc_attr( $r['annotation_date'] ) . '" /> <input type="color" name="color" value="' . esc_attr( ! empty( $r['color'] ) ? $r['color'] : '#2f00ff' ) . '" /><br><textarea name="description" rows="2" class="large-text">' . esc_textarea( isset( $r['description'] ) ? (string) $r['description'] : '' ) . '</textarea> ',
										)
									);
								}
								return '<strong>' . esc_html( $r['title'] ) . '</strong>' . ( ! empty( $r['description'] ) ? '<br><span class="description">' . esc_html( $r['description'] ) . '</span>' : '' );
							},
						),
						'origin' => array(
							'label'  => __( 'Source', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$labels = array(
									'manual'     => __( 'Manual', 'llm-pulse' ),
									'automation' => __( 'Automation', 'llm-pulse' ),
									'platform'   => __( 'LLM Pulse', 'llm-pulse' ),
								);
								return View::badge( isset( $labels[ $r['origin'] ] ) ? $labels[ $r['origin'] ] : (string) $r['origin'], 'platform' === $r['origin'] ? 'info' : 'neutral' );
							},
						),
						'act'    => array(
							'label'  => '',
							'render' => static function ( $r ) use ( $base ) {
								if ( empty( $r['editable'] ) || ! Capabilities::can_write() ) {
									return '';
								}
								return '<a href="' . esc_url( add_query_arg( 'edit', (int) $r['id'], $base ) ) . '">' . esc_html__( 'Edit', 'llm-pulse' ) . '</a> ' . View::action_form( 'annotation_delete', array( 'id' => $r['id'] ), __( 'Delete', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button-link-delete', 'confirm' => __( 'Delete this annotation?', 'llm-pulse' ) ) );
							},
						),
					),
					self::rows( $data ),
					array( 'empty' => __( 'No annotations in this period.', 'llm-pulse' ) )
				);
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		if ( Capabilities::can_write() ) {
			$this->section(
				__( 'Add an annotation', 'llm-pulse' ),
				static function () {
					View::form_start( 'annotation_add', array( 'id' => 'llmpulse-annotation-add' ) );
					View::field( __( 'What happened', 'llm-pulse' ), '<input type="text" name="title" required class="large-text" placeholder="' . esc_attr__( 'Launched the spring collection', 'llm-pulse' ) . '" />' );
					View::field( __( 'Date', 'llm-pulse' ), '<input type="date" name="annotation_date" value="' . esc_attr( wp_date( 'Y-m-d' ) ) . '" />' );
					View::field( __( 'Details', 'llm-pulse' ), '<textarea name="description" rows="3" class="large-text"></textarea>' );
					View::field( __( 'Color', 'llm-pulse' ), '<input type="color" name="color" value="#2f00ff" />' );
					View::form_end( __( 'Add', 'llm-pulse' ) );
					echo '<p class="description">' . esc_html__( 'WordPress events (publishing, theme and plugin changes, llms.txt updates) are added automatically. Choose which in Settings.', 'llm-pulse' ) . '</p>';
				}
			);
		}
		echo '</div>';
	}

	/**
	 * Body from POST.
	 *
	 * @param array $post POST.
	 * @return array
	 */
	private static function body( array $post ) {
		$body  = array(
			'project_id' => Api::pid(),
			'title'      => Actions::text( $post, 'title' ),
		);
		$date  = Actions::text( $post, 'annotation_date' );
		$color = Actions::text( $post, 'color' );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$body['annotation_date'] = $date;
		}
		if ( preg_match( '/^#[0-9a-f]{6}$/i', $color ) ) {
			$body['color'] = $color;
		}
		$body['description'] = Actions::textarea( $post, 'description' );
		return $body;
	}

	/**
	 * Adds one.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function add( array $post ) {
		Api::post( '/annotations', self::body( $post ) );
		Notices::flash( 'success', __( 'Annotation added. It shows on every chart of the period.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Updates one.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function update( array $post ) {
		Api::patch( '/annotations/' . Actions::int( $post, 'id' ), self::body( $post ) );
		Notices::flash( 'success', __( 'Annotation saved.', 'llm-pulse' ) );
		// Back to the same period, out of edit mode.
		$back = wp_get_referer();
		return $back ? remove_query_arg( 'edit', $back ) : View::page_url( 'annotations' );
	}

	/**
	 * Deletes one.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function delete( array $post ) {
		Api::delete( '/annotations/' . Actions::int( $post, 'id' ), array( 'project_id' => Api::pid() ) );
		Notices::flash( 'success', __( 'Annotation deleted.', 'llm-pulse' ) );
		return null;
	}
}
