<?php
/**
 * Settings: general preferences, Brand Book and owned media profiles, content
 * automation, tracking and log drain, notifications (webhooks, email, digest)
 * and advanced tools.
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
use LLMPulse\Notifications\Digest;
use LLMPulse\Rest\Webhooks;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Crypto;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;
use LLMPulse\Tracking\Drain;

defined( 'ABSPATH' ) || exit;

/**
 * Settings page.
 */
final class SettingsPage extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'settings';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Settings', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function capability() {
		return Capabilities::MANAGE;
	}

	/** @inheritDoc */
	public function tabs() {
		if ( ! Settings::is_connected() ) {
			return self::local_tabs();
		}
		return array(
			'general'       => __( 'General', 'llm-pulse' ),
			'brand'         => __( 'Brand', 'llm-pulse' ),
			'content'       => __( 'Content', 'llm-pulse' ),
			'tracking'      => __( 'Tracking', 'llm-pulse' ),
			'notifications' => __( 'Notifications', 'llm-pulse' ),
			'advanced'      => __( 'Advanced', 'llm-pulse' ),
		);
	}

	/**
	 * Tabs that only hold settings of this site, usable without a connection.
	 *
	 * @return array
	 */
	private static function local_tabs() {
		return array(
			'tracking' => __( 'Tracking', 'llm-pulse' ),
			'advanced' => __( 'Advanced', 'llm-pulse' ),
		);
	}

	/** @inheritDoc */
	public function needs_connection() {
		return ! array_key_exists( $this->current_tab(), self::local_tabs() );
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/project_settings' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$m = Capabilities::MANAGE;
		return array(
			'settings_save'      => array( $m, array( __CLASS__, 'save' ), array( 'drain_url' => 'url' ) ),
			'brand_save'         => array( $m, array( __CLASS__, 'brand_save' ) ),
			'owned_media_save'   => array( $m, array( __CLASS__, 'owned_media_save' ), array( 'youtube_channel_url' => 'url', 'instagram_profile_url' => 'url', 'facebook_page_url' => 'url', 'tiktok_profile_url' => 'url', 'linkedin_company_url' => 'url', 'app_store_url' => 'url', 'google_play_url' => 'url' ) ),
			'webhooks_save'      => array( $m, array( __CLASS__, 'webhooks_save' ) ),
			'webhook_test'       => array( $m, array( __CLASS__, 'webhook_test' ) ),
			'webhook_delete'     => array( $m, array( __CLASS__, 'webhook_delete' ) ),
			'digest_send'        => array( $m, array( __CLASS__, 'digest_send' ) ),
			'cache_clear'        => array( $m, array( __CLASS__, 'cache_clear' ) ),
			'project_delete'     => array( $m, array( __CLASS__, 'project_delete' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		$tab = $this->current_tab();
		switch ( $tab ) {
			case 'brand':
				$this->brand();
				return;
			case 'notifications':
				$this->notifications();
				return;
			case 'advanced':
				$this->advanced();
				return;
		}
		$this->section(
			'',
			function () use ( $tab ) {
				View::form_start( 'settings_save', array( 'id' => 'llmpulse-settings-' . $tab ) );
				echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
				$s = Settings::all();
				if ( 'general' === $tab ) {
					View::field( __( 'Default period', 'llm-pulse' ), View::select( 'default_range', array( 7 => __( 'Last 7 days', 'llm-pulse' ), 30 => __( 'Last 30 days', 'llm-pulse' ), 90 => __( 'Last 90 days', 'llm-pulse' ), 365 => __( 'Last 12 months', 'llm-pulse' ) ), (string) $s['default_range'] ) );
					View::field( __( 'Default prompt focus', 'llm-pulse' ), View::select( 'default_brand_kind', I18n::brand_kinds(), $s['default_brand_kind'] ), __( 'Non-brand prompts give the fairest comparison with competitors.', 'llm-pulse' ) );
					View::field( __( 'Keep reports cached for (hours)', 'llm-pulse' ), '<input type="number" name="cache_hours" min="1" max="48" class="small-text" value="' . esc_attr( (int) round( $s['cache_ttl'] / HOUR_IN_SECONDS ) ) . '" />' );
					$types = '';
					foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
						if ( 'attachment' === $type->name ) {
							continue;
						}
						$types .= '<label style="margin-right:12px"><input type="checkbox" name="post_types[]" value="' . esc_attr( $type->name ) . '"' . checked( in_array( $type->name, (array) $s['post_types'], true ), true, false ) . ' /> ' . esc_html( $type->labels->name ) . '</label>';
					}
					View::field( __( 'Content types with AI insights', 'llm-pulse' ), $types );
					foreach ( array(
						'admin_bar'        => __( 'Show AI visibility in the admin bar', 'llm-pulse' ),
						'dashboard_widget' => __( 'Show the Dashboard widget', 'llm-pulse' ),
						'public_blocks'    => __( 'Show LLM Pulse blocks and shortcodes on the site (public data)', 'llm-pulse' ),
						'woocommerce'      => __( 'WooCommerce integration (product optimization, AI orders)', 'llm-pulse' ),
					) as $key => $label ) {
						echo '<p><label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1"' . checked( ! empty( $s[ $key ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
					}
				} elseif ( 'content' === $tab ) {
					echo '<p><label><input type="checkbox" name="citation_sync" value="1"' . checked( ! empty( $s['citation_sync'] ), true, false ) . ' /> ' . esc_html__( 'Sync AI citations of your pages every day (Posts and Pages columns, editor sidebar)', 'llm-pulse' ) . '</label></p>';
					echo '<p><label><input type="checkbox" name="auto_import_tasks" value="1"' . checked( ! empty( $s['auto_import_tasks'] ), true, false ) . ' /> ' . esc_html__( 'Create a WordPress draft automatically when a GEO Writer article finishes (needs notifications)', 'llm-pulse' ) . '</label></p>';
					echo '<h3>' . esc_html__( 'Mark these WordPress events on the LLM Pulse timeline', 'llm-pulse' ) . '</h3>';
					$labels = array(
						'publish'     => __( 'Content published', 'llm-pulse' ),
						'update'      => __( 'Published content updated (once a day per page)', 'llm-pulse' ),
						'theme'       => __( 'Theme switched', 'llm-pulse' ),
						'plugins'     => __( 'Plugins activated or deactivated', 'llm-pulse' ),
						'woocommerce' => __( 'Products optimized for AI', 'llm-pulse' ),
						'llms_txt'    => __( 'llms.txt changed', 'llm-pulse' ),
					);
					foreach ( $labels as $key => $label ) {
						echo '<p><label><input type="checkbox" name="auto_annotations[' . esc_attr( $key ) . ']" value="1"' . checked( ! empty( $s['auto_annotations'][ $key ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
					}
				} elseif ( 'tracking' === $tab ) {
					echo '<p><label><input type="checkbox" name="bot_tracking" value="1"' . checked( ! empty( $s['bot_tracking'] ), true, false ) . ' /> ' . esc_html__( 'Log AI crawler visits (GPTBot, ClaudeBot, PerplexityBot...). No IP addresses are stored.', 'llm-pulse' ) . '</label></p>';
					echo '<p><label><input type="checkbox" name="referral_tracking" value="1"' . checked( ! empty( $s['referral_tracking'] ), true, false ) . ' /> ' . esc_html__( 'Count visits that come from AI assistants (ChatGPT, Perplexity, Gemini...) and attribute WooCommerce orders. No personal data.', 'llm-pulse' ) . '</label></p>';
					View::field( __( 'Keep logs for (days)', 'llm-pulse' ), '<input type="number" name="tracking_retention" min="7" max="730" class="small-text" value="' . esc_attr( (int) $s['tracking_retention'] ) . '" />' );
					View::field( __( 'LLM Pulse log drain ingest URL (optional)', 'llm-pulse' ), '<input type="url" name="drain_url" class="large-text code" value="' . esc_attr( $s['drain_url'] ) . '" placeholder="https://llmpulse.ai/ingest/agent_logs/…" />', __( 'Forwards AI crawler hits to LLM Pulse Agent Analytics every 5 minutes as newline-delimited JSON (timestamp, user agent, path, host, status).', 'llm-pulse' ) );
					$last = Drain::last();
					if ( ! empty( $last['time'] ) ) {
						/* translators: 1: time ago, 2: status, 3: count. */
						echo '<p class="description">' . esc_html( sprintf( _n( 'Last delivery %1$s: HTTP %2$s, %3$s hit.', 'Last delivery %1$s: HTTP %2$s, %3$s hits.', isset( $last['count'] ) ? (int) $last['count'] : 0, 'llm-pulse' ), Format::ago( $last['time'] ), $last['status'], number_format_i18n( isset( $last['count'] ) ? (int) $last['count'] : 0 ) ) ) . '</p>';
					}
				}
				View::form_end( __( 'Save settings', 'llm-pulse' ) );
			}
		);
	}

	/**
	 * Brand Book and owned media.
	 */
	private function brand() {
		$p = Api::get( '/dimensions/projects/' . Api::pid() );
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Brand Book', 'llm-pulse' ),
			static function () use ( $p ) {
				echo '<p class="description">' . esc_html__( 'GEO Writer and Recommendations use this to write in your voice and for your audience.', 'llm-pulse' ) . '</p>';
				View::form_start( 'brand_save', array( 'id' => 'llmpulse-brand' ) );
				$text = static function ( $name, $label, $value, $rows = 0 ) {
					View::field( $label, $rows ? '<textarea name="' . esc_attr( $name ) . '" rows="' . (int) $rows . '" class="large-text">' . esc_textarea( (string) $value ) . '</textarea>' : '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="large-text" />' );
				};
				$text( 'name', __( 'Project name', 'llm-pulse' ), isset( $p['name'] ) ? $p['name'] : '' );
				$text( 'brand_name', __( 'Brand name', 'llm-pulse' ), isset( $p['brand_name'] ) ? $p['brand_name'] : '' );
				$text( 'description', __( 'Description', 'llm-pulse' ), isset( $p['description'] ) ? $p['description'] : '', 3 );
				$text( 'target_audience', __( 'Target audience', 'llm-pulse' ), isset( $p['target_audience'] ) ? $p['target_audience'] : '', 2 );
				$text( 'brand_voice', __( 'Brand voice', 'llm-pulse' ), isset( $p['brand_voice'] ) ? $p['brand_voice'] : '', 2 );
				$text( 'goals', __( 'Goals in AI answers', 'llm-pulse' ), isset( $p['goals'] ) ? $p['goals'] : '', 2 );
				$text( 'primary_products', __( 'Main products or services (one per line)', 'llm-pulse' ), implode( "\n", isset( $p['primary_products'] ) ? (array) $p['primary_products'] : array() ), 2 );
				$text( 'matching_names', __( 'Other names of your brand (comma separated)', 'llm-pulse' ), implode( ', ', isset( $p['matching_names'] ) ? (array) $p['matching_names'] : array() ) );
				$domains = implode( "\n", isset( $p['additional_owned_domains'] ) ? (array) $p['additional_owned_domains'] : array() );
				$text( 'additional_owned_domains', __( 'Other domains you own (one per line)', 'llm-pulse' ), $domains, 2 );
				// What the form showed: the domains are sent only when edited (see brand_save()).
				echo '<input type="hidden" name="additional_owned_domains_was" value="' . esc_attr( $domains ) . '" />';
				View::form_end( __( 'Save Brand Book', 'llm-pulse' ) );
			}
		);
		$this->section(
			__( 'Your profiles on other platforms', 'llm-pulse' ),
			static function () {
				$om       = Api::get( '/projects/' . Api::pid() . '/owned_media' );
				$settings = isset( $om['settings'] ) ? $om['settings'] : array();
				echo '<p class="description">' . esc_html__( 'LLM Pulse separates citations of your own channels from everyone else\'s.', 'llm-pulse' ) . '</p>';
				View::form_start( 'owned_media_save', array( 'id' => 'llmpulse-owned-media' ) );
				$fields = array(
					'youtube_channel_url'   => 'YouTube',
					'instagram_profile_url' => 'Instagram',
					'facebook_page_url'     => 'Facebook',
					'tiktok_profile_url'    => 'TikTok',
					'linkedin_company_url'  => 'LinkedIn',
					'app_store_url'         => 'App Store',
					'google_play_url'       => 'Google Play',
				);
				foreach ( $fields as $key => $label ) {
					View::field( $label, '<input type="url" name="' . esc_attr( $key ) . '" class="large-text" value="' . esc_attr( isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '' ) . '" />' );
				}
				View::field( __( 'Your subreddits (comma separated)', 'llm-pulse' ), '<input type="text" name="reddit_subreddits" class="large-text" value="' . esc_attr( implode( ', ', isset( $settings['reddit_subreddits'] ) ? (array) $settings['reddit_subreddits'] : array() ) ) . '" />' );
				View::field( __( 'Your Reddit usernames (comma separated)', 'llm-pulse' ), '<input type="text" name="reddit_usernames" class="large-text" value="' . esc_attr( implode( ', ', isset( $settings['reddit_usernames'] ) ? (array) $settings['reddit_usernames'] : array() ) ) . '" />' );
				View::form_end( __( 'Save profiles', 'llm-pulse' ) );
			}
		);
		echo '</div>';
	}

	/**
	 * Webhooks, email alerts and digest.
	 */
	private function notifications() {
		$https = 'https' === wp_parse_url( Webhooks::target_url(), PHP_URL_SCHEME );
		$this->section(
			__( 'Real-time events from LLM Pulse', 'llm-pulse' ),
			static function () use ( $https ) {
				if ( ! $https ) {
					echo '<div class="llmpulse-error llmpulse-error--warning"><p>' . esc_html__( 'LLM Pulse only delivers events to public HTTPS addresses. This site is not on HTTPS, so subscriptions may be refused.', 'llm-pulse' ) . '</p></div>';
				}
				/* translators: %s: URL. */
				echo '<p>' . esc_html( sprintf( __( 'Events are signed and delivered to %s. Only deliveries signed with this site\'s secrets are accepted.', 'llm-pulse' ), Webhooks::target_url() ) ) . '</p>';
				$remote = Api::fresh( '/webhooks', array( 'project_id' => Api::pid(), 'per_page' => 100 ) );
				$active = array();
				$local  = Webhooks::local();
				foreach ( self::rows( $remote ) as $w ) {
					if ( isset( $local[ $w['id'] ] ) || $w['target_url'] === Webhooks::target_url() ) {
						$active[ $w['event_type'] ] = $w;
					}
				}
				$alerts = (array) Settings::get( 'email_alerts', array() );
				View::form_start( 'webhooks_save', array( 'id' => 'llmpulse-webhooks' ) );
				echo '<table class="widefat striped llmpulse-table"><thead><tr><th>' . esc_html__( 'Event', 'llm-pulse' ) . '</th><th>' . esc_html__( 'Receive in WordPress', 'llm-pulse' ) . '</th><th>' . esc_html__( 'Also email me', 'llm-pulse' ) . '</th><th>' . esc_html__( 'Status', 'llm-pulse' ) . '</th></tr></thead><tbody>';
				foreach ( I18n::webhook_events() as $event => $label ) {
					$sub = isset( $active[ $event ] ) ? $active[ $event ] : null;
					echo '<tr data-event="' . esc_attr( $event ) . '"><td><strong>' . esc_html( $label ) . '</strong><br><code>' . esc_html( $event ) . '</code></td>';
					echo '<td><input type="checkbox" name="events[]" value="' . esc_attr( $event ) . '"' . checked( (bool) $sub, true, false ) . ' aria-label="' . esc_attr( $label ) . '" /></td>';
					echo '<td><input type="checkbox" name="email_alerts[]" value="' . esc_attr( $event ) . '"' . checked( ! empty( $alerts[ $event ] ), true, false ) . ' /></td><td>';
					if ( $sub ) {
						if ( ! empty( $sub['disabled'] ) ) {
							View::render_badge( __( 'Disabled', 'llm-pulse' ), 'bad' );
						} else {
							View::render_badge( __( 'Active', 'llm-pulse' ), 'good' );
						}
						if ( ! empty( $sub['failure_count'] ) ) {
							/* translators: %d: failures. */
							echo ' <small>' . esc_html( sprintf( _n( '%d failed delivery', '%d failed deliveries', (int) $sub['failure_count'], 'llm-pulse' ), (int) $sub['failure_count'] ) ) . '</small>';
						}
					}
					echo '</td></tr>';
				}
				echo '</tbody></table>';
				View::form_end( __( 'Save notifications', 'llm-pulse' ) );
				echo '<h3>' . esc_html__( 'Try it', 'llm-pulse' ) . '</h3>';
				View::render_action_form(
					'webhook_test',
					array(),
					__( 'Load a sample event into Activity', 'llm-pulse' ),
					array(
						'inline' => true,
						'inner'  => static function () {
							View::render_select( 'event', I18n::webhook_events(), 'mention.created' );
							echo ' ';
						},
					)
				);
				$others = array_filter(
					self::rows( $remote ),
					static function ( $w ) use ( $local ) {
						return ! isset( $local[ $w['id'] ] ) && $w['target_url'] !== Webhooks::target_url();
					}
				);
				if ( $others ) {
					echo '<h3>' . esc_html__( 'Other subscriptions of this project', 'llm-pulse' ) . '</h3>';
					View::table(
						array(
							'event'  => array( 'label' => __( 'Event', 'llm-pulse' ), 'render' => static function ( $w ) { return '<code>' . esc_html( $w['event_type'] ) . '</code>'; } ),
							'target' => array( 'label' => __( 'Target', 'llm-pulse' ), 'render' => static function ( $w ) { return esc_html( $w['target_url'] ); } ),
							'del'    => array( 'label' => '', 'render' => static function ( $w ) { return View::action_form( 'webhook_delete', array( 'id' => $w['id'] ), __( 'Delete', 'llm-pulse' ), array( 'inline' => true, 'class' => 'button-link-delete', 'confirm' => __( 'Delete this subscription?', 'llm-pulse' ) ) ); } ),
						),
						array_values( $others )
					);
				}
			}
		);
		$this->section(
			__( 'Weekly email digest', 'llm-pulse' ),
			static function () {
				View::form_start( 'settings_save', array( 'id' => 'llmpulse-digest' ) );
				echo '<input type="hidden" name="tab" value="digest" />';
				echo '<p><label><input type="checkbox" name="digest_enabled" value="1"' . checked( (bool) Settings::get( 'digest_enabled' ), true, false ) . ' /> ' . esc_html__( 'Email a summary of AI visibility every week', 'llm-pulse' ) . '</label></p>';
				View::field( __( 'Recipients (comma separated, default: site admin email)', 'llm-pulse' ), '<input type="text" name="digest_recipients" class="large-text" value="' . esc_attr( (string) Settings::get( 'digest_recipients' ) ) . '" />' );
				View::form_end( __( 'Save', 'llm-pulse' ), 'button' );
				View::render_action_form( 'digest_send', array(), __( 'Send the digest now', 'llm-pulse' ) );
			}
		);
	}

	/**
	 * Advanced tools.
	 */
	private function advanced() {
		$this->section(
			__( 'Connection', 'llm-pulse' ),
			static function () {
				echo '<dl class="llmpulse-dl">';
				echo '<dt>' . esc_html__( 'Method', 'llm-pulse' ) . '</dt><dd>' . esc_html( Api::is_mcp() ? __( 'Signed in with LLM Pulse (OAuth, MCP)', 'llm-pulse' ) : __( 'API key (REST)', 'llm-pulse' ) ) . '</dd>';
				if ( Settings::api_key() && ! Api::is_mcp() ) {
					echo '<dt>' . esc_html__( 'Key', 'llm-pulse' ) . '</dt><dd><code>' . esc_html( Crypto::mask( Settings::api_key() ) ) . '</code>' . ( Settings::key_from_constant() ? ' ' . esc_html__( '(wp-config.php)', 'llm-pulse' ) : '' ) . '</dd>';
				}
				echo '<dt>' . esc_html__( 'Project', 'llm-pulse' ) . '</dt><dd>' . esc_html( Settings::project_id() . ' · ' . Settings::get( 'project_name' ) ) . '</dd>';
				echo '<dt>' . esc_html__( 'API', 'llm-pulse' ) . '</dt><dd><code>' . esc_html( Settings::api_base() ) . '</code></dd>';
				echo '</dl>';
				echo '<p><a class="button" href="' . esc_url( View::page_url( 'setup' ) ) . '">' . esc_html__( 'Change connection', 'llm-pulse' ) . '</a> ';
				View::render_action_form( 'cache_clear', array(), __( 'Clear cached data', 'llm-pulse' ), array( 'inline' => true ) );
				echo '</p>';
			}
		);
		$this->section(
			__( 'Recent requests to LLM Pulse', 'llm-pulse' ),
			static function () {
				View::table(
					array(
						'time'   => array( 'label' => __( 'When', 'llm-pulse' ), 'render' => static function ( $r ) { return esc_html( Format::ago( $r['time'] ) ); } ),
						'call'   => array( 'label' => __( 'Request', 'llm-pulse' ), 'render' => static function ( $r ) { return '<code>' . esc_html( $r['method'] . ' ' . $r['path'] ) . '</code>'; } ),
						'status' => array( 'label' => __( 'Status', 'llm-pulse' ), 'render' => static function ( $r ) { return View::badge( (string) $r['status'] . ( $r['error'] ? ' ' . $r['error'] : '' ), $r['status'] >= 200 && $r['status'] < 300 ? 'good' : 'bad' ); } ),
						'ms'     => array( 'label' => __( 'Time (ms)', 'llm-pulse' ), 'numeric' => true ),
						'id'     => array( 'label' => __( 'Request ID', 'llm-pulse' ), 'render' => static function ( $r ) { return '<code>' . esc_html( $r['request_id'] ) . '</code>'; } ),
					),
					Client::recent_requests(),
					array( 'empty' => __( 'No requests yet.', 'llm-pulse' ) )
				);
			}
		);
		if ( Settings::is_connected() && ! Api::is_mcp() ) {
			$this->section(
				__( 'Danger zone', 'llm-pulse' ),
				static function () {
					echo '<p>' . esc_html__( 'Delete the LLM Pulse project of this site, with all its prompts, answers and history. This cannot be undone.', 'llm-pulse' ) . '</p>';
					View::form_start( 'project_delete', array( 'id' => 'llmpulse-project-delete', 'confirm' => __( 'Delete the project in LLM Pulse for good?', 'llm-pulse' ) ) );
					/* translators: %s: project name. */
					View::field( sprintf( __( 'Type "%s" to confirm', 'llm-pulse' ), Settings::get( 'project_name' ) ), '<input type="text" name="confirm_name" class="regular-text" autocomplete="off" />' );
					View::form_end( __( 'Delete project', 'llm-pulse' ), 'button button-link-delete' );
				}
			);
		}
	}

	/**
	 * Saves preferences of a tab.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save( array $post ) {
		$tab    = sanitize_key( Actions::text( $post, 'tab' ) );
		$update = array();
		$bool   = static function ( $key ) use ( $post ) {
			return ! empty( $post[ $key ] );
		};
		if ( 'general' === $tab ) {
			$update['default_range']      = in_array( (int) Actions::text( $post, 'default_range' ), array( 7, 30, 90, 365 ), true ) ? (int) Actions::text( $post, 'default_range' ) : 30;
			$kind                         = Actions::text( $post, 'default_brand_kind' );
			$update['default_brand_kind'] = array_key_exists( $kind, I18n::brand_kinds() ) ? $kind : 'non_brand';
			$update['cache_ttl']          = max( 1, min( 48, Actions::int( $post, 'cache_hours' ) ) ) * HOUR_IN_SECONDS;
			$update['post_types']         = array_values( array_filter( array_map( 'sanitize_key', isset( $post['post_types'] ) ? (array) $post['post_types'] : array() ), 'post_type_exists' ) );
			foreach ( array( 'admin_bar', 'dashboard_widget', 'public_blocks', 'woocommerce' ) as $k ) {
				$update[ $k ] = $bool( $k );
			}
		} elseif ( 'content' === $tab ) {
			$update['citation_sync']     = $bool( 'citation_sync' );
			$update['auto_import_tasks'] = $bool( 'auto_import_tasks' );
			$auto                        = array();
			foreach ( array( 'publish', 'update', 'theme', 'plugins', 'woocommerce', 'llms_txt' ) as $k ) {
				$auto[ $k ] = ! empty( $post['auto_annotations'][ $k ] );
			}
			$update['auto_annotations'] = $auto;
		} elseif ( 'tracking' === $tab ) {
			$update['bot_tracking']       = $bool( 'bot_tracking' );
			$update['referral_tracking']  = $bool( 'referral_tracking' );
			$update['tracking_retention'] = max( 7, min( 730, Actions::int( $post, 'tracking_retention' ) ) );
			$drain                        = esc_url_raw( trim( isset( $post['drain_url'] ) ? (string) $post['drain_url'] : '' ) );
			if ( '' !== $drain && ! Drain::valid_url( $drain ) ) {
				Notices::flash( 'error', __( 'The log drain URL must be an HTTPS address.', 'llm-pulse' ) );
				$drain = Settings::get( 'drain_url', '' );
			}
			$update['drain_url'] = $drain;
		} elseif ( 'digest' === $tab ) {
			$update['digest_enabled']    = $bool( 'digest_enabled' );
			$update['digest_recipients'] = implode( ', ', array_filter( array_map( 'sanitize_email', explode( ',', Actions::text( $post, 'digest_recipients' ) ) ), 'is_email' ) );
		}
		Settings::update( $update );
		Notices::flash( 'success', __( 'Settings saved.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Saves the Brand Book.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function brand_save( array $post ) {
		$body = array();
		foreach ( array( 'name', 'brand_name' ) as $k ) {
			$body[ $k ] = Actions::text( $post, $k );
		}
		foreach ( array( 'description', 'target_audience', 'brand_voice', 'goals' ) as $k ) {
			$body[ $k ] = Actions::textarea( $post, $k );
		}
		// The API stores products as a list (full replacement).
		$body['primary_products'] = array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', Actions::textarea( $post, 'primary_products' ) ) ) ) );
		$body['matching_names'] = array_values( array_filter( array_map( 'trim', explode( ',', Actions::text( $post, 'matching_names' ) ) ) ) );
		// LLM Pulse refuses the whole save when anyone but the account owner sends
		// additional_owned_domains, even unchanged: send them only when edited.
		$domains = array_values( array_map( 'strtolower', Actions::lines( $post, 'additional_owned_domains' ) ) );
		$was     = array_values( array_map( 'strtolower', Actions::lines( $post, 'additional_owned_domains_was' ) ) );
		sort( $was );
		$sorted = $domains;
		sort( $sorted );
		if ( ! isset( $post['additional_owned_domains_was'] ) || $sorted !== $was ) {
			$body['additional_owned_domains'] = $domains;
		}
		$body = array_filter(
			$body,
			static function ( $v ) {
				return '' !== $v;
			}
		);
		Api::patch( '/projects/' . Api::pid(), $body );
		if ( ! empty( $body['brand_name'] ) || ! empty( $body['name'] ) ) {
			Settings::update( array( 'project_name' => ! empty( $body['brand_name'] ) ? $body['brand_name'] : $body['name'] ) );
		}
		Notices::flash( 'success', __( 'Brand Book saved in LLM Pulse.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Saves owned media profiles.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function owned_media_save( array $post ) {
		$body = array();
		foreach ( array( 'youtube_channel_url', 'instagram_profile_url', 'facebook_page_url', 'tiktok_profile_url', 'linkedin_company_url', 'app_store_url', 'google_play_url' ) as $k ) {
			$body[ $k ] = esc_url_raw( isset( $post[ $k ] ) ? (string) $post[ $k ] : '' );
		}
		foreach ( array( 'reddit_subreddits', 'reddit_usernames' ) as $k ) {
			$body[ $k ] = array_values( array_filter( array_map( 'trim', explode( ',', Actions::text( $post, $k ) ) ) ) );
		}
		$result = Api::patch( '/projects/' . Api::pid() . '/owned_media', $body );
		\LLMPulse\Seo\Toolkit\Toolkit::refresh_same_as( true );
		$updated = isset( $result['updated_fields'] ) ? count( (array) $result['updated_fields'] ) : 0;
		/* translators: %d: fields. */
		Notices::flash( 'success', sprintf( _n( 'Profiles saved (%d field updated).', 'Profiles saved (%d fields updated).', $updated, 'llm-pulse' ), $updated ) );
		return null;
	}

	/**
	 * Syncs webhook subscriptions with the chosen events.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function webhooks_save( array $post ) {
		$wanted = array_values( array_intersect( isset( $post['events'] ) ? array_map( 'sanitize_text_field', (array) $post['events'] ) : array(), array_keys( I18n::webhook_events() ) ) );
		$alerts = array();
		foreach ( isset( $post['email_alerts'] ) ? array_map( 'sanitize_text_field', (array) $post['email_alerts'] ) : array() as $e ) {
			if ( array_key_exists( $e, I18n::webhook_events() ) ) {
				$alerts[ $e ] = true;
			}
		}
		Settings::update( array( 'email_alerts' => $alerts ) );
		$local  = Webhooks::local();
		$remote = array();
		foreach ( self::rows( Api::fresh( '/webhooks', array( 'project_id' => Api::pid(), 'per_page' => 100 ) ) ) as $w ) {
			$remote[ (int) $w['id'] ] = true;
		}
		$have   = array();
		$errors = 0;
		foreach ( $local as $id => $sub ) {
			if ( isset( $remote[ (int) $id ] ) ) {
				$have[ $sub['event'] ] = (int) $id;
				continue;
			}
			// Deleted in LLM Pulse, or of a previous project: forget it so the event can be subscribed again.
			try {
				Webhooks::unsubscribe( (int) $id );
			} catch ( ApiError $e ) {
				++$errors;
				Notices::flash_error( $e );
			}
		}
		foreach ( $wanted as $event ) {
			if ( ! isset( $have[ $event ] ) ) {
				try {
					Webhooks::subscribe( $event );
				} catch ( ApiError $e ) {
					++$errors;
					Notices::flash_error( $e );
				}
			}
		}
		foreach ( $have as $event => $id ) {
			if ( ! in_array( $event, $wanted, true ) ) {
				try {
					Webhooks::unsubscribe( $id );
				} catch ( ApiError $e ) {
					++$errors;
					Notices::flash_error( $e );
				}
			}
		}
		if ( ! $errors ) {
			Notices::flash( 'success', __( 'Notifications saved.', 'llm-pulse' ) );
		}
		return null;
	}

	/**
	 * Feeds a sample event through the local handler.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function webhook_test( array $post ) {
		$event = Actions::text( $post, 'event' );
		if ( ! array_key_exists( $event, I18n::webhook_events() ) ) {
			return null;
		}
		$sample  = Api::fresh( '/webhooks/sample/' . rawurlencode( $event ) );
		$payload = isset( $sample['data'][0] ) ? $sample['data'][0] : array( 'event' => $event );
		Webhooks::store( $event, 'sample-' . wp_generate_password( 12, false ), $payload );
		Notices::flash( 'success', __( 'Sample event added to Activity.', 'llm-pulse' ), View::page_url( 'activity' ), __( 'Activity', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Deletes a subscription that is not this site's.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function webhook_delete( array $post ) {
		Webhooks::unsubscribe( Actions::int( $post, 'id' ) );
		Notices::flash( 'success', __( 'Subscription deleted.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Sends the digest now.
	 *
	 * @return null
	 */
	public static function digest_send() {
		if ( Digest::send( true ) ) {
			Notices::flash( 'success', __( 'Digest sent.', 'llm-pulse' ) );
		} else {
			Notices::flash( 'error', __( 'The digest could not be sent. Check that this site can send email.', 'llm-pulse' ) );
		}
		return null;
	}

	/**
	 * Clears caches.
	 *
	 * @return null
	 */
	public static function cache_clear() {
		Api::purge();
		Notices::flash( 'success', __( 'Cached data cleared.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Deletes the project in LLM Pulse (typed confirmation).
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function project_delete( array $post ) {
		if ( Actions::text( $post, 'confirm_name' ) !== (string) Settings::get( 'project_name' ) ) {
			Notices::flash( 'error', __( 'The name does not match. Nothing was deleted.', 'llm-pulse' ) );
			return View::page_url( 'settings', array( 'tab' => 'advanced' ) );
		}
		Api::delete( '/projects/' . Api::pid() );
		Settings::update( array( 'project_id' => 0, 'project_name' => '' ) );
		Api::purge();
		Notices::flash( 'success', __( 'The project was deleted in LLM Pulse.', 'llm-pulse' ) );
		return View::page_url( 'setup', array( 'step' => 'project' ) );
	}
}
