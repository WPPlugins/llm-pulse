<?php
/**
 * GEO Audits: recurring technical checks of the site with runs, findings,
 * issues, run comparison and alerts.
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
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * GEO audits page.
 */
final class GeoAudits extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'geo-audits';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'GEO Audits', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function tabs() {
		if ( $this->arg( 'audit' ) ) {
			return array();
		}
		return array(
			'audits' => __( 'Audits', 'llm-pulse' ),
			'alerts' => __( 'Alerts', 'llm-pulse' ),
		);
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/geo_audits' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$m = Capabilities::MANAGE;
		return array(
			'audit_create' => array( $m, array( __CLASS__, 'create' ) ),
			'audit_run'    => array( $m, array( __CLASS__, 'run' ) ),
			'audit_update' => array( $m, array( __CLASS__, 'update' ) ),
			'audit_delete' => array( $m, array( __CLASS__, 'delete' ) ),
			'issue_accept' => array( $m, array( __CLASS__, 'issue' ) ),
		);
	}

	/**
	 * Audit type labels.
	 *
	 * @return array
	 */
	private static function types() {
		$all = I18n::report_types();
		unset( $all['llms_txt'], $all['ai_visibility'] );
		return $all;
	}

	/** @inheritDoc */
	protected function content() {
		if ( $this->arg( 'audit' ) ) {
			$this->detail( sanitize_text_field( $this->arg( 'audit' ) ) );
			return;
		}
		if ( 'alerts' === $this->current_tab() ) {
			$this->alerts( '' );
			return;
		}
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'Your audits', 'llm-pulse' ),
			static function () {
				$data = Api::get( '/geo_audits', array( 'per_page' => 50 ) );
				View::table(
					array(
						'target' => array(
							'label'  => __( 'Audit', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$type = isset( self::types()[ $r['audit_type'] ] ) ? self::types()[ $r['audit_type'] ] : $r['audit_type'];
								return '<a href="' . esc_url( View::page_url( 'geo-audits', array( 'audit' => $r['id'] ) ) ) . '"><strong>' . esc_html( $type ) . '</strong></a><br><small>' . esc_html( $r['target'] ) . '</small>';
							},
						),
						'score'  => array(
							'label'   => __( 'Score', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								$run = isset( $r['latest_run'] ) ? $r['latest_run'] : array();
								if ( empty( $run ) || null === $run['score'] ) {
									return '–';
								}
								$delta = isset( $run['score_delta'] ) && $run['score_delta'] ? ' <small>' . esc_html( ( $run['score_delta'] > 0 ? '+' : '' ) . Format::number( $run['score_delta'], 0 ) ) . '</small>' : '';
								return '<strong>' . esc_html( Format::number( $run['score'], 0 ) ) . '</strong> ' . esc_html( isset( $run['grade'] ) ? (string) $run['grade'] : '' ) . $delta;
							},
						),
						'issues' => array(
							'label'   => __( 'Open issues', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								$crit = isset( $r['open_critical_issues'] ) ? (int) $r['open_critical_issues'] : 0;
								return esc_html( number_format_i18n( isset( $r['open_issues'] ) ? (int) $r['open_issues'] : 0 ) ) . ( $crit ? ' ' . View::badge( sprintf( /* translators: %d: issues. */ _n( '%d critical', '%d critical', $crit, 'llm-pulse' ), $crit ), 'bad' ) : '' );
							},
						),
						'cadence' => array(
							'label'  => __( 'Schedule', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$labels = array(
									'once'    => __( 'Once', 'llm-pulse' ),
									'weekly'  => __( 'Weekly', 'llm-pulse' ),
									'monthly' => __( 'Monthly', 'llm-pulse' ),
								);
								$next = ! empty( $r['next_run_at'] ) ? '<br><small>' . esc_html( sprintf( /* translators: %s: date. */ __( 'Next: %s', 'llm-pulse' ), Format::date( $r['next_run_at'], true ) ) ) . '</small>' : '';
								return esc_html( isset( $labels[ $r['cadence'] ] ) ? $labels[ $r['cadence'] ] : $r['cadence'] ) . ' ' . View::status( $r['status'] ) . $next;
							},
						),
						'act'    => array(
							'label'  => '',
							'render' => static function ( $r ) {
								if ( ! Capabilities::can_manage() ) {
									return '';
								}
								$out = View::action_form( 'audit_run', array( 'id' => $r['id'] ), __( 'Run now', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button button-small' ) );
								if ( ! empty( $r['recurring_available'] ) && 'once' !== $r['cadence'] ) {
									$out .= ' ' . View::action_form( 'audit_update', array( 'id' => $r['id'], 'status' => 'paused' === $r['status'] ? 'active' : 'paused' ), 'paused' === $r['status'] ? __( 'Resume', 'llm-pulse' ) : __( 'Pause', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button button-small' ) );
								}
								return $out;
							},
						),
					),
					self::rows( $data ),
					array( 'empty' => __( 'No GEO audits yet. Create one to watch your site every week.', 'llm-pulse' ) )
				);
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		if ( Capabilities::can_manage() ) {
			$this->section(
				__( 'New audit', 'llm-pulse' ),
				static function () {
					View::form_start( 'audit_create', array( 'id' => 'llmpulse-audit-create' ) );
					View::field( __( 'Domain or page URL', 'llm-pulse' ), '<input type="text" name="target" value="' . esc_attr( home_url( '/' ) ) . '" class="large-text" required />' );
					echo '<fieldset><legend>' . esc_html__( 'Checks', 'llm-pulse' ) . '</legend>';
					foreach ( self::types() as $key => $label ) {
						$checked = in_array( $key, array( 'agent_readiness', 'robots_txt' ), true );
						echo '<label style="display:block"><input type="checkbox" name="audit_types[]" value="' . esc_attr( $key ) . '"' . checked( $checked, true, false ) . ' /> ' . esc_html( $label ) . '</label>';
					}
					echo '</fieldset>';
					View::field(
						__( 'Repeat', 'llm-pulse' ),
						View::select(
							'cadence',
							array(
								'weekly'  => __( 'Weekly', 'llm-pulse' ),
								'monthly' => __( 'Monthly', 'llm-pulse' ),
								'once'    => __( 'Once', 'llm-pulse' ),
							),
							'weekly'
						),
						__( 'Only AI Agent Readiness and robots.txt can repeat; the other checks run once.', 'llm-pulse' )
					);
					View::form_end( __( 'Create and run', 'llm-pulse' ) );
				}
			);
		}
		echo '</div>';
	}

	/**
	 * One audit.
	 *
	 * @param string $id Audit id.
	 */
	private function detail( $id ) {
		$audit = Api::get( '/geo_audits/' . rawurlencode( $id ) );
		echo '<p><a href="' . esc_url( View::page_url( 'geo-audits' ) ) . '">← ' . esc_html__( 'All audits', 'llm-pulse' ) . '</a></p>';
		$runs   = self::rows( Api::get( '/geo_audits/' . rawurlencode( $id ) . '/runs', array( 'per_page' => 20 ) ) );
		$latest = $runs ? $runs[0] : null;
		if ( $latest && in_array( $latest['status'], array( 'queued', 'running' ), true ) ) {
			View::render_poller( '/status/audit-run/' . rawurlencode( $id ) . '/' . (int) $latest['sequence'], __( 'The audit is running…', 'llm-pulse' ) );
		}
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			( isset( self::types()[ $audit['audit_type'] ] ) ? self::types()[ $audit['audit_type'] ] : $audit['audit_type'] ) . ' · ' . $audit['target'],
			static function () use ( $runs ) {
				$done = array_reverse(
					array_values(
						array_filter(
							$runs,
							static function ( $r ) {
								return 'completed' === $r['status'] && null !== $r['score'];
							}
						)
					)
				);
				if ( count( $done ) > 1 ) {
					View::chart( 'line', array_map( static function ( $r ) { return '#' . $r['sequence']; }, $done ), array( array( 'label' => __( 'Score', 'llm-pulse' ), 'data' => wp_list_pluck( $done, 'score' ), 'borderColor' => '#2f00ff' ) ), array( 'height' => 200 ) );
				}
				View::table(
					array(
						'seq'     => array(
							'label'  => '#',
							'render' => static function ( $r ) {
								return esc_html( (string) $r['sequence'] );
							},
						),
						'status'  => array(
							'label'  => __( 'Status', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::status( $r['status'] );
							},
						),
						'score'   => array(
							'label'   => __( 'Score', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( null === $r['score'] ? '–' : Format::number( $r['score'], 0 ) . ' ' . $r['grade'] );
							},
						),
						'changes' => array(
							'label'  => __( 'Issues', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$new = (int) $r['new_issues'];
								$fix = (int) $r['fixed_issues'];
								$reg = (int) $r['regressed_issues'];
								return esc_html(
									implode(
										wp_get_list_item_separator(),
										array(
											/* translators: %d: number of new issues. */
											sprintf( _n( '%d new', '%d new', $new, 'llm-pulse' ), $new ),
											/* translators: %d: number of fixed issues. */
											sprintf( _n( '%d fixed', '%d fixed', $fix, 'llm-pulse' ), $fix ),
											/* translators: %d: number of regressed issues. */
											sprintf( _n( '%d regressed', '%d regressed', $reg, 'llm-pulse' ), $reg ),
										)
									)
								);
							},
						),
						'date'    => array(
							'label'  => __( 'Date', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::date( $r['created_at'], true ) );
							},
						),
					),
					$runs
				);
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'Settings', 'llm-pulse' ),
			static function () use ( $audit, $id ) {
				if ( ! Capabilities::can_manage() ) {
					return;
				}
				View::render_action_form( 'audit_run', array( 'id' => $id ), __( 'Run now', 'llm-pulse' ), array( 'class' => 'button button-primary' ) );
				if ( ! empty( $audit['recurring_available'] ) ) {
					View::form_start( 'audit_update', array( 'id' => 'llmpulse-audit-schedule' ) );
					echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '" />';
					View::field( __( 'Repeat', 'llm-pulse' ), View::select( 'cadence', array( 'weekly' => __( 'Weekly', 'llm-pulse' ), 'monthly' => __( 'Monthly', 'llm-pulse' ), 'once' => __( 'Once', 'llm-pulse' ) ), $audit['cadence'] ) );
					View::field( __( 'Day (weekly: 0 Sunday to 6; monthly: 1 to 28)', 'llm-pulse' ), '<input type="number" name="schedule_day" min="0" max="28" class="small-text" value="' . esc_attr( isset( $audit['schedule']['day'] ) ? $audit['schedule']['day'] : '' ) . '" />' );
					View::field( __( 'Hour', 'llm-pulse' ), '<input type="number" name="schedule_hour" min="0" max="23" class="small-text" value="' . esc_attr( isset( $audit['schedule']['hour'] ) ? $audit['schedule']['hour'] : '' ) . '" />' );
					echo '<label><input type="checkbox" name="email_alerts" value="1"' . checked( ! empty( $audit['email_alerts'] ), true, false ) . ' /> ' . esc_html__( 'Email alerts from LLM Pulse', 'llm-pulse' ) . '</label>';
					View::form_end( __( 'Save', 'llm-pulse' ), 'button' );
				}
				View::render_action_form( 'audit_delete', array( 'id' => $id ), __( 'Archive audit', 'llm-pulse' ), array( 'class' => 'button-link-delete', 'confirm' => __( 'Archive this audit? Its history is kept.', 'llm-pulse' ) ) );
			}
		);
		echo '</div>';

		if ( ! empty( $audit['checks_tracked'] ) ) {
			$this->section(
				__( 'Issues', 'llm-pulse' ),
				function () use ( $id ) {
					$state = in_array( $this->arg( 'state' ), array( 'open', 'accepted', 'fixed', 'gone' ), true ) ? $this->arg( 'state' ) : 'open';
					foreach ( array( 'open' => _x( 'Open', 'issue status', 'llm-pulse' ), 'accepted' => _x( 'Accepted', 'issue status', 'llm-pulse' ), 'fixed' => _x( 'Fixed', 'issue status', 'llm-pulse' ), 'gone' => _x( 'Gone', 'issue status', 'llm-pulse' ) ) as $k => $label ) {
						echo '<a class="button' . ( $k === $state ? ' button-primary' : '' ) . '" href="' . esc_url( View::page_url( 'geo-audits', array( 'audit' => $id, 'state' => $k ) ) ) . '">' . esc_html( $label ) . '</a> ';
					}
					$issues = Api::get( '/geo_audits/' . rawurlencode( $id ) . '/issues', array( 'state' => $state, 'per_page' => 100 ) );
					View::table(
						array(
							'sev'   => array(
								'label'  => __( 'Severity', 'llm-pulse' ),
								'render' => static function ( $r ) {
									return View::status( $r['severity'] );
								},
							),
							'check' => array(
								'label'  => __( 'Issue', 'llm-pulse' ),
								'render' => static function ( $r ) {
									// subject is null for a check of the whole site, else the bot's name.
									return '<strong>' . esc_html( $r['check_title'] ) . '</strong>' . ( ! empty( $r['subject'] ) ? ' <small>' . esc_html( $r['subject'] ) . '</small>' : '' ) . ' ' . ( ! empty( $r['badge'] ) ? View::badge( I18n::status( $r['badge'] ), 'regressed' === $r['badge'] ? 'bad' : 'neutral' ) : '' );
								},
							),
							'act'   => array(
								'label'  => '',
								'render' => static function ( $r ) use ( $id ) {
									if ( ! Capabilities::can_manage() || ! in_array( $r['state'], array( 'open' ), true ) ) {
										return '';
									}
									return View::action_form( 'issue_accept', array( 'audit' => $id, 'issue' => $r['id'], 'accepted' => empty( $r['accepted'] ) ? 1 : 0 ), empty( $r['accepted'] ) ? __( 'Accept', 'llm-pulse' ) : __( 'Reopen', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button button-small' ) );
								},
							),
						),
						self::rows( $issues ),
						array( 'empty' => __( 'No issues here.', 'llm-pulse' ) )
					);
				}
			);
			echo '<div class="llmpulse-grid llmpulse-grid--2">';
			$latest_done = null;
			foreach ( $runs as $r ) {
				if ( 'completed' === $r['status'] ) {
					$latest_done = $r;
					break;
				}
			}
			if ( $latest_done ) {
				$this->section(
					/* translators: %d: run number. */
					sprintf( __( 'Findings of run #%d', 'llm-pulse' ), $latest_done['sequence'] ),
					static function () use ( $id, $latest_done ) {
						$run      = Api::get( '/geo_audits/' . rawurlencode( $id ) . '/runs/' . (int) $latest_done['sequence'] );
						$findings = Api::get( '/geo_audits/' . rawurlencode( $id ) . '/runs/' . (int) $latest_done['sequence'] . '/findings', array( 'per_page' => 50 ) );
						if ( ! empty( $run['metrics'] ) && is_array( $run['metrics'] ) ) {
							echo '<p class="llmpulse-chips">';
							foreach ( $run['metrics'] as $k => $v ) {
								if ( is_scalar( $v ) ) {
									echo '<span class="llmpulse-chip">' . esc_html( str_replace( '_', ' ', (string) $k ) . ': ' . $v ) . '</span>';
								}
							}
							echo '</p>';
						}
						View::table(
							array(
								'status' => array(
									'label'  => __( 'Result', 'llm-pulse' ),
									'render' => static function ( $r ) {
										return View::status( $r['status'] );
									},
								),
								'check'  => array(
									'label'  => __( 'Check', 'llm-pulse' ),
									'render' => static function ( $r ) {
										return esc_html( $r['check_title'] ) . ( ! empty( $r['subject'] ) ? ' <small>' . esc_html( $r['subject'] ) . '</small>' : '' );
									},
								),
							),
							self::rows( $findings )
						);
					}
				);
			}
			$this->section(
				__( 'What changed since the previous run', 'llm-pulse' ),
				static function () use ( $id ) {
					$cmp = Api::try_get( '/geo_audits/' . rawurlencode( $id ) . '/comparison' );
					// One completed run answers with comparable false and no from_run.
					if ( ! $cmp || empty( $cmp['from_run'] ) || empty( $cmp['to_run'] ) ) {
						View::empty_state( __( 'Needs two completed runs.', 'llm-pulse' ) );
						return;
					}
					/* translators: 1: from run, 2: to run, 3: delta. */
					echo '<p>' . esc_html( sprintf( __( 'Run #%1$s to #%2$s: score %3$s.', 'llm-pulse' ), $cmp['from_run']['sequence'], $cmp['to_run']['sequence'], ( $cmp['score_delta'] > 0 ? '+' : '' ) . Format::number( $cmp['score_delta'], 0 ) ) ) . '</p>';
					$changes = array_filter(
						isset( $cmp['changes'] ) ? $cmp['changes'] : array(),
						static function ( $c ) {
							return 'unchanged' !== $c['change'];
						}
					);
					View::table(
						array(
							'change' => array(
								'label'  => __( 'Change', 'llm-pulse' ),
								'render' => static function ( $c ) {
									return View::badge( I18n::status( $c['change'] ), 'fixed' === $c['change'] ? 'good' : ( 'new' === $c['change'] ? 'bad' : 'neutral' ) );
								},
							),
							'check'  => array(
								'label'  => __( 'Check', 'llm-pulse' ),
								'render' => static function ( $c ) {
									return esc_html( $c['check_title'] . ( ! empty( $c['subject'] ) ? ' · ' . $c['subject'] : '' ) );
								},
							),
							'from'   => array(
								'label'  => __( 'Before → after', 'llm-pulse' ),
								'render' => static function ( $c ) {
									return esc_html( I18n::status( (string) $c['from_status'] ) . ' → ' . I18n::status( (string) $c['to_status'] ) );
								},
							),
						),
						array_values( $changes ),
						array( 'empty' => __( 'No changes.', 'llm-pulse' ) )
					);
				}
			);
			echo '</div>';
		}
		$this->alerts( $id );
	}

	/**
	 * Alerts.
	 *
	 * @param string $audit Audit filter.
	 */
	private function alerts( $audit ) {
		$this->section(
			__( 'Alerts', 'llm-pulse' ),
			static function () use ( $audit ) {
				$data = Api::get( '/geo_alerts', array_filter( array( 'audit_id' => $audit, 'per_page' => 30 ) ) );
				View::table(
					array(
						'sev'    => array(
							'label'  => __( 'Severity', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::status( $r['severity'] );
							},
						),
						'target' => array(
							'label'  => __( 'Audit', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return '<a href="' . esc_url( View::page_url( 'geo-audits', array( 'audit' => $r['audit_id'] ) ) ) . '">' . esc_html( $r['target'] ) . '</a>';
							},
						),
						'events' => array(
							'label'  => __( 'What happened', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( implode( ' · ', wp_list_pluck( isset( $r['events'] ) ? $r['events'] : array(), 'message' ) ) );
							},
						),
						'date'   => array(
							'label'  => __( 'Date', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::date( $r['created_at'], true ) );
							},
						),
					),
					self::rows( $data ),
					array( 'empty' => __( 'No alerts.', 'llm-pulse' ) )
				);
			}
		);
	}

	/**
	 * Creates audits.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function create( array $post ) {
		$types = array_values( array_intersect( isset( $post['audit_types'] ) ? array_map( 'sanitize_key', (array) $post['audit_types'] ) : array(), array_keys( self::types() ) ) );
		if ( ! $types ) {
			Notices::flash( 'error', __( 'Choose at least one check.', 'llm-pulse' ) );
			return null;
		}
		$cadence = sanitize_key( Actions::text( $post, 'cadence' ) );
		$cadence = in_array( $cadence, array( 'once', 'weekly', 'monthly' ), true ) ? $cadence : 'once';
		$target  = Actions::text( $post, 'target' );
		$recurring = array_values( array_intersect( $types, array( 'agent_readiness', 'robots_txt' ) ) );
		$once      = array_values( array_diff( $types, $recurring ) );
		$created   = 0;
		if ( $recurring ) {
			$r        = Api::post( '/geo_audits', array( 'project_id' => Api::pid(), 'target' => $target, 'audit_types' => $recurring, 'cadence' => $cadence ) );
			$created += isset( $r['data'] ) ? count( $r['data'] ) : 0;
		}
		if ( $once ) {
			$r        = Api::post( '/geo_audits', array( 'project_id' => Api::pid(), 'target' => $target, 'audit_types' => $once, 'cadence' => 'once' ) );
			$created += isset( $r['data'] ) ? count( $r['data'] ) : 0;
		}
		/* translators: %d: audits. */
		Notices::flash( 'success', sprintf( _n( '%d audit created; its first run started.', '%d audits created; their first runs started.', $created, 'llm-pulse' ), $created ) );
		return null;
	}

	/**
	 * Runs an audit now.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function run( array $post ) {
		$id  = sanitize_text_field( (string) $post['id'] );
		$run = Api::post( '/geo_audits/' . rawurlencode( $id ) . '/runs', array(), array( 'project_id' => Api::pid() ) );
		Notices::flash( 'success', __( 'Audit run started.', 'llm-pulse' ) );
		unset( $run );
		return View::page_url( 'geo-audits', array( 'audit' => $id ) );
	}

	/**
	 * Updates schedule or status.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function update( array $post ) {
		$id   = sanitize_text_field( (string) $post['id'] );
		$body = array( 'project_id' => Api::pid() );
		$status = sanitize_key( Actions::text( $post, 'status' ) );
		if ( in_array( $status, array( 'active', 'paused' ), true ) ) {
			$body['status'] = $status;
		}
		$cadence = sanitize_key( Actions::text( $post, 'cadence' ) );
		if ( in_array( $cadence, array( 'once', 'weekly', 'monthly' ), true ) ) {
			$body['cadence']      = $cadence;
			$body['email_alerts'] = ! empty( $post['email_alerts'] );
			if ( '' !== Actions::text( $post, 'schedule_day' ) ) {
				$body['schedule_day'] = Actions::int( $post, 'schedule_day' );
			}
			if ( '' !== Actions::text( $post, 'schedule_hour' ) ) {
				$body['schedule_hour'] = min( 23, Actions::int( $post, 'schedule_hour' ) );
			}
		}
		Api::patch( '/geo_audits/' . rawurlencode( $id ), $body );
		Notices::flash( 'success', __( 'Audit updated.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Archives an audit.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function delete( array $post ) {
		Api::delete( '/geo_audits/' . rawurlencode( sanitize_text_field( (string) $post['id'] ) ), array( 'project_id' => Api::pid() ) );
		Notices::flash( 'success', __( 'Audit archived.', 'llm-pulse' ) );
		return View::page_url( 'geo-audits' );
	}

	/**
	 * Accepts or reopens an issue.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function issue( array $post ) {
		Api::patch(
			'/geo_audits/' . rawurlencode( sanitize_text_field( (string) $post['audit'] ) ) . '/issues/' . Actions::int( $post, 'issue' ),
			array(
				'project_id' => Api::pid(),
				'accepted'   => ! empty( $post['accepted'] ),
			)
		);
		Notices::flash( 'success', __( 'Issue updated.', 'llm-pulse' ) );
		return null;
	}
}
