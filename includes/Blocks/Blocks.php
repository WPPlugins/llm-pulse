<?php
/**
 * Front-end blocks and shortcodes (opt-in in Settings): AI visibility badge,
 * KPI cards, Share of Voice bars, and the site's articles most cited by AI.
 * Server rendered from cached data; the API key never reaches the browser.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Blocks;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Content\CitationSync;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Metrics;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Blocks and shortcodes.
 */
final class Blocks {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'blocks' ) );
		add_shortcode( 'llmpulse_metric', array( __CLASS__, 'shortcode_metric' ) );
		add_shortcode( 'llmpulse_kpis', array( __CLASS__, 'shortcode_kpis' ) );
		add_shortcode( 'llmpulse_sov', array( __CLASS__, 'shortcode_sov' ) );
		add_shortcode( 'llmpulse_cited_posts', array( __CLASS__, 'shortcode_cited' ) );
	}

	/**
	 * Registers the blocks.
	 */
	public static function blocks() {
		wp_register_style( 'llmpulse-blocks', LLMPULSE_URL . 'assets/css/blocks.css', array(), LLMPULSE_VERSION );
		wp_register_script( 'llmpulse-blocks-editor', LLMPULSE_URL . 'assets/js/blocks.js', array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n' ), LLMPULSE_VERSION, true );
		wp_set_script_translations( 'llmpulse-blocks-editor', 'llm-pulse', LLMPULSE_DIR . 'languages' );
		$common = array(
			'editor_script' => 'llmpulse-blocks-editor',
			'style'         => 'llmpulse-blocks',
		);
		register_block_type(
			'llmpulse/visibility-badge',
			array_merge(
				$common,
				array(
					'render_callback' => array( __CLASS__, 'render_badge' ),
					'attributes'      => array(
						'metric' => array( 'type' => 'string', 'default' => 'ai_visibility_score' ),
						'range'  => array( 'type' => 'number', 'default' => 30 ),
					),
				)
			)
		);
		register_block_type(
			'llmpulse/kpis',
			array_merge(
				$common,
				array(
					'render_callback' => array( __CLASS__, 'render_kpis' ),
					'attributes'      => array( 'range' => array( 'type' => 'number', 'default' => 30 ) ),
				)
			)
		);
		register_block_type(
			'llmpulse/share-of-voice',
			array_merge(
				$common,
				array(
					'render_callback' => array( __CLASS__, 'render_sov' ),
					'attributes'      => array( 'range' => array( 'type' => 'number', 'default' => 30 ) ),
				)
			)
		);
		register_block_type(
			'llmpulse/cited-posts',
			array_merge(
				$common,
				array(
					'render_callback' => array( __CLASS__, 'render_cited' ),
					'attributes'      => array(
						'count' => array( 'type' => 'number', 'default' => 5 ),
						'title' => array( 'type' => 'string', 'default' => '' ),
					),
				)
			)
		);
	}

	/**
	 * Whether data may be shown here.
	 *
	 * @return bool
	 */
	private static function allowed() {
		if ( ! Settings::is_connected() ) {
			return false;
		}
		// Editor previews (block renderer REST route) only for users who may read the reports.
		return Settings::get( 'public_blocks' ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST && \LLMPulse\Support\Capabilities::can_view() );
	}

	/**
	 * A supported range (any other value would be one more uncached API call).
	 *
	 * @param array $attrs Attributes.
	 * @return int
	 */
	private static function range( $attrs ) {
		$range = isset( $attrs['range'] ) ? (int) $attrs['range'] : 30;
		return in_array( $range, array( 7, 30, 90 ), true ) ? $range : 30;
	}

	/**
	 * Placeholder for editors when the block cannot render.
	 *
	 * @return string
	 */
	private static function placeholder() {
		if ( current_user_can( 'edit_posts' ) ) {
			return '<div class="llmpulse-block llmpulse-block--off">' . esc_html__( 'LLM Pulse blocks are hidden from visitors. Turn on "Show LLM Pulse blocks on the site" in LLM Pulse > Settings.', 'llm-pulse' ) . '</div>';
		}
		return '';
	}

	/**
	 * Summary for a range (cached).
	 *
	 * @param int $range Days.
	 * @return array|null
	 */
	private static function summary( $range ) {
		$range = in_array( (int) $range, array( 7, 30, 90 ), true ) ? (int) $range : 30;
		return Api::try_get(
			'/metrics/summary',
			array(
				'metrics'     => 'visibility,ai_visibility_score,mentions,citations',
				'range'       => $range,
				'granularity' => \LLMPulse\Support\Metrics::granularity_for( $range ),
				'brand_kind'  => 'non_brand',
			)
		);
	}

	/**
	 * Badge block.
	 *
	 * @param array $attrs Attributes.
	 * @return string
	 */
	public static function render_badge( $attrs ) {
		if ( ! self::allowed() ) {
			return self::placeholder();
		}
		$metric = isset( $attrs['metric'] ) && in_array( $attrs['metric'], array( 'visibility', 'ai_visibility_score', 'share_of_voice', 'mentions', 'citations' ), true ) ? $attrs['metric'] : 'ai_visibility_score';
		$range  = self::range( $attrs );
		if ( 'share_of_voice' === $metric ) {
			$sov   = Api::try_get( '/metrics/sov', array( 'range' => $range, 'granularity' => \LLMPulse\Support\Metrics::granularity_for( $range ), 'brand_kind' => 'non_brand' ) );
			$value = Format::percent( Metrics::project_sov( $sov )['share'] );
		} else {
			$value = Format::metric( $metric, Metrics::total( self::summary( $range ), $metric ) );
		}
		return '<div class="llmpulse-block llmpulse-badge-block"><span class="llmpulse-badge-block__label">' . esc_html( I18n::metric( $metric ) ) . '</span><span class="llmpulse-badge-block__value">' . esc_html( $value ) . '</span><span class="llmpulse-badge-block__by">' . esc_html__( 'AI visibility tracked by LLM Pulse', 'llm-pulse' ) . '</span></div>';
	}

	/**
	 * KPI cards block.
	 *
	 * @param array $attrs Attributes.
	 * @return string
	 */
	public static function render_kpis( $attrs ) {
		if ( ! self::allowed() ) {
			return self::placeholder();
		}
		$summary = self::summary( isset( $attrs['range'] ) ? (int) $attrs['range'] : 30 );
		$html    = '<div class="llmpulse-block llmpulse-kpis-block">';
		foreach ( array( 'visibility', 'ai_visibility_score', 'mentions', 'citations' ) as $m ) {
			$html .= '<div class="llmpulse-kpis-block__item"><span>' . esc_html( I18n::metric( $m ) ) . '</span><strong>' . esc_html( Format::metric( $m, Metrics::total( $summary, $m ) ) ) . '</strong></div>';
		}
		return $html . '</div>';
	}

	/**
	 * Share of Voice bars block.
	 *
	 * @param array $attrs Attributes.
	 * @return string
	 */
	public static function render_sov( $attrs ) {
		if ( ! self::allowed() ) {
			return self::placeholder();
		}
		$sov  = Api::try_get( '/metrics/sov', array( 'range' => self::range( $attrs ), 'granularity' => \LLMPulse\Support\Metrics::granularity_for( self::range( $attrs ) ), 'brand_kind' => 'non_brand' ) );
		$rows = is_array( $sov ) && ! empty( $sov['breakdown'] ) ? $sov['breakdown'] : array();
		if ( ! $rows ) {
			return '';
		}
		$html = '<div class="llmpulse-block llmpulse-sov-block"><p class="llmpulse-sov-block__title">' . esc_html( I18n::metric( 'share_of_voice' ) ) . '</p>';
		foreach ( $rows as $i => $row ) {
			$name  = ! empty( $row['others'] ) ? __( 'Others', 'llm-pulse' ) : $row['actor']['name'];
			$share = (float) $row['share'];
			$html .= '<div class="llmpulse-sov-block__row' . ( isset( $row['actor']['type'] ) && 'project' === $row['actor']['type'] ? ' is-you' : '' ) . '"><span>' . esc_html( $name ) . '</span><span class="llmpulse-sov-block__bar"><i style="width:' . esc_attr( round( $share, 1 ) ) . '%;background:' . esc_attr( ! empty( $row['others'] ) ? '#cbd5e1' : Metrics::actor_color( $row['actor'] ) ) . '"></i></span><em>' . esc_html( Format::percent( $share ) ) . '</em></div>';
		}
		return $html . '</div>';
	}

	/**
	 * The site's posts most cited by AI (from synced meta, no API call).
	 *
	 * @param array $attrs Attributes.
	 * @return string
	 */
	public static function render_cited( $attrs ) {
		if ( ! self::allowed() ) {
			return self::placeholder();
		}
		$count = max( 1, min( 20, isset( $attrs['count'] ) ? (int) $attrs['count'] : 5 ) );
		$posts = get_posts(
			array(
				'post_type'   => 'any',
				'post_status' => 'publish',
				'numberposts' => $count,
				'meta_key'    => CitationSync::META_COUNT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- small list.
				'orderby'     => 'meta_value_num',
				'order'       => 'DESC',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small list.
					array(
						'key'     => CitationSync::META_COUNT,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		if ( ! $posts ) {
			return '';
		}
		$title = ! empty( $attrs['title'] ) ? $attrs['title'] : __( 'Most cited by AI assistants', 'llm-pulse' );
		$html  = '<div class="llmpulse-block llmpulse-cited-block"><p class="llmpulse-cited-block__title">' . esc_html( $title ) . '</p><ol>';
		foreach ( $posts as $post ) {
			$html .= '<li><a href="' . esc_url( get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a></li>';
		}
		return $html . '</ol></div>';
	}

	/**
	 * [llmpulse_metric metric="ai_visibility_score" range="30"].
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode_metric( $atts ) {
		wp_enqueue_style( 'llmpulse-blocks' );
		return self::render_badge( shortcode_atts( array( 'metric' => 'ai_visibility_score', 'range' => 30 ), $atts, 'llmpulse_metric' ) );
	}

	/**
	 * [llmpulse_kpis range="30"].
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode_kpis( $atts ) {
		wp_enqueue_style( 'llmpulse-blocks' );
		return self::render_kpis( shortcode_atts( array( 'range' => 30 ), $atts, 'llmpulse_kpis' ) );
	}

	/**
	 * [llmpulse_sov range="30"].
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode_sov( $atts ) {
		wp_enqueue_style( 'llmpulse-blocks' );
		return self::render_sov( shortcode_atts( array( 'range' => 30 ), $atts, 'llmpulse_sov' ) );
	}

	/**
	 * [llmpulse_cited_posts count="5" title=""].
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode_cited( $atts ) {
		wp_enqueue_style( 'llmpulse-blocks' );
		return self::render_cited( shortcode_atts( array( 'count' => 5, 'title' => '' ), $atts, 'llmpulse_cited_posts' ) );
	}
}
