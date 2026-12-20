<?php
/**
 * The connection wizard.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Page;
use LLMPulse\Admin\Setup;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Crypto;
use LLMPulse\Support\Errors;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Setup wizard page.
 */
final class SetupPage extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'setup';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Connect LLM Pulse', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function capability() {
		return Capabilities::MANAGE;
	}

	/** @inheritDoc */
	public function needs_connection() {
		return false;
	}

	/** @inheritDoc */
	public function in_menu() {
		return false;
	}

	/** @inheritDoc */
	protected function content() {
		$step = $this->arg( 'step' );
		echo '<ol class="llmpulse-steps">';
		$current = 'draft' === $step || 'project' === $step ? 2 : 1;
		foreach ( array( 1 => __( 'Connect your account', 'llm-pulse' ), 2 => __( 'Choose or create the project', 'llm-pulse' ), 3 => __( 'See your AI visibility', 'llm-pulse' ) ) as $n => $label ) {
			echo '<li class="' . ( $n === $current ? 'is-current' : ( $n < $current ? 'is-done' : '' ) ) . '">' . esc_html( $label ) . '</li>';
		}
		echo '</ol>';

		if ( 'project' === $step && $this->has_credentials() ) {
			$this->project_step();
			return;
		}
		if ( 'draft' === $step && $this->has_credentials() ) {
			$this->draft_step();
			return;
		}
		$this->auth_step();
	}

	/**
	 * Whether a key or OAuth grant exists.
	 *
	 * @return bool
	 */
	private function has_credentials() {
		return null !== Settings::api_key() || \LLMPulse\Api\OAuth::has_grant();
	}

	/**
	 * Step 1: API key or OAuth sign-in.
	 */
	private function auth_step() {
		if ( Settings::is_connected() ) {
			$this->section(
				__( 'Connected', 'llm-pulse' ),
				function () {
					$mode = Api::is_mcp() ? __( 'Signed in with LLM Pulse (OAuth)', 'llm-pulse' ) : __( 'API key', 'llm-pulse' );
					echo '<p>' . esc_html(
						sprintf(
							/* translators: 1: project name, 2: connection method. */
							__( 'This site is connected to the project "%1$s" (%2$s).', 'llm-pulse' ),
							Settings::get( 'project_name' ),
							$mode
						)
					) . '</p>';
					if ( ! Api::is_mcp() && Settings::api_key() ) {
						/* translators: %s: masked API key. */
						echo '<p>' . esc_html( sprintf( __( 'Key in use: %s', 'llm-pulse' ), Crypto::mask( Settings::api_key() ) ) );
						if ( Settings::key_from_constant() ) {
							echo ' ';
							View::render_badge( __( 'from wp-config.php', 'llm-pulse' ), 'info' );
						}
						echo '</p>';
					}
					echo '<p><a class="button button-primary" href="' . esc_url( View::page_url( '' ) ) . '">' . esc_html__( 'Go to the overview', 'llm-pulse' ) . '</a> ';
					echo '<a class="button" href="' . esc_url( View::page_url( 'setup', array( 'step' => 'project' ) ) ) . '">' . esc_html__( 'Change project', 'llm-pulse' ) . '</a></p>';
					View::render_action_form( 'setup_disconnect', array(), __( 'Disconnect', 'llm-pulse' ), array( 'class' => 'button button-link-delete', 'confirm' => __( 'Disconnect LLM Pulse from this site? Your data stays in LLM Pulse.', 'llm-pulse' ) ) );
				}
			);
		}

		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Connect with an API key', 'llm-pulse' ),
			function () {
				echo '<p>' . esc_html__( 'Best for Scale plans and above: every feature, including CSV exports, API keys and store data.', 'llm-pulse' ) . '</p>';
				echo '<ol class="llmpulse-howto"><li>';
				echo wp_kses_post( sprintf( /* translators: %s: link to API keys page. */ __( 'Open %s in LLM Pulse.', 'llm-pulse' ), '<a href="' . esc_url( Settings::app_base() . '/app/api_keys' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'API keys', 'llm-pulse' ) . '</a>' ) );
				echo '</li><li>' . esc_html__( 'Create a read and write key (you can limit it to this site\'s project).', 'llm-pulse' ) . '</li><li>' . esc_html__( 'Paste it here.', 'llm-pulse' ) . '</li></ol>';
				View::form_start( 'setup_key', array( 'id' => 'llmpulse-setup-key' ) );
				if ( Settings::key_from_constant() ) {
					echo '<p>' . esc_html__( 'A key is defined in wp-config.php (LLMPULSE_API_KEY) and will be used.', 'llm-pulse' ) . '</p>';
				} else {
					View::field( __( 'API key', 'llm-pulse' ), '<input type="password" name="api_key" id="llmpulse-api-key" class="regular-text code" autocomplete="off" placeholder="llmpulse_…" required />', __( 'Stored encrypted. It never reaches the browser.', 'llm-pulse' ), 'llmpulse-api-key' );
				}
				View::form_end( __( 'Connect', 'llm-pulse' ) );
			},
			array( 'class' => 'llmpulse-card--setup' )
		);
		$this->section(
			__( 'Sign in with LLM Pulse', 'llm-pulse' ),
			function () {
				echo '<p>' . esc_html__( 'Works on every plan. You approve access in LLM Pulse and come back here; no key to copy.', 'llm-pulse' ) . '</p>';
				echo '<ul class="llmpulse-checklist"><li>' . esc_html__( 'Reports, prompts, answers, citations, GEO Writer, audits and more', 'llm-pulse' ) . '</li><li>' . esc_html__( 'Features of your plan only; you can upgrade any time', 'llm-pulse' ) . '</li><li>' . esc_html__( 'Revoke access whenever you want in LLM Pulse', 'llm-pulse' ) . '</li></ul>';
				View::render_action_form( 'setup_oauth', array(), __( 'Sign in with LLM Pulse', 'llm-pulse' ), array( 'class' => 'button button-primary button-hero', 'id' => 'llmpulse-oauth-form' ) );
				echo '<p class="description">' . esc_html__( 'No LLM Pulse account yet?', 'llm-pulse' ) . ' ';
				View::render_external( 'https://llmpulse.ai/?utm_source=wordpress&utm_medium=plugin', __( 'Start a free trial', 'llm-pulse' ) );
				echo '</p>';
			},
			array( 'class' => 'llmpulse-card--setup' )
		);
		echo '</div>';
	}

	/**
	 * Step 2: choose a project or create one.
	 */
	private function project_step() {
		$projects = array();
		$match    = null;
		try {
			$projects = Setup::projects( Api::client() );
			$match    = Setup::match_project( $projects );
		} catch ( ApiError $e ) {
			Errors::render( $e );
		}
		$this->section(
			__( 'Choose the project that tracks this site', 'llm-pulse' ),
			function () use ( $projects, $match ) {
				if ( ! $projects ) {
					View::empty_state( __( 'Your account has no projects yet. Create one below.', 'llm-pulse' ) );
					return;
				}
				View::form_start( 'setup_project', array( 'id' => 'llmpulse-choose-project' ) );
				echo '<div class="llmpulse-choices">';
				foreach ( $projects as $p ) {
					$checked = $match ? (int) $match['id'] === (int) $p['id'] : (int) Settings::project_id() === (int) $p['id'];
					echo '<label class="llmpulse-choice' . ( $match && (int) $match['id'] === (int) $p['id'] ? ' is-recommended' : '' ) . '">';
					echo '<input type="radio" name="project_id" value="' . esc_attr( $p['id'] ) . '"' . checked( $checked, true, false ) . ' />';
					echo '<strong>' . esc_html( ! empty( $p['brand_name'] ) ? $p['brand_name'] : $p['name'] ) . '</strong>';
					echo '<span>' . esc_html( ! empty( $p['url'] ) ? $p['url'] : '' ) . '</span>';
					$meta = array_filter( array( isset( $p['country'] ) ? I18n::country( $p['country'] ) : '', isset( $p['lang'] ) ? I18n::language( $p['lang'] ) : '' ) );
					if ( $meta ) {
						echo '<small>' . esc_html( implode( ' · ', $meta ) ) . '</small>';
					}
					if ( $match && (int) $match['id'] === (int) $p['id'] ) {
						View::render_badge( __( 'Matches this site', 'llm-pulse' ), 'good' );
					}
					if ( isset( $p['tracked'] ) && ! $p['tracked'] ) {
						View::render_badge( __( 'Not tracked', 'llm-pulse' ), 'warn' );
					}
					echo '</label>';
				}
				echo '</div>';
				View::form_end( __( 'Use this project', 'llm-pulse' ) );
			}
		);

		$country = I18n::site_country() ? I18n::site_country() : 'US';
		$lang    = I18n::site_language();
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Guided setup with AI suggestions', 'llm-pulse' ),
			function () use ( $country, $lang ) {
				echo '<p>' . esc_html__( 'LLM Pulse reads your site and suggests your brand details, the prompts your customers ask AI assistants and your competitors. You review each step.', 'llm-pulse' ) . '</p>';
				View::form_start( 'setup_draft_start', array( 'id' => 'llmpulse-draft-start' ) );
				echo '<input type="hidden" name="website_url" value="' . esc_attr( home_url( '/' ) ) . '" />';
				View::field( __( 'Main country', 'llm-pulse' ), '<input type="text" name="main_country" value="' . esc_attr( $country ) . '" maxlength="2" class="small-text" />' );
				View::field( __( 'Main language', 'llm-pulse' ), '<input type="text" name="main_language" value="' . esc_attr( $lang ) . '" maxlength="3" class="small-text" />' );
				View::form_end( __( 'Start guided setup', 'llm-pulse' ) );
			}
		);
		$this->section(
			__( 'Quick create', 'llm-pulse' ),
			function () use ( $country, $lang ) {
				View::form_start( 'setup_create', array( 'id' => 'llmpulse-quick-create' ) );
				$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
				View::field( __( 'Project name', 'llm-pulse' ), '<input type="text" name="name" value="' . esc_attr( $name ) . '" class="regular-text" required />' );
				View::field( __( 'Website', 'llm-pulse' ), '<input type="url" name="website_url" value="' . esc_attr( home_url( '/' ) ) . '" class="regular-text" required />' );
				View::field( __( 'Brand description', 'llm-pulse' ), '<textarea name="description" rows="2" class="large-text">' . esc_textarea( wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ) ) . '</textarea>' );
				echo '<div class="llmpulse-inline-fields">';
				View::field( __( 'Main country', 'llm-pulse' ), '<input type="text" name="main_country" value="' . esc_attr( $country ) . '" maxlength="2" class="small-text" required />' );
				View::field( __( 'Main language', 'llm-pulse' ), '<input type="text" name="main_language" value="' . esc_attr( $lang ) . '" maxlength="3" class="small-text" required />' );
				echo '</div>';
				View::field( __( 'First prompts (one per line, optional)', 'llm-pulse' ), '<textarea name="prompts" rows="3" class="large-text" placeholder="' . esc_attr__( 'best trail running shoes for beginners', 'llm-pulse' ) . '"></textarea>' );
				View::field( __( 'Competitor domains (one per line, optional)', 'llm-pulse' ), '<textarea name="competitors" rows="2" class="large-text" placeholder="competitor.com"></textarea>' );
				echo '<label><input type="checkbox" name="weekly_email_subscribed" value="1" checked /> ' . esc_html__( 'Send me the weekly AI visibility email', 'llm-pulse' ) . '</label>';
				View::form_end( __( 'Create project', 'llm-pulse' ), 'button' );
			}
		);
		echo '</div>';
	}

	/**
	 * Guided project draft steps.
	 */
	private function draft_step() {
		$id = $this->arg( 'draft' );
		try {
			$envelope = Api::fresh( '/project_drafts/' . rawurlencode( $id ), array( 'include_suggestions' => 'true' ) );
		} catch ( ApiError $e ) {
			Errors::render( $e );
			return;
		}
		$draft       = isset( $envelope['draft'] ) ? $envelope['draft'] : array();
		$suggestions = get_transient( 'llmpulse_draft_suggestions_' . $id );
		if ( ! is_array( $suggestions ) || empty( $suggestions['status'] ) || 'ready' !== $suggestions['status'] ) {
			$suggestions = isset( $envelope['suggestions'] ) && is_array( $envelope['suggestions'] ) ? $envelope['suggestions'] : array();
		}
		$step = isset( $draft['current_step'] ) ? (string) $draft['current_step'] : 'details';
		if ( ! empty( $draft['finalizable'] ) && ( 'owned_media' === $step || ! in_array( $step, array( 'details', 'prompts', 'competitors' ), true ) || empty( $draft['steps_remaining'] ) ) ) {
			$step = 'finalize';
		}
		$labels = array(
			'details'     => __( 'Brand', 'llm-pulse' ),
			'prompts'     => __( 'Prompts', 'llm-pulse' ),
			'competitors' => __( 'Competitors', 'llm-pulse' ),
			'finalize'    => __( 'Review', 'llm-pulse' ),
		);
		echo '<ol class="llmpulse-substeps">';
		foreach ( $labels as $key => $label ) {
			$done = in_array( $key, isset( $draft['steps_completed'] ) ? (array) $draft['steps_completed'] : array(), true );
			echo '<li class="' . esc_attr( $key === $step ? 'is-current' : ( $done ? 'is-done' : '' ) ) . '">' . esc_html( $label ) . '</li>';
		}
		echo '</ol>';

		$this->section(
			isset( $labels[ $step ] ) ? $labels[ $step ] : '',
			function () use ( $id, $draft, $suggestions, $step ) {
				if ( 'finalize' === $step ) {
					echo '<dl class="llmpulse-dl">';
					echo '<dt>' . esc_html__( 'Name', 'llm-pulse' ) . '</dt><dd>' . esc_html( isset( $draft['name'] ) ? $draft['name'] : '' ) . '</dd>';
					echo '<dt>' . esc_html__( 'Website', 'llm-pulse' ) . '</dt><dd>' . esc_html( isset( $draft['website_url'] ) ? $draft['website_url'] : '' ) . '</dd>';
					echo '<dt>' . esc_html__( 'Prompts', 'llm-pulse' ) . '</dt><dd>' . esc_html( number_format_i18n( count( isset( $draft['prompts'] ) ? (array) $draft['prompts'] : array() ) ) ) . '</dd>';
					echo '<dt>' . esc_html__( 'Competitors', 'llm-pulse' ) . '</dt><dd>' . esc_html( number_format_i18n( count( isset( $draft['competitors'] ) ? (array) $draft['competitors'] : array() ) ) ) . '</dd>';
					echo '</dl>';
					\LLMPulse\Admin\View::form_start( 'setup_draft_finish', array( 'id' => 'llmpulse-draft-finish' ) );
					echo '<input type="hidden" name="draft" value="' . esc_attr( $id ) . '" />';
					echo '<label><input type="checkbox" name="weekly_email_subscribed" value="1" checked /> ' . esc_html__( 'Send me the weekly AI visibility email', 'llm-pulse' ) . '</label>';
					\LLMPulse\Admin\View::form_end( __( 'Create my project', 'llm-pulse' ) );
					return;
				}
				\LLMPulse\Admin\View::form_start( 'setup_draft_step', array( 'id' => 'llmpulse-draft-' . $step ) );
				echo '<input type="hidden" name="draft" value="' . esc_attr( $id ) . '" /><input type="hidden" name="step" value="' . esc_attr( $step ) . '" />';
				if ( 'details' === $step ) {
					$s    = isset( $suggestions['details'] ) && is_array( $suggestions['details'] ) ? $suggestions['details'] : array();
					$name = ! empty( $draft['name'] ) ? $draft['name'] : ( isset( $s['name'] ) ? $s['name'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
					View::field( __( 'Brand name', 'llm-pulse' ), '<input type="text" name="name" value="' . esc_attr( $name ) . '" class="regular-text" required />' );
					View::field( __( 'Description', 'llm-pulse' ), '<textarea name="description" rows="3" class="large-text">' . esc_textarea( ! empty( $draft['description'] ) ? $draft['description'] : ( isset( $s['description'] ) ? $s['description'] : '' ) ) . '</textarea>' );
					$industry = isset( $s['industry'] ) ? implode( ', ', (array) $s['industry'] ) : '';
					View::field( __( 'Industry', 'llm-pulse' ), '<input type="text" name="industry" value="' . esc_attr( $industry ) . '" class="regular-text" />' );
					$names = isset( $s['matching_names'] ) ? implode( ', ', (array) $s['matching_names'] ) : '';
					View::field( __( 'Other names AI may use for your brand (comma separated)', 'llm-pulse' ), '<input type="text" name="matching_names" value="' . esc_attr( $names ) . '" class="large-text" />' );
				} elseif ( 'prompts' === $step ) {
					$list = isset( $suggestions['prompts'] ) && is_array( $suggestions['prompts'] ) ? $suggestions['prompts'] : array();
					echo '<p>' . esc_html__( 'Pick the questions your customers ask AI assistants. LLM Pulse will ask them to every AI model you track.', 'llm-pulse' ) . '</p>';
					echo '<div class="llmpulse-checkgrid">';
					foreach ( $list as $prompt ) {
						$text = (string) $prompt;
						echo '<label><input type="checkbox" name="picked[]" value="' . esc_attr( $text ) . '" checked /> ' . esc_html( $text ) . '</label>';
					}
					echo '</div>';
					View::field( __( 'Add your own (one per line)', 'llm-pulse' ), '<textarea name="extra" rows="3" class="large-text"></textarea>' );
				} elseif ( 'competitors' === $step ) {
					$list = isset( $suggestions['competitors'] ) && is_array( $suggestions['competitors'] ) ? $suggestions['competitors'] : array();
					echo '<div class="llmpulse-checkgrid">';
					foreach ( $list as $c ) {
						echo '<label><input type="checkbox" name="picked[]" value="' . esc_attr( $c['domain'] ) . '" checked /> <strong>' . esc_html( $c['brand_name'] ) . '</strong> <span>' . esc_html( $c['domain'] ) . '</span></label>';
					}
					echo '</div>';
					View::field( __( 'Other competitor domains (one per line)', 'llm-pulse' ), '<textarea name="extra" rows="2" class="large-text"></textarea>' );
				}
				\LLMPulse\Admin\View::form_end( __( 'Continue', 'llm-pulse' ) );
			}
		);
	}
}
