<?php
/**
 * Competitors: Share of Voice, the tracked list (add, edit, delete) and
 * suggestions from AI answers and citations.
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
use LLMPulse\Support\Metrics;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Competitors page.
 */
final class Competitors extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'competitors';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Competitors', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function filter_names() {
		return $this->arg( 'competitor' ) ? array() : array( 'range', 'model', 'country', 'language', 'tag', 'brand_kind' );
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/competitors' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$m = Capabilities::MANAGE;
		return array(
			'competitor_add'    => array( $m, array( __CLASS__, 'add' ) ),
			'competitor_update' => array( $m, array( __CLASS__, 'update' ) ),
			'competitor_delete' => array( $m, array( __CLASS__, 'delete' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		if ( $this->arg( 'competitor' ) ) {
			$this->detail( (int) $this->arg( 'competitor' ) );
			return;
		}
		$granularity = Metrics::granularity_for( $this->window_days() );
		$sov         = Api::get( '/metrics/sov', $this->query( array( 'granularity' => $granularity ) ) );
		$competitors = self::rows( Api::get( '/dimensions/competitors', array( 'include_project_brand' => 'true' ) ), 'competitors' );
		$ids         = array();
		foreach ( $competitors as $c ) {
			if ( empty( $c['is_own'] ) ) {
				$ids[] = (int) $c['id'];
			}
		}
		// The summary has rows only for the competitors it is asked for.
		$summary = Api::try_get( '/metrics/summary', $this->query( array( 'metrics' => 'visibility,mentions,citations,avg_mention_position', 'granularity' => $granularity, 'competitors' => implode( ',', $ids ) ) ) );

		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'Share of Voice over time', 'llm-pulse' ),
			static function () use ( $sov ) {
				$series = isset( $sov['over_time'] ) ? $sov['over_time'] : array();
				// Every period of the window comes back; one without mentions repeats
				// the previous share (0 before the first), so it gets no point.
				$mentions = array();
				foreach ( isset( $sov['periods'] ) ? $sov['periods'] : array() as $p ) {
					$mentions[ $p['date'] ] = (int) $p['mentions'];
				}
				if ( ! array_filter( $mentions ) ) {
					View::empty_state( __( 'No mentions in this period yet.', 'llm-pulse' ) );
					return;
				}
				$labels = array_keys( $mentions );
				sort( $labels );
				$datasets = array();
				foreach ( array_slice( $series, 0, 8 ) as $i => $s ) {
					$map = array();
					foreach ( $s['data'] as $p ) {
						$map[ $p['date'] ] = $p['value'];
					}
					$datasets[] = array(
						'label'       => $s['actor']['name'],
						'data'        => array_map(
							static function ( $d ) use ( $map, $mentions ) {
								return $mentions[ $d ] && isset( $map[ $d ] ) ? $map[ $d ] : null;
							},
							$labels
						),
						'borderColor' => Metrics::actor_color( $s['actor'] ),
						'borderWidth' => 'project' === $s['actor']['type'] ? 3 : 1.5,
					);
				}
				View::chart( 'line', $labels, $datasets, array( 'percent' => true ) );
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'Current Share of Voice', 'llm-pulse' ),
			static function () use ( $sov ) {
				foreach ( isset( $sov['current'] ) ? $sov['current'] : array() as $i => $row ) {
					$delta = Format::delta( $row['share'], isset( $row['previous_share'] ) ? $row['previous_share'] : null, false, true );
					echo '<div class="llmpulse-positions__row"><span>' . esc_html( $row['actor']['name'] ) . '</span>';
					View::render_bar( (float) $row['share'] );
					echo '</div>';
					unset( $delta, $i );
				}
				if ( ! empty( $sov['sample'] ) ) {
					/* translators: 1: mentions, 2: margin of error. */
					echo '<p class="description">' . esc_html( sprintf( _n( 'Latest period: %1$s mention, margin of error ±%2$s points.', 'Latest period: %1$s mentions, margin of error ±%2$s points.', (int) $sov['sample']['mentions'], 'llm-pulse' ), number_format_i18n( (int) $sov['sample']['mentions'] ), isset( $sov['sample']['margin_of_error'] ) ? Format::number( $sov['sample']['margin_of_error'], 1 ) : '–' ) ) . '</p>';
				}
			}
		);
		echo '</div>';

		$this->section(
			__( 'Tracked competitors', 'llm-pulse' ),
			static function () use ( $competitors, $summary ) {
				View::table(
					array(
						'name'     => array(
							'label'  => __( 'Brand', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$own = ! empty( $r['is_own'] ) ? ' ' . View::badge( __( 'You', 'llm-pulse' ), 'brand' ) : '';
								$link = empty( $r['is_own'] ) ? '<a href="' . esc_url( View::page_url( 'competitors', array( 'competitor' => $r['id'] ) ) ) . '"><strong>' . esc_html( $r['name'] ) . '</strong></a>' : '<strong>' . esc_html( $r['name'] ) . '</strong>';
								return $link . $own . '<br><small>' . esc_html( (string) $r['domain'] ) . '</small>';
							},
						),
						'rate'     => array(
							'label'   => I18n::metric( 'mention_rate' ),
							'numeric' => true,
							'render'  => static function ( $r ) use ( $summary ) {
								$v = Metrics::total( $summary, 'visibility', ! empty( $r['is_own'] ) ? 'project' : 'competitor', ! empty( $r['is_own'] ) ? null : $r['id'] );
								return null === $v ? '–' : View::bar( $v );
							},
						),
						'mentions' => array(
							'label'   => I18n::metric( 'mentions' ),
							'numeric' => true,
							'render'  => static function ( $r ) use ( $summary ) {
								return esc_html( Format::number( Metrics::total( $summary, 'mentions', ! empty( $r['is_own'] ) ? 'project' : 'competitor', ! empty( $r['is_own'] ) ? null : $r['id'] ) ) );
							},
						),
						'names'    => array(
							'label'  => __( 'Matched names', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( isset( $r['matching_names'] ) ? implode( ', ', (array) $r['matching_names'] ) : '' );
							},
						),
						'actions'  => array(
							'label'  => '',
							'render' => static function ( $r ) {
								if ( ! empty( $r['is_own'] ) || ! Capabilities::can_manage() ) {
									return '';
								}
								return View::action_form( 'competitor_delete', array( 'id' => $r['id'] ), __( 'Remove', 'llm-pulse' ), array( 'class' => 'button-link-delete', 'inline' => true, 'confirm' => __( 'Stop tracking this competitor?', 'llm-pulse' ) ) );
							},
						),
					),
					$competitors
				);
			}
		);

		if ( Capabilities::can_manage() ) {
			echo '<div class="llmpulse-grid llmpulse-grid--2">';
			$this->section(
				__( 'Add a competitor', 'llm-pulse' ),
				static function () {
					View::form_start( 'competitor_add', array( 'id' => 'llmpulse-competitor-add' ) );
					View::field( __( 'Brand name', 'llm-pulse' ), '<input type="text" name="brand_name" required class="regular-text" />' );
					View::field( __( 'Domain', 'llm-pulse' ), '<input type="text" name="domain" required class="regular-text" placeholder="competitor.com" />' );
					View::field( __( 'Other names (comma separated)', 'llm-pulse' ), '<input type="text" name="matching_names" class="large-text" />' );
					View::form_end( __( 'Add competitor', 'llm-pulse' ), 'button' );
				}
			);
			$this->section(
				__( 'Suggested competitors', 'llm-pulse' ),
				function () {
					$basis = 'citations' === $this->arg( 'basis' ) ? 'citations' : 'brands';
					echo '<p><a href="' . esc_url( $this->base_url( array( 'basis' => 'brands' ) ) ) . '"' . ( 'brands' === $basis ? ' class="current"' : '' ) . '>' . esc_html__( 'Brands AI names', 'llm-pulse' ) . '</a> | <a href="' . esc_url( $this->base_url( array( 'basis' => 'citations' ) ) ) . '"' . ( 'citations' === $basis ? ' class="current"' : '' ) . '>' . esc_html__( 'Domains AI cites', 'llm-pulse' ) . '</a></p>';
					$data = Api::get( '/competitors/suggestions', array( 'basis' => $basis, 'per_page' => 10 ) );
					View::table(
						array(
							'brand'  => array(
								'label'  => __( 'Suggestion', 'llm-pulse' ),
								'render' => static function ( $r ) {
									return '<strong>' . esc_html( $r['brand_name'] ? $r['brand_name'] : $r['domain'] ) . '</strong><br><small>' . esc_html( $r['domain'] ) . '</small>';
								},
							),
							'count'  => array(
								'label'   => __( 'Answers', 'llm-pulse' ),
								'numeric' => true,
								'render'  => static function ( $r ) {
									return esc_html( Format::number( isset( $r['mentions'] ) ? $r['mentions'] : ( isset( $r['citations'] ) ? $r['citations'] : null ) ) );
								},
							),
							'add'    => array(
								'label'  => '',
								'render' => static function ( $r ) {
									return View::action_form(
										'competitor_add',
										array(
											'brand_name'     => $r['brand_name'] ? $r['brand_name'] : $r['domain'],
											'domain'         => $r['domain'],
											'matching_names' => implode( ',', isset( $r['matching_names'] ) ? (array) $r['matching_names'] : array() ),
										),
										__( 'Track', 'llm-pulse' ),
										array( 'inline' => true, 'class' => 'button button-small' )
									);
								},
							),
						),
						self::rows( $data ),
						array( 'empty' => __( 'No suggestions right now.', 'llm-pulse' ) )
					);
				}
			);
			echo '</div>';
		}
	}

	/**
	 * Competitor detail and edit.
	 *
	 * @param int $id Competitor.
	 */
	private function detail( $id ) {
		$c = Api::get( '/dimensions/competitors/' . $id );
		echo '<p><a href="' . esc_url( View::page_url( 'competitors' ) ) . '">← ' . esc_html__( 'All competitors', 'llm-pulse' ) . '</a></p>';
		$this->section(
			$c['brand_name'],
			static function () use ( $c ) {
				echo '<dl class="llmpulse-dl"><dt>' . esc_html__( 'Domain', 'llm-pulse' ) . '</dt><dd>' . esc_html( $c['domain'] ) . '</dd>';
				echo '<dt>' . esc_html__( 'Matched names', 'llm-pulse' ) . '</dt><dd>' . esc_html( implode( ', ', (array) $c['matching_names'] ) ) . '</dd>';
				if ( ! empty( $c['app_store_name'] ) || ! empty( $c['google_play_name'] ) ) {
					echo '<dt>' . esc_html__( 'Apps', 'llm-pulse' ) . '</dt><dd>' . esc_html( implode( ' · ', array_filter( array( $c['app_store_name'], $c['google_play_name'] ) ) ) ) . '</dd>';
				}
				echo '</dl>';
				if ( Capabilities::can_manage() ) {
					View::form_start( 'competitor_update', array( 'id' => 'llmpulse-competitor-edit' ) );
					echo '<input type="hidden" name="id" value="' . esc_attr( $c['id'] ) . '" />';
					View::field( __( 'Brand name', 'llm-pulse' ), '<input type="text" name="brand_name" value="' . esc_attr( $c['brand_name'] ) . '" class="regular-text" />' );
					View::field( __( 'Domain', 'llm-pulse' ), '<input type="text" name="domain" value="' . esc_attr( $c['domain'] ) . '" class="regular-text" />' );
					View::field( __( 'Other names (comma separated)', 'llm-pulse' ), '<input type="text" name="matching_names" value="' . esc_attr( implode( ', ', (array) $c['matching_names'] ) ) . '" class="large-text" />' );
					// Show the competitor's own color: saving the form sends it back.
					$color = isset( $c['color'] ) && preg_match( '/^#[0-9a-f]{6}$/i', (string) $c['color'] ) ? strtolower( $c['color'] ) : '#f97316';
					View::field( __( 'Chart color', 'llm-pulse' ), '<input type="color" name="color" value="' . esc_attr( $color ) . '" />' );
					View::form_end( __( 'Save', 'llm-pulse' ) );
				}
			}
		);
	}

	/**
	 * Adds a competitor.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function add( array $post ) {
		$body  = array(
			'project_id' => Api::pid(),
			'brand_name' => Actions::text( $post, 'brand_name' ),
			'domain'     => preg_replace( '#^https?://#', '', strtolower( Actions::text( $post, 'domain' ) ) ),
		);
		$names = array_values( array_filter( array_map( 'trim', explode( ',', Actions::text( $post, 'matching_names' ) ) ) ) );
		if ( $names ) {
			$body['matching_names'] = $names;
		}
		Api::post( '/competitors', $body );
		/* translators: %s: brand. */
		Notices::flash( 'success', sprintf( __( 'Now tracking %s.', 'llm-pulse' ), $body['brand_name'] ) );
		return null;
	}

	/**
	 * Updates a competitor.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function update( array $post ) {
		$body  = array(
			'project_id' => Api::pid(),
			'brand_name' => Actions::text( $post, 'brand_name' ),
			'domain'     => Actions::text( $post, 'domain' ),
		);
		$names = array_values( array_filter( array_map( 'trim', explode( ',', Actions::text( $post, 'matching_names' ) ) ) ) );
		$body['matching_names'] = $names;
		$color = Actions::text( $post, 'color' );
		if ( preg_match( '/^#[0-9a-f]{6}$/i', $color ) ) {
			$body['color'] = $color;
		}
		Api::patch( '/competitors/' . Actions::int( $post, 'id' ), $body );
		Notices::flash( 'success', __( 'Competitor saved.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Deletes a competitor.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function delete( array $post ) {
		Api::delete( '/competitors/' . Actions::int( $post, 'id' ), array( 'project_id' => Api::pid() ) );
		Notices::flash( 'success', __( 'Competitor removed.', 'llm-pulse' ) );
		return null;
	}
}
