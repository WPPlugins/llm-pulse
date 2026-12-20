<?php
/**
 * Connection flows: API key, OAuth sign-in, project choice, project creation
 * (fast and guided with project drafts), disconnect.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Api\Client;
use LLMPulse\Api\OAuth;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Setup wizard logic (the page is Pages\SetupPage).
 */
final class Setup {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'oauth_callback' ) );
	}

	/**
	 * Actions of the wizard.
	 *
	 * @return array
	 */
	public static function actions() {
		$m = Capabilities::MANAGE;
		return array(
			'setup_key'          => array( $m, array( __CLASS__, 'connect_key' ) ),
			'setup_oauth'        => array( $m, array( __CLASS__, 'start_oauth' ) ),
			'setup_project'      => array( $m, array( __CLASS__, 'choose_project' ) ),
			'setup_create'       => array( $m, array( __CLASS__, 'create_project' ), array( 'website_url' => 'url' ) ),
			'setup_draft_start'  => array( $m, array( __CLASS__, 'draft_start' ), array( 'website_url' => 'url' ) ),
			'setup_draft_step'   => array( $m, array( __CLASS__, 'draft_step' ) ),
			'setup_draft_finish' => array( $m, array( __CLASS__, 'draft_finish' ) ),
			'setup_disconnect'   => array( $m, array( __CLASS__, 'disconnect' ) ),
		);
	}

	/**
	 * Validates and saves an API key, then picks or offers projects.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function connect_key( array $post ) {
		$key = isset( $post['api_key'] ) ? trim( sanitize_text_field( (string) $post['api_key'] ) ) : '';
		if ( '' === $key && Settings::key_from_constant() ) {
			$key = (string) LLMPULSE_API_KEY;
		}
		if ( '' === $key ) {
			Notices::flash( 'error', __( 'Paste your LLM Pulse API key.', 'llm-pulse' ) );
			return View::page_url( 'setup' );
		}
		$client = new Client( $key, 'rest' );
		try {
			$client->get( '/ping' );
			$account = $client->get( '/account' );
		} catch ( ApiError $e ) {
			if ( 'ERR_PLAN_REQUIRED' === $e->error_code ) {
				Notices::flash( 'warning', __( 'API keys need the Scale plan. Use "Sign in with LLM Pulse" instead: it works on every plan.', 'llm-pulse' ) );
				return View::page_url( 'setup' );
			}
			throw $e;
		}
		if ( ! Settings::key_from_constant() ) {
			Settings::set_api_key( $key );
		}
		Settings::update( array( 'auth_mode' => 'api_key' ) );
		update_option( Settings::ACCOUNT_CACHE, $account, false );
		Api::bump();
		return self::after_auth( $client );
	}

	/**
	 * Sends the browser to LLM Pulse's consent screen.
	 *
	 * @return string
	 */
	public static function start_oauth() {
		$url = OAuth::begin();
		// External redirect: allow the authorization host for this one redirect.
		$host = wp_parse_url( $url, PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);
		return $url;
	}

	/**
	 * Handles the redirect back from LLM Pulse.
	 */
	public static function oauth_callback() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth state is verified instead.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$flow = isset( $_GET['llmpulse_oauth'] ) ? sanitize_key( wp_unslash( $_GET['llmpulse_oauth'] ) ) : '';
		if ( 'llmpulse-setup' !== $page || 'callback' !== $flow ) {
			return;
		}
		if ( ! Capabilities::can_manage() ) {
			return;
		}
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable
		if ( $error || '' === $code ) {
			Notices::flash( 'warning', 'access_denied' === $error ? __( 'You cancelled the sign-in.', 'llm-pulse' ) : __( 'Signing in with LLM Pulse did not complete. Try again.', 'llm-pulse' ) );
			wp_safe_redirect( View::page_url( 'setup' ) );
			exit;
		}
		try {
			OAuth::complete( $code, $state );
			Settings::update( array( 'auth_mode' => 'oauth' ) );
			Api::bump();
			$client = Client::from_settings();
			$target = self::after_auth( $client );
		} catch ( ApiError $e ) {
			Notices::flash_error( $e );
			$target = View::page_url( 'setup' );
		}
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * After authentication: auto-pick the project of this site or show the picker.
	 *
	 * @param Client $client Client.
	 * @return string Redirect.
	 */
	private static function after_auth( Client $client ) {
		$projects = self::projects( $client );
		$match    = self::match_project( $projects );
		if ( $match ) {
			self::save_project( $client, (int) $match['id'] );
			/* translators: %s: project name. */
			Notices::flash( 'success', sprintf( __( 'Connected. This site is tracked by the LLM Pulse project "%s".', 'llm-pulse' ), $match['name'] ) );
			return View::page_url( '' );
		}
		Notices::flash( 'success', __( 'Connected to LLM Pulse. Now choose the project that tracks this site, or create one.', 'llm-pulse' ) );
		return View::page_url( 'setup', array( 'step' => 'project' ) );
	}

	/**
	 * Projects with their URL (details fetched for matching).
	 *
	 * @param Client $client Client.
	 * @return array
	 */
	public static function projects( Client $client ) {
		$list     = $client->get( '/dimensions/projects', array( 'pitch' => 'exclude' ) );
		$projects = isset( $list['projects'] ) ? $list['projects'] : array();
		foreach ( array_slice( $projects, 0, 25 ) as $i => $p ) {
			try {
				$details                   = $client->get( '/dimensions/projects/' . (int) $p['id'] );
				$projects[ $i ]['url']     = isset( $details['url'] ) ? $details['url'] : '';
				$projects[ $i ]['country'] = isset( $details['country_code'] ) ? $details['country_code'] : '';
				$projects[ $i ]['lang']    = isset( $details['language_code'] ) ? $details['language_code'] : '';
				$projects[ $i ]['owned']   = isset( $details['additional_owned_domains'] ) ? (array) $details['additional_owned_domains'] : array();
			} catch ( ApiError $e ) {
				$projects[ $i ]['url'] = '';
			}
		}
		return $projects;
	}

	/**
	 * The project whose URL is this site, preferring the site's language.
	 *
	 * @param array $projects Projects with url.
	 * @return array|null
	 */
	public static function match_project( array $projects ) {
		$site    = Url::site_host();
		$lang    = I18n::site_language();
		$matches = array();
		foreach ( $projects as $p ) {
			$hosts = array( empty( $p['url'] ) ? '' : self::host_with_port( $p['url'] ) );
			foreach ( isset( $p['owned'] ) ? $p['owned'] : array() as $domain ) {
				$hosts[] = preg_replace( '/^www\./', '', strtolower( (string) $domain ) );
			}
			if ( in_array( $site, $hosts, true ) ) {
				$matches[] = $p;
			}
		}
		if ( ! $matches ) {
			return null;
		}
		foreach ( $matches as $p ) {
			if ( isset( $p['lang'] ) && $p['lang'] === $lang ) {
				return $p;
			}
		}
		return 1 === count( $matches ) ? $matches[0] : null;
	}

	/**
	 * Host[:port] of a URL without www.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function host_with_port( $url ) {
		$host = Format::host( $url );
		$port = wp_parse_url( $url, PHP_URL_PORT );
		return $host . ( $port ? ':' . $port : '' );
	}

	/**
	 * Saves the chosen project.
	 *
	 * @param Client $client Client.
	 * @param int    $id     Project id.
	 */
	public static function save_project( Client $client, $id ) {
		$details = $client->get( '/dimensions/projects/' . (int) $id );
		Settings::update(
			array(
				'project_id'       => (int) $id,
				'project_name'     => isset( $details['brand_name'] ) && $details['brand_name'] ? $details['brand_name'] : ( isset( $details['name'] ) ? $details['name'] : '' ),
				'project_domain'   => isset( $details['url'] ) ? Format::host( $details['url'] ) : '',
				'project_language' => isset( $details['language_code'] ) ? $details['language_code'] : '',
				'project_country'  => isset( $details['country_code'] ) ? $details['country_code'] : '',
				'connected_at'     => time(),
			)
		);
		Api::bump();
		\LLMPulse\Cron\Scheduler::queue_citation_sync();
		do_action( 'llmpulse_connected', (int) $id );
	}

	/**
	 * Picks a project from the list.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function choose_project( array $post ) {
		$id = Actions::int( $post, 'project_id' );
		if ( ! $id ) {
			Notices::flash( 'error', __( 'Choose a project.', 'llm-pulse' ) );
			return View::page_url( 'setup', array( 'step' => 'project' ) );
		}
		self::save_project( Api::client(), $id );
		Notices::flash( 'success', __( 'Project connected. Your AI visibility data is ready.', 'llm-pulse' ) );
		return View::page_url( '' );
	}

	/**
	 * Fast project creation (POST /projects) prefilled from the site.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function create_project( array $post ) {
		$body = array(
			'website_url'                 => esc_url_raw( isset( $post['website_url'] ) ? (string) $post['website_url'] : home_url( '/' ) ),
			'name'                        => Actions::text( $post, 'name' ),
			'brand_name'                  => Actions::text( $post, 'brand_name' ),
			'main_country'                => strtoupper( Actions::text( $post, 'main_country' ) ),
			'main_language'               => strtolower( Actions::text( $post, 'main_language' ) ),
			'description'                 => Actions::textarea( $post, 'description' ),
			'target_audience'             => Actions::textarea( $post, 'target_audience' ),
			'prompts'                     => Actions::lines( $post, 'prompts' ),
			'competitors'                 => Actions::lines( $post, 'competitors' ),
			'weekly_email_subscribed'     => ! empty( $post['weekly_email_subscribed'] ),
			'execute_prompts_immediately' => true,
		);
		$body   = array_filter(
			$body,
			static function ( $v ) {
				return '' !== $v && array() !== $v;
			}
		);
		$result = Api::post( '/projects', $body );
		$id     = isset( $result['project']['id'] ) ? (int) $result['project']['id'] : 0;
		if ( ! $id ) {
			throw new ApiError( 'ERR_UNEXPECTED_RESPONSE' );
		}
		self::save_project( Api::client(), $id );
		$created = isset( $result['prompts']['created'] ) ? (int) $result['prompts']['created'] : 0;
		/* translators: %d: number of prompts. */
		Notices::flash( 'success', sprintf( _n( 'Project created with %d prompt. AI answers arrive within the next hours.', 'Project created with %d prompts. AI answers arrive within the next hours.', $created, 'llm-pulse' ), $created ) );
		return View::page_url( '' );
	}

	/**
	 * Guided creation: starts a project draft with AI suggestions.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function draft_start( array $post ) {
		$result = Api::post(
			'/project_drafts',
			array(
				'website_url'   => esc_url_raw( isset( $post['website_url'] ) ? (string) $post['website_url'] : home_url( '/' ) ),
				'main_country'  => strtoupper( Actions::text( $post, 'main_country' ) ),
				'main_language' => strtolower( Actions::text( $post, 'main_language' ) ),
				'suggest'       => true,
			)
		);
		$draft = isset( $result['draft']['draft_id'] ) ? (string) $result['draft']['draft_id'] : '';
		set_transient( 'llmpulse_draft_suggestions_' . $draft, isset( $result['suggestions'] ) ? $result['suggestions'] : array(), DAY_IN_SECONDS );
		return View::page_url(
			'setup',
			array(
				'step'  => 'draft',
				'draft' => rawurlencode( $draft ),
			)
		);
	}

	/**
	 * Submits one draft step and keeps the next step's suggestions.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function draft_step( array $post ) {
		$draft = sanitize_text_field( isset( $post['draft'] ) ? (string) $post['draft'] : '' );
		$step  = sanitize_key( isset( $post['step'] ) ? (string) $post['step'] : '' );
		$body  = array( 'step' => $step );
		if ( 'details' === $step ) {
			$body['name']           = Actions::text( $post, 'name' );
			$body['brand_name']     = Actions::text( $post, 'brand_name' );
			$body['description']    = Actions::textarea( $post, 'description' );
			$body['matching_names'] = array_values( array_filter( array_map( 'trim', explode( ',', Actions::text( $post, 'matching_names' ) ) ) ) );
			$industry               = Actions::text( $post, 'industry' );
			if ( $industry ) {
				$body['industry'] = array_values( array_filter( array_map( 'trim', explode( ',', $industry ) ) ) );
			}
		} elseif ( 'prompts' === $step ) {
			$picked         = isset( $post['picked'] ) && is_array( $post['picked'] ) ? array_map( 'sanitize_text_field', $post['picked'] ) : array();
			$body['prompts'] = array_values( array_unique( array_filter( array_merge( $picked, Actions::lines( $post, 'extra' ) ) ) ) );
		} elseif ( 'competitors' === $step ) {
			$picked = isset( $post['picked'] ) && is_array( $post['picked'] ) ? array_map( 'sanitize_text_field', $post['picked'] ) : array();
			$list   = array();
			foreach ( array_merge( $picked, Actions::lines( $post, 'extra' ) ) as $domain ) {
				$domain = preg_replace( '#^https?://#', '', strtolower( trim( $domain ) ) );
				if ( $domain ) {
					$list[] = $domain;
				}
			}
			$body['competitors'] = array_values( array_unique( $list ) );
		}
		$result = Api::patch( '/project_drafts/' . rawurlencode( $draft ), $body );
		set_transient( 'llmpulse_draft_suggestions_' . $draft, isset( $result['suggestions'] ) ? $result['suggestions'] : array(), DAY_IN_SECONDS );
		return View::page_url(
			'setup',
			array(
				'step'  => 'draft',
				'draft' => rawurlencode( $draft ),
			)
		);
	}

	/**
	 * Finalizes the draft into a project and connects it.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function draft_finish( array $post ) {
		$draft  = sanitize_text_field( isset( $post['draft'] ) ? (string) $post['draft'] : '' );
		$result = Api::post(
			'/project_drafts/' . rawurlencode( $draft ) . '/finalize',
			array(
				'weekly_email_subscribed'     => ! empty( $post['weekly_email_subscribed'] ),
				'execute_prompts_immediately' => true,
			)
		);
		$id = isset( $result['project']['id'] ) ? (int) $result['project']['id'] : 0;
		if ( ! $id ) {
			throw new ApiError( 'ERR_UNEXPECTED_RESPONSE' );
		}
		delete_transient( 'llmpulse_draft_suggestions_' . $draft );
		self::save_project( Api::client(), $id );
		Notices::flash( 'success', __( 'Your project is ready. LLM Pulse is asking the AI models your prompts now.', 'llm-pulse' ) );
		return View::page_url( '' );
	}

	/**
	 * Forgets credentials (optionally revoking the OAuth grant is done in LLM Pulse).
	 *
	 * @return string
	 */
	public static function disconnect() {
		\LLMPulse\Rest\Webhooks::unsubscribe_all();
		\LLMPulse\Rest\Webhooks::forget_local();
		Settings::disconnect();
		Api::purge();
		Notices::flash( 'success', __( 'LLM Pulse was disconnected from this site. Your data stays in LLM Pulse.', 'llm-pulse' ) );
		return View::page_url( 'setup' );
	}
}
