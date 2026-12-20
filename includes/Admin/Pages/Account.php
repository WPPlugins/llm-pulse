<?php
/**
 * Account: plan, quotas and rate limits, projects and data connections, team,
 * API keys (including a key limited to this site's project).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Actions;
use LLMPulse\Admin\Notices;
use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Api\Client;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Crypto;
use LLMPulse\Support\Errors;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Account page.
 */
final class Account extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'account';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Account', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function capability() {
		return Capabilities::MANAGE;
	}

	/** @inheritDoc */
	public function tabs() {
		return array(
			'plan'    => __( 'Plan and usage', 'llm-pulse' ),
			'project' => __( 'Project and data', 'llm-pulse' ),
			'team'    => __( 'Team', 'llm-pulse' ),
			'keys'    => __( 'API keys', 'llm-pulse' ),
		);
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_base() . '/app/plans';
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$m = Capabilities::MANAGE;
		return array(
			'team_invite'    => array( $m, array( __CLASS__, 'invite' ) ),
			'team_revoke'    => array( $m, array( __CLASS__, 'revoke_invite' ) ),
			'team_remove'    => array( $m, array( __CLASS__, 'remove_member' ) ),
			'key_create'     => array( $m, array( __CLASS__, 'create_key' ) ),
			'key_revoke'     => array( $m, array( __CLASS__, 'revoke_key' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		switch ( $this->current_tab() ) {
			case 'project':
				$this->project();
				break;
			case 'team':
				$this->team();
				break;
			case 'keys':
				$this->keys();
				break;
			default:
				$this->plan();
		}
	}

	/**
	 * Plan, quotas, limits.
	 */
	private function plan() {
		$a = Api::fresh( '/account' );
		update_option( Settings::ACCOUNT_CACHE, $a, false );
		$this->section(
			isset( $a['plan_name'] ) ? $a['plan_name'] : __( 'Your plan', 'llm-pulse' ),
			static function () use ( $a ) {
				echo '<div class="llmpulse-meta-list">';
				if ( ! empty( $a['subscription'] ) ) {
					View::render_status( $a['subscription']['status'] );
					if ( ! empty( $a['subscription']['trialing'] ) ) {
						View::render_badge( __( 'Trial', 'llm-pulse' ), 'info' );
					}
					$ends = Format::date( $a['subscription']['current_period_ends_at'] );
					if ( isset( $a['subscription']['status'] ) && 'canceled' === $a['subscription']['status'] ) {
						/* translators: %s: date. */
						echo '<span>' . esc_html( sprintf( __( 'Ends %s', 'llm-pulse' ), $ends ) ) . '</span>';
					} else {
						/* translators: %s: date. */
						echo '<span>' . esc_html( sprintf( __( 'Renews %s', 'llm-pulse' ), $ends ) ) . '</span>';
					}
				}
				/* translators: %s: frequency. */
				echo '<span>' . esc_html( sprintf( __( 'Tracking: %s', 'llm-pulse' ), self::period_label( isset( $a['tracking_frequency'] ) ? (string) $a['tracking_frequency'] : '' ) ) ) . '</span>';
				if ( ! empty( $a['api_key_project_ids'] ) ) {
					View::render_badge( __( 'Key limited to some projects', 'llm-pulse' ), 'info' );
				}
				echo '</div>';
				$labels = array(
					'prompts'               => __( 'Prompts', 'llm-pulse' ),
					'prompt_executions'     => __( 'AI answers this tracking period', 'llm-pulse' ),
					'projects'              => __( 'Projects', 'llm-pulse' ),
					'intelligence_tasks'    => __( 'GEO Writer tasks this month', 'llm-pulse' ),
					'recurring_geo_audits'  => __( 'Recurring GEO audits', 'llm-pulse' ),
					'geo_audit_manual_runs' => __( 'Manual GEO audit runs', 'llm-pulse' ),
					'competitors_per_project' => __( 'Competitors per project', 'llm-pulse' ),
					'team_members'          => __( 'Team members', 'llm-pulse' ),
				);
				$rows = array();
				foreach ( isset( $a['limits'] ) ? $a['limits'] : array() as $key => $l ) {
					if ( ! is_array( $l ) || ! isset( $labels[ $key ] ) ) {
						continue;
					}
					$rows[] = array_merge( $l, array( 'name' => $labels[ $key ] ) );
				}
				View::table(
					array(
						'name'  => array( 'label' => __( 'Quota', 'llm-pulse' ) ),
						'usage' => array(
							'label'  => __( 'Used', 'llm-pulse' ),
							'render' => static function ( $r ) {
								if ( ! empty( $r['unlimited'] ) ) {
									return View::badge( __( 'Unlimited', 'llm-pulse' ), 'good' );
								}
								if ( isset( $r['used'], $r['limit'] ) && $r['limit'] ) {
									return View::bar( $r['used'] / $r['limit'] * 100, number_format_i18n( (int) $r['used'] ) . ' / ' . number_format_i18n( (int) $r['limit'] ) );
								}
								return esc_html( isset( $r['limit'] ) ? number_format_i18n( (int) $r['limit'] ) : '–' );
							},
						),
						'left'  => array( 'label' => __( 'Left', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( isset( $r['remaining'] ) && null !== $r['remaining'] ? number_format_i18n( (int) $r['remaining'] ) : '–' ); } ),
						'reset' => array( 'label' => __( 'Resets', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( ! empty( $r['resets_at'] ) ? Format::date( $r['resets_at'] ) : self::period_label( isset( $r['period'] ) ? (string) $r['period'] : '' ) ); } ),
					),
					$rows
				);
				$rate = get_transient( Client::RATE_TRANSIENT );
				/* translators: 1: requests per minute, 2: writes per minute. */
				echo '<p class="description">' . esc_html( sprintf( __( 'API limits: %1$s per minute for requests, %2$s per minute for writes.', 'llm-pulse' ), isset( $a['rate_limits']['requests_per_minute'] ) ? $a['rate_limits']['requests_per_minute'] : '–', isset( $a['rate_limits']['write_requests_per_minute'] ) ? $a['rate_limits']['write_requests_per_minute'] : '–' ) );
				if ( is_array( $rate ) ) {
					/* translators: 1: remaining, 2: limit. */
					echo ' ' . esc_html( sprintf( __( 'Right now: %1$s of %2$s left.', 'llm-pulse' ), $rate['remaining'], $rate['limit'] ) );
				}
				echo '</p>';
			}
		);
	}

	/**
	 * Project details and data connections.
	 */
	private function project() {
		$p = Api::get( '/dimensions/projects/' . Api::pid() );
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			isset( $p['name'] ) ? $p['name'] : '',
			static function () use ( $p ) {
				echo '<dl class="llmpulse-dl">';
				echo '<dt>' . esc_html__( 'Website', 'llm-pulse' ) . '</dt><dd>' . esc_html( isset( $p['url'] ) ? $p['url'] : '' ) . '</dd>';
				echo '<dt>' . esc_html__( 'Market', 'llm-pulse' ) . '</dt><dd>' . esc_html( I18n::country( $p['country_code'] ) . ' · ' . I18n::language( $p['language_code'] ) ) . '</dd>';
				echo '<dt>' . esc_html__( 'Prompts', 'llm-pulse' ) . '</dt><dd>' . esc_html( number_format_i18n( (int) $p['stats']['prompts_count'] ) ) . '</dd>';
				echo '<dt>' . esc_html__( 'Competitors', 'llm-pulse' ) . '</dt><dd>' . esc_html( number_format_i18n( (int) $p['stats']['competitors_count'] ) ) . '</dd>';
				echo '<dt>' . esc_html__( 'Tracked', 'llm-pulse' ) . '</dt><dd>';
				if ( ! empty( $p['tracked'] ) ) {
					View::render_badge( __( 'Yes', 'llm-pulse' ), 'good' );
				} else {
					View::render_badge( __( 'No', 'llm-pulse' ) . ( ! empty( $p['untracked_reason'] ) ? ': ' . I18n::status( $p['untracked_reason'] ) : '' ), 'bad' );
				}
				echo '</dd>';
				$models = Api::try_get( '/dimensions/models' );
				$locale = Api::try_get( '/dimensions/locales' );
				echo '<dt>' . esc_html__( 'AI models with data', 'llm-pulse' ) . '</dt><dd>';
				foreach ( isset( $models['models'] ) ? $models['models'] : array() as $m ) {
					View::render_model( $m );
					echo ' ';
				}
				echo '</dd><dt>' . esc_html__( 'Countries and languages', 'llm-pulse' ) . '</dt><dd>' . esc_html( implode( ', ', array_map( array( I18n::class, 'country' ), isset( $locale['countries'] ) ? $locale['countries'] : array() ) ) . ' · ' . implode( ', ', array_map( array( I18n::class, 'language' ), isset( $locale['languages'] ) ? $locale['languages'] : array() ) ) ) . '</dd>';
				echo '</dl>';
				$match = Api::try_get(
					'/store_connection',
					array(
						'platform' => 'shopify',
						'domain'   => Url::site_host(),
					)
				);
				if ( is_array( $match ) ) {
					/* translators: %s: project. */
					echo '<p class="description">' . esc_html( ! empty( $match['project'] ) ? sprintf( __( 'LLM Pulse maps this domain to the project "%s".', 'llm-pulse' ), $match['project']['name'] ) : ( ! empty( $match['ambiguous'] ) ? __( 'Several LLM Pulse projects track this domain (one per market).', 'llm-pulse' ) : __( 'No LLM Pulse project tracks this exact domain.', 'llm-pulse' ) ) ) . '</p>';
				}
			}
		);
		$this->section(
			__( 'Data connections', 'llm-pulse' ),
			static function () use ( $p ) {
				$sources = array(
					'search_console' => __( 'Google Search Console', 'llm-pulse' ),
					'bing_webmaster' => __( 'Bing Webmaster Tools', 'llm-pulse' ),
					'ai_traffic'     => __( 'Web analytics (AI Traffic)', 'llm-pulse' ),
					'agent_traffic'  => __( 'AI crawler logs (Agent Analytics)', 'llm-pulse' ),
				);
				foreach ( $sources as $key => $label ) {
					$c      = isset( $p[ $key ] ) ? $p[ $key ] : array();
					$status = isset( $c['status'] ) ? $c['status'] : 'not_connected';
					$detail = isset( $c['property'] ) ? $c['property'] : ( isset( $c['site'] ) ? $c['site'] : ( isset( $c['provider'] ) ? $c['provider'] : '' ) );
					echo '<div class="llmpulse-item" data-connection="' . esc_attr( $key ) . '"><h3>' . esc_html( $label ) . ' ';
					View::render_status( $status );
					echo '</h3>';
					if ( $detail ) {
						echo '<p class="description">' . esc_html( (string) $detail ) . '</p>';
					}
					if ( 'connected' !== $status && ! empty( $c['connect_url'] ) ) {
						View::render_external( $c['connect_url'], 'reconnect_required' === $status ? __( 'Reconnect', 'llm-pulse' ) : __( 'Connect', 'llm-pulse' ) );
					}
					echo '</div>';
				}
			}
		);
		echo '</div>';
		$this->section(
			__( 'All projects of the account', 'llm-pulse' ),
			static function () {
				$list = Api::get( '/dimensions/projects', array( 'pitch' => 'include' ) );
				View::table(
					array(
						'name'    => array( 'label' => __( 'Project', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( $r['brand_name'] ? $r['brand_name'] : $r['name'] ) . ( (int) $r['id'] === Api::pid() ? ' ' . View::badge( __( 'This site', 'llm-pulse' ), 'brand' ) : '' ) . ( ! empty( $r['pitch'] ) ? ' ' . View::badge( __( 'Pitch', 'llm-pulse' ), 'info' ) : '' ); } ),
						'tracked' => array( 'label' => __( 'Tracked', 'llm-pulse' ), 'render' => static function ( $r ) { return ! empty( $r['tracked'] ) ? View::badge( __( 'Yes', 'llm-pulse' ), 'good' ) : View::badge( __( 'No', 'llm-pulse' ) ); } ),
					),
					isset( $list['projects'] ) ? $list['projects'] : array()
				);
			}
		);
	}

	/**
	 * Team.
	 */
	private function team() {
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'Team members', 'llm-pulse' ),
			static function () {
				$members = Api::get( '/team_members', array( 'per_page' => 100 ) );
				View::table(
					array(
						'name'   => array( 'label' => __( 'Member', 'llm-pulse' ), 'render' => static function ( $r ) { return '<strong>' . esc_html( $r['name'] ? $r['name'] : $r['email'] ) . '</strong><br><small>' . esc_html( $r['email'] ) . '</small>'; } ),
						'role'   => array( 'label' => __( 'Role', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( I18n::status( $r['role'] ) . ( ! empty( $r['permission_role'] ) ? ' · ' . self::access_label( $r ) : '' ) ); } ),
						'last'   => array( 'label' => __( 'Last sign-in', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( Format::ago( isset( $r['last_sign_in_at'] ) ? $r['last_sign_in_at'] : '' ) ); } ),
						'remove' => array( 'label' => '', 'render' => static function ( $r ) { return 'owner' === $r['role'] ? '' : View::action_form( 'team_remove', array( 'id' => $r['id'] ), __( 'Remove', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button-link-delete', 'confirm' => __( 'Remove this member from the LLM Pulse account?', 'llm-pulse' ) ) ); } ),
					),
					self::rows( $members )
				);
				$inv = Api::get( '/team_invitations', array( 'per_page' => 100 ) );
				echo '<h3>' . esc_html__( 'Pending invitations', 'llm-pulse' ) . '</h3>';
				View::table(
					array(
						'email'  => array( 'label' => __( 'Email', 'llm-pulse' ) ),
						'role'   => array( 'label' => __( 'Access', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( self::access_label( $r ) ); } ),
						'exp'    => array( 'label' => __( 'Expires', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( Format::date( $r['expires_at'] ) ); } ),
						'revoke' => array( 'label' => '', 'render' => static function ( $r ) { return View::action_form( 'team_revoke', array( 'id' => $r['id'] ), __( 'Revoke', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button-link-delete' ) ); } ),
					),
					self::rows( $inv ),
					array( 'empty' => __( 'No pending invitations.', 'llm-pulse' ) )
				);
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'Invite a teammate to LLM Pulse', 'llm-pulse' ),
			static function () {
				View::form_start( 'team_invite', array( 'id' => 'llmpulse-team-invite' ) );
				View::field( __( 'Email', 'llm-pulse' ), '<input type="email" name="email" required class="regular-text" />' );
				View::field(
					__( 'Access', 'llm-pulse' ),
					View::select(
						'permission_role',
						array(
							'view_only'   => __( 'View only', 'llm-pulse' ),
							'full_access' => __( 'Full access', 'llm-pulse' ),
						),
						'view_only'
					)
				);
				echo '<label><input type="checkbox" name="all_projects" value="1" /> ' . esc_html__( 'All projects (otherwise only this site\'s project)', 'llm-pulse' ) . '</label>';
				View::form_end( __( 'Send invitation', 'llm-pulse' ) );
			}
		);
		echo '</div>';
	}

	/**
	 * API keys.
	 */
	private function keys() {
		$created = Crypto::decrypt( (string) get_transient( 'llmpulse_new_key_' . get_current_user_id() ) );
		if ( $created ) {
			delete_transient( 'llmpulse_new_key_' . get_current_user_id() );
			echo '<div class="notice notice-success"><p>' . esc_html__( 'New key created. Copy it now: LLM Pulse shows it only once.', 'llm-pulse' ) . '</p><p><input type="text" readonly class="large-text code" id="llmpulse-new-key" value="' . esc_attr( $created ) . '" /> <button type="button" class="button" data-llmpulse-copy="llmpulse-new-key">' . esc_html__( 'Copy', 'llm-pulse' ) . '</button></p></div>';
		}
		$this->section(
			__( 'API keys of the account', 'llm-pulse' ),
			static function () {
				$keys = Api::fresh( '/api_keys', array( 'per_page' => 100 ) );
				$mine = Settings::api_key();
				View::table(
					array(
						'name'   => array( 'label' => __( 'Key', 'llm-pulse' ), 'render' => static function ( $r ) use ( $mine ) { $current = $mine && 0 === strpos( $mine, (string) $r['prefix'] ); return '<strong>' . esc_html( $r['name'] ) . '</strong> <code>' . esc_html( $r['prefix'] ) . '…</code>' . ( $current ? ' ' . View::badge( __( 'Used by this site', 'llm-pulse' ), 'brand' ) : '' ); } ),
						'scope'  => array( 'label' => __( 'Access', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( 'read_write' === $r['scope'] ? __( 'Read and write', 'llm-pulse' ) : __( 'Read only', 'llm-pulse' ) ) . ( ! empty( $r['project_scoped'] ) ? ' · ' . esc_html__( 'limited to projects', 'llm-pulse' ) . ' ' . esc_html( implode( ', ', (array) $r['project_ids'] ) ) : '' ); } ),
						'used'   => array( 'label' => __( 'Last used', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( Format::ago( isset( $r['last_used_at'] ) ? $r['last_used_at'] : '' ) ); } ),
						'status' => array( 'label' => '', 'render' => static function ( $r ) { return ! empty( $r['revoked_at'] ) ? View::badge( __( 'Revoked', 'llm-pulse' ), 'bad' ) : View::action_form( 'key_revoke', array( 'id' => $r['id'] ), __( 'Revoke', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button-link-delete', 'confirm' => __( 'Revoke this key? Integrations using it stop working.', 'llm-pulse' ) ) ); } ),
					),
					self::rows( $keys )
				);
			}
		);
		$this->section(
			__( 'Least privilege: a key only for this site', 'llm-pulse' ),
			static function () {
				echo '<p>' . esc_html__( 'Create a read and write key limited to this site\'s project and switch WordPress to it. If this site were ever compromised, your other projects stay out of reach.', 'llm-pulse' ) . '</p>';
				View::form_start( 'key_create', array( 'id' => 'llmpulse-key-create' ) );
				/* translators: %s: host. */
				View::field( __( 'Key name', 'llm-pulse' ), '<input type="text" name="name" class="regular-text" value="' . esc_attr( sprintf( __( 'WordPress: %s', 'llm-pulse' ), Url::site_host() ) ) . '" />' );
				echo '<label><input type="checkbox" name="switch" value="1" checked /> ' . esc_html__( 'Use the new key on this site', 'llm-pulse' ) . '</label><br>';
				echo '<label><input type="checkbox" name="revoke_old" value="1" /> ' . esc_html__( 'Revoke the key used until now', 'llm-pulse' ) . '</label>';
				View::form_end( __( 'Create project key', 'llm-pulse' ) );
			}
		);
	}

	/**
	 * Invites a teammate.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function invite( array $post ) {
		$email = sanitize_email( Actions::text( $post, 'email' ) );
		$body  = array(
			'email'           => $email,
			'permission_role' => in_array( Actions::text( $post, 'permission_role' ), array( 'view_only', 'full_access' ), true ) ? Actions::text( $post, 'permission_role' ) : 'view_only',
		);
		if ( ! empty( $post['all_projects'] ) ) {
			$body['all_projects'] = true;
		} else {
			$body['project_ids'] = array( Api::pid() );
		}
		Api::post( '/team_invitations', $body );
		/* translators: %s: email. */
		Notices::flash( 'success', sprintf( __( 'Invitation sent to %s.', 'llm-pulse' ), $email ) );
		return null;
	}

	/**
	 * Revokes an invitation.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function revoke_invite( array $post ) {
		Api::delete( '/team_invitations/' . Actions::int( $post, 'id' ) );
		Notices::flash( 'success', __( 'Invitation revoked.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Removes a member.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function remove_member( array $post ) {
		Api::delete( '/team_members/' . Actions::int( $post, 'id' ) );
		Notices::flash( 'success', __( 'Member removed.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Creates a key limited to this project; optionally switches to it.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function create_key( array $post ) {
		$old    = Settings::api_key();
		$result = Api::post(
			'/api_keys',
			array(
				'name'        => Actions::text( $post, 'name' ),
				'scope'       => 'read_write',
				'project_ids' => array( Api::pid() ),
			)
		);
		$token = isset( $result['token'] ) ? (string) $result['token'] : '';
		if ( ! $token ) {
			throw new ApiError( 'ERR_UNEXPECTED_RESPONSE' );
		}
		if ( ! empty( $post['switch'] ) && ! Settings::key_from_constant() ) {
			$client = new Client( $token, 'rest' );
			$client->get( '/ping', array( 'project_id' => Api::pid() ) );
			Settings::set_api_key( $token );
			Api::bump();
			if ( ! empty( $post['revoke_old'] ) && $old ) {
				$old_client = new Client( $old, 'rest' );
				$keys       = $old_client->get( '/api_keys', array( 'per_page' => 100 ) );
				foreach ( isset( $keys['data'] ) ? $keys['data'] : array() as $k ) {
					if ( empty( $k['revoked_at'] ) && 0 === strpos( $old, (string) $k['prefix'] ) && 0 !== strpos( $token, (string) $k['prefix'] ) ) {
						// Revoked with the old, account-wide key: a project key cannot manage keys.
						try {
							$old_client->delete( '/api_keys/' . (int) $k['id'] );
						} catch ( ApiError $e ) {
							Notices::flash_error( $e );
						}
						break;
					}
				}
			}
			/* translators: %s: masked key. */
			Notices::flash( 'success', sprintf( __( 'This site now uses %s, limited to its project.', 'llm-pulse' ), Crypto::mask( $token ) ) );
			return View::page_url( 'account', array( 'tab' => 'keys' ) );
		}
		// Sealed like the stored key: a full API key never sits in the database in clear text.
		set_transient( 'llmpulse_new_key_' . get_current_user_id(), Crypto::encrypt( $token ), 5 * MINUTE_IN_SECONDS );
		return View::page_url( 'account', array( 'tab' => 'keys' ) );
	}

	/**
	 * Revokes a key.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function revoke_key( array $post ) {
		Api::delete( '/api_keys/' . Actions::int( $post, 'id' ) );
		Notices::flash( 'success', __( 'Key revoked.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Label of a tracking frequency (daily, weekly, monthly) or quota period (day, week, month).
	 *
	 * @param string $period Frequency or period.
	 * @return string
	 */
	private static function period_label( $period ) {
		$daily   = __( 'Daily', 'llm-pulse' );
		$weekly  = __( 'Weekly', 'llm-pulse' );
		$monthly = __( 'Monthly', 'llm-pulse' );
		$labels  = array(
			'day'     => $daily,
			'daily'   => $daily,
			'week'    => $weekly,
			'weekly'  => $weekly,
			'month'   => $monthly,
			'monthly' => $monthly,
		);
		return isset( $labels[ $period ] ) ? $labels[ $period ] : $period;
	}

	/**
	 * Access of a team member or invitation: the account role's name, or the shared role.
	 *
	 * @param array $row Member or invitation.
	 * @return string
	 */
	private static function access_label( array $row ) {
		if ( ! empty( $row['account_role']['name'] ) ) {
			return (string) $row['account_role']['name'];
		}
		return I18n::status( isset( $row['permission_role'] ) ? (string) $row['permission_role'] : '' );
	}
}
