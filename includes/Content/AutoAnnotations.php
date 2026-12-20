<?php
/**
 * Marks WordPress events on the LLM Pulse timeline (POST /annotations), so a
 * change in AI visibility can be read against what changed on the site:
 * posts published or updated, theme switched, plugins changed, llms.txt and
 * GEO Writer changes, WooCommerce products optimized. Sent in the background.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Content;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Automatic annotations.
 */
final class AutoAnnotations {

	const HOOK = 'llmpulse_create_annotation';

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'send' ), 10, 4 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'on_update' ), 10, 3 );
		add_action( 'switch_theme', array( __CLASS__, 'on_theme' ), 10, 1 );
		add_action( 'activated_plugin', array( __CLASS__, 'on_plugin_activated' ), 10, 1 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'on_plugin_deactivated' ), 10, 1 );
		add_action( 'llmpulse_llms_txt_changed', array( __CLASS__, 'on_llms_txt' ) );
		add_action( 'llmpulse_task_applied', array( __CLASS__, 'on_task_applied' ), 10, 3 );
		add_action( 'llmpulse_product_optimized', array( __CLASS__, 'on_product_optimized' ), 10, 1 );
	}

	/**
	 * Whether a kind of annotation is enabled.
	 *
	 * @param string $kind Kind.
	 * @return bool
	 */
	private static function enabled( $kind ) {
		$opts = (array) Settings::get( 'auto_annotations', array() );
		return Settings::is_connected() && ! empty( $opts[ $kind ] );
	}

	/**
	 * Queues one annotation.
	 *
	 * @param string $title       Title.
	 * @param string $description Description.
	 * @param string $color       Hex color.
	 * @param string $date        Y-m-d.
	 */
	public static function queue( $title, $description = '', $color = '#2f00ff', $date = '' ) {
		$args = array( mb_substr( wp_strip_all_tags( $title ), 0, 200 ), mb_substr( wp_strip_all_tags( $description ), 0, 1000 ), $color, $date ? $date : wp_date( 'Y-m-d' ) );
		if ( ! wp_next_scheduled( self::HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::HOOK, $args );
		}
	}

	/**
	 * Sends a queued annotation (cron).
	 *
	 * @param string $title       Title.
	 * @param string $description Description.
	 * @param string $color       Color.
	 * @param string $date        Date.
	 */
	public static function send( $title, $description = '', $color = '#2f00ff', $date = '' ) {
		if ( ! Settings::is_connected() ) {
			return;
		}
		$body = array(
			'project_id'      => Api::pid(),
			'title'           => $title,
			'annotation_date' => $date ? $date : gmdate( 'Y-m-d' ),
			'color'           => preg_match( '/^#[0-9a-f]{6}$/i', $color ) ? $color : '#2f00ff',
		);
		if ( $description ) {
			$body['description'] = $description;
		}
		try {
			Api::post( '/annotations', $body );
		} catch ( ApiError $e ) {
			update_option(
				'llmpulse_annotation_error',
				array(
					'time' => time(),
					'code' => $e->error_code,
				),
				false
			);
		}
	}

	/**
	 * First publication of a tracked post type.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public static function on_status( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status || ! self::enabled( 'publish' ) || ! self::tracked( $post ) ) {
			return;
		}
		$type = get_post_type_object( $post->post_type );
		/* translators: 1: post type label, 2: title. */
		self::queue( sprintf( __( '%1$s published: %2$s', 'llm-pulse' ), $type ? $type->labels->singular_name : $post->post_type, get_the_title( $post ) ), get_permalink( $post ), '#10b981' );
	}

	/**
	 * Update of a published post (at most once a day per post).
	 *
	 * @param int      $post_id Post.
	 * @param \WP_Post $after   After.
	 * @param \WP_Post $before  Before.
	 */
	public static function on_update( $post_id, $after, $before ) {
		if ( 'publish' !== $after->post_status || 'publish' !== $before->post_status || ! self::enabled( 'update' ) || ! self::tracked( $after ) ) {
			return;
		}
		if ( $after->post_content === $before->post_content && $after->post_title === $before->post_title ) {
			return;
		}
		$key = 'llmpulse_ann_upd_' . $post_id;
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		/* translators: %s: title. */
		self::queue( sprintf( __( 'Content updated: %s', 'llm-pulse' ), get_the_title( $after ) ), get_permalink( $after ), '#0ea5e9' );
	}

	/**
	 * Theme switch.
	 *
	 * @param string $name New theme name.
	 */
	public static function on_theme( $name ) {
		if ( self::enabled( 'theme' ) ) {
			/* translators: %s: theme name. */
			self::queue( sprintf( __( 'Theme switched to %s', 'llm-pulse' ), $name ), home_url( '/' ), '#a855f7' );
		}
	}

	/**
	 * Plugin activated.
	 *
	 * @param string $plugin Plugin file.
	 */
	public static function on_plugin_activated( $plugin ) {
		if ( LLMPULSE_BASENAME !== $plugin && self::enabled( 'plugins' ) ) {
			/* translators: %s: plugin name. */
			self::queue( sprintf( __( 'Plugin activated: %s', 'llm-pulse' ), self::plugin_name( $plugin ) ), '', '#64748b' );
		}
	}

	/**
	 * Plugin deactivated.
	 *
	 * @param string $plugin Plugin file.
	 */
	public static function on_plugin_deactivated( $plugin ) {
		if ( LLMPULSE_BASENAME !== $plugin && self::enabled( 'plugins' ) ) {
			/* translators: %s: plugin name. */
			self::queue( sprintf( __( 'Plugin deactivated: %s', 'llm-pulse' ), self::plugin_name( $plugin ) ), '', '#64748b' );
		}
	}

	/**
	 * llms.txt changed.
	 */
	public static function on_llms_txt() {
		if ( self::enabled( 'llms_txt' ) ) {
			self::queue( __( 'llms.txt updated', 'llm-pulse' ), home_url( '/llms.txt' ), '#eab308' );
		}
	}

	/**
	 * GEO Writer update applied to a post.
	 *
	 * @param int   $post_id Post.
	 * @param array $task    Task.
	 * @param int   $added   Sections added.
	 */
	public static function on_task_applied( $post_id, $task, $added ) {
		unset( $task, $added );
		if ( self::enabled( 'update' ) || self::enabled( 'publish' ) ) {
			/* translators: %s: title. */
			self::queue( sprintf( __( 'GEO Writer changes applied: %s', 'llm-pulse' ), get_the_title( $post_id ) ), (string) get_permalink( $post_id ), '#2f00ff' );
		}
	}

	/**
	 * WooCommerce product optimized for AI.
	 *
	 * @param int $product_id Product.
	 */
	public static function on_product_optimized( $product_id ) {
		if ( self::enabled( 'woocommerce' ) ) {
			/* translators: %s: product name. */
			self::queue( sprintf( __( 'Optimized product %s for AI', 'llm-pulse' ), get_the_title( $product_id ) ), (string) get_permalink( $product_id ), '#f97316' );
		}
	}

	/**
	 * Whether a post type is tracked.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function tracked( $post ) {
		return $post instanceof \WP_Post && in_array( $post->post_type, (array) Settings::get( 'post_types', array( 'post', 'page' ) ), true ) && ! wp_is_post_revision( $post ) && ! wp_is_post_autosave( $post );
	}

	/**
	 * Plugin display name.
	 *
	 * @param string $plugin Plugin file.
	 * @return string
	 */
	private static function plugin_name( $plugin ) {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$file = WP_PLUGIN_DIR . '/' . $plugin;
		if ( file_exists( $file ) ) {
			$data = get_plugin_data( $file, false, false );
			if ( ! empty( $data['Name'] ) ) {
				return $data['Name'];
			}
		}
		return dirname( $plugin );
	}
}
