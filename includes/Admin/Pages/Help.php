<?php
/**
 * Help: ask LLM Pulse support (MCP ask_support), send feedback (MCP
 * send_feedback), connection test, MCP setup, shortcodes and WP-CLI.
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
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Errors;
use LLMPulse\Support\Format;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Help page.
 */
final class Help extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'help';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'Help', 'llm-pulse' );
	}

	/** @inheritDoc */
	protected function app_link() {
		return 'https://llmpulse.ai/help';
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		return array(
			'feedback_send' => array( Capabilities::VIEW, array( __CLASS__, 'feedback' ) ),
			'ping'          => array( Capabilities::VIEW, array( __CLASS__, 'ping' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'Ask LLM Pulse', 'llm-pulse' ),
			static function () {
				echo '<p>' . esc_html__( 'Ask anything about AI visibility, your data or the plugin. The LLM Pulse support assistant answers with your project in mind.', 'llm-pulse' ) . '</p>';
				echo '<div id="llmpulse-chat-log" class="llmpulse-chat" aria-live="polite"></div>';
				echo '<form id="llmpulse-chat-form" class="llmpulse-form"><textarea rows="3" class="large-text" placeholder="' . esc_attr__( 'Why did my Mention Rate drop this week?', 'llm-pulse' ) . '" aria-label="' . esc_attr__( 'Your question', 'llm-pulse' ) . '"></textarea><p><button type="submit" class="button button-primary">' . esc_html__( 'Ask', 'llm-pulse' ) . '</button></p></form>';
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'Send feedback', 'llm-pulse' ),
			static function () {
				View::form_start( 'feedback_send', array( 'id' => 'llmpulse-feedback' ) );
				View::field(
					__( 'Type', 'llm-pulse' ),
					View::select(
						'kind',
						array(
							'feature_request' => __( 'Idea or missing feature', 'llm-pulse' ),
							'bug'             => __( 'Something does not work', 'llm-pulse' ),
							'feedback'        => __( 'Other feedback', 'llm-pulse' ),
						),
						'feature_request'
					)
				);
				View::field( __( 'Message', 'llm-pulse' ), '<textarea name="message" rows="4" class="large-text" required></textarea>' );
				View::form_end( __( 'Send to LLM Pulse', 'llm-pulse' ), 'button' );
			}
		);
		echo '</div>';
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Connection test', 'llm-pulse' ),
			static function () {
				View::render_action_form( 'ping', array(), __( 'Test the connection', 'llm-pulse' ) );
				echo '<p><a href="' . esc_url( admin_url( 'site-health.php' ) ) . '">' . esc_html__( 'Site Health checks', 'llm-pulse' ) . '</a> · <a href="' . esc_url( View::page_url( 'settings', array( 'tab' => 'advanced' ) ) ) . '">' . esc_html__( 'Recent requests', 'llm-pulse' ) . '</a></p>';
			}
		);
		$this->section(
			__( 'Use LLM Pulse in your AI assistant (MCP)', 'llm-pulse' ),
			static function () {
				$card = Api::try_get( '/mcp/server-card', array( 'project_id' => false ), DAY_IN_SECONDS );
				$url  = isset( $card['remotes'][0]['url'] ) ? $card['remotes'][0]['url'] : Settings::api_base() . '/mcp';
				echo '<p>' . esc_html__( 'Connect ChatGPT, Claude, Cursor or any MCP client to your LLM Pulse data:', 'llm-pulse' ) . '</p>';
				echo '<p><input type="text" readonly class="large-text code" id="llmpulse-mcp-url" value="' . esc_attr( $url ) . '" /> <button type="button" class="button" data-llmpulse-copy="llmpulse-mcp-url">' . esc_html__( 'Copy', 'llm-pulse' ) . '</button></p>';
				try {
					$tools = Api::client()->mcp_call( 'tools/list' );
					$n_tools = isset( $tools['tools'] ) ? count( (array) $tools['tools'] ) : 0;
					/* translators: %d: tools. */
					echo '<p class="description">' . esc_html( sprintf( _n( 'Your connection can use %d MCP tool.', 'Your connection can use %d MCP tools.', $n_tools, 'llm-pulse' ), $n_tools ) ) . '</p>';
				} catch ( ApiError $e ) {
					unset( $e );
				}
				echo '<p>';
				View::render_external( Settings::app_base() . '/app/api_keys/mcp', __( 'Setup guide', 'llm-pulse' ) );
				echo '</p>';
			}
		);
		$this->section(
			__( 'Blocks and shortcodes', 'llm-pulse' ),
			static function () {
				echo '<p>' . esc_html__( 'Show your AI visibility on the site (turn on public blocks in Settings first):', 'llm-pulse' ) . '</p><ul>';
				foreach ( array( '[llmpulse_metric metric="ai_visibility_score" range="30"]', '[llmpulse_kpis range="30"]', '[llmpulse_sov range="30"]', '[llmpulse_cited_posts count="5"]' ) as $code ) {
					echo '<li><code>' . esc_html( $code ) . '</code></li>';
				}
				echo '</ul>';
			}
		);
		$this->section(
			__( 'WP-CLI', 'llm-pulse' ),
			static function () {
				echo '<ul>';
				foreach ( array( 'wp llmpulse status', 'wp llmpulse metrics --range=30', 'wp llmpulse prompts add "best trail shoes"', 'wp llmpulse sync', 'wp llmpulse llms-txt sync', 'wp llmpulse geo-writer create --topic="..." --wait', 'wp llmpulse api GET /dimensions/models --project' ) as $code ) {
					echo '<li><code>' . esc_html( $code ) . '</code></li>';
				}
				echo '</ul>';
			}
		);
		echo '</div>';
	}

	/**
	 * Sends feedback through MCP send_feedback.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function feedback( array $post ) {
		$message = Actions::textarea( $post, 'message' );
		if ( '' === $message ) {
			return null;
		}
		Api::client()->tool(
			'send_feedback',
			array(
				'message'    => $message . "\n\n(" . 'LLM Pulse for WordPress ' . LLMPULSE_VERSION . ')',
				'category'   => in_array( Actions::text( $post, 'kind' ), array( 'bug', 'feature_request', 'feedback' ), true ) ? Actions::text( $post, 'kind' ) : 'feedback',
				'project_id' => Api::pid(),
			)
		);
		Notices::flash( 'success', __( 'Thank you. Your feedback reached the LLM Pulse team.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Tests the connection.
	 *
	 * @return null
	 */
	public static function ping() {
		$start = microtime( true );
		$pong  = Api::fresh( '/ping', array( 'project_id' => Api::pid() ) );
		$ms    = (int) round( ( microtime( true ) - $start ) * 1000 );
		/* translators: 1: project, 2: milliseconds. */
		Notices::flash( 'success', sprintf( __( 'LLM Pulse answered in %2$s ms and can see the project "%1$s".', 'llm-pulse' ), isset( $pong['project']['name'] ) ? $pong['project']['name'] : '', number_format_i18n( $ms ) ) );
		return null;
	}
}
