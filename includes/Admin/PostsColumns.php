<?php
/**
 * Posts, Pages and Products lists: "AI citations" column (sortable, from the
 * daily sync), post states for LLM Pulse drafts, and bulk actions (optimize
 * with GEO Writer, track as an LLM Pulse URL list).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Content\CitationSync;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * List table integration.
 */
final class PostsColumns {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'setup' ) );
		add_filter( 'display_post_states', array( __CLASS__, 'states' ), 10, 2 );
		add_action( 'pre_get_posts', array( __CLASS__, 'sort' ) );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_args' ) );
	}

	/**
	 * One-shot bulk notice args, dropped from the URL like core's own
	 * (otherwise sorting or paging the list shows the notice again).
	 *
	 * @param string[] $args Args.
	 * @return string[]
	 */
	public static function removable_args( $args ) {
		return array_merge( (array) $args, array( 'llmpulse_bulk', 'llmpulse_done', 'llmpulse_error' ) );
	}

	/**
	 * Post types with the column.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		return array_values( array_filter( (array) Settings::get( 'post_types', array( 'post', 'page', 'product' ) ), 'post_type_exists' ) );
	}

	/**
	 * Registers columns and bulk actions per post type.
	 */
	public static function setup() {
		if ( ! Settings::is_connected() || ! Capabilities::can_view() ) {
			return;
		}
		foreach ( self::post_types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'columns' ) );
			add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'cell' ), 10, 2 );
			add_filter( "manage_edit-{$type}_sortable_columns", array( __CLASS__, 'sortable' ) );
			if ( Capabilities::can_write() ) {
				add_filter( "bulk_actions-edit-{$type}", array( __CLASS__, 'bulk_actions' ) );
				add_filter( "handle_bulk_actions-edit-{$type}", array( __CLASS__, 'handle_bulk' ), 10, 3 );
			}
		}
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
	}

	/**
	 * Adds the column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key || 'name' === $key ) {
				$out['llmpulse_citations'] = '<span title="' . esc_attr__( 'AI answers citing this page in the last 90 days (LLM Pulse)', 'llm-pulse' ) . '">' . esc_html__( 'AI citations', 'llm-pulse' ) . '</span>';
			}
		}
		if ( ! isset( $out['llmpulse_citations'] ) ) {
			$out['llmpulse_citations'] = esc_html__( 'AI citations', 'llm-pulse' );
		}
		return $out;
	}

	/**
	 * Renders the cell.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post.
	 */
	public static function cell( $column, $post_id ) {
		if ( 'llmpulse_citations' !== $column ) {
			return;
		}
		$count  = get_post_meta( $post_id, CitationSync::META_COUNT, true );
		$models = get_post_meta( $post_id, CitationSync::META_MODELS, true );
		if ( '' === $count ) {
			echo '<span class="llmpulse-cite-count is-zero" title="' . esc_attr__( 'Not synced yet', 'llm-pulse' ) . '">–</span>';
			return;
		}
		$count = (int) $count;
		echo '<span class="llmpulse-cite-count' . ( $count ? '' : ' is-zero' ) . '" data-count="' . esc_attr( $count ) . '">' . esc_html( number_format_i18n( $count ) ) . '</span>';
		if ( is_array( $models ) && $models ) {
			echo '<span class="llmpulse-cite-models">';
			foreach ( array_slice( $models, 0, 5, true ) as $model => $n ) {
				$logo = I18n::model_logo( $model );
				if ( $logo ) {
					echo '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( I18n::model( $model ) ) . '" title="' . esc_attr( I18n::model( $model ) . ': ' . number_format_i18n( (int) $n ) ) . '" />';
				}
			}
			echo '</span>';
		}
	}

	/**
	 * Sortable column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function sortable( $columns ) {
		$columns['llmpulse_citations'] = 'llmpulse_citations';
		return $columns;
	}

	/**
	 * Sorts by the synced meta.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function sort( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || 'llmpulse_citations' !== $query->get( 'orderby' ) ) {
			return;
		}
		add_filter( 'posts_clauses', array( __CLASS__, 'sort_clauses' ), 10, 2 );
	}

	/**
	 * ORDER BY the synced count; posts never synced rank below zero. A meta_query with
	 * EXISTS OR NOT EXISTS would join every meta row of the post and sort by an
	 * unrelated value (such as _edit_lock) for posts without a count.
	 *
	 * @param array     $clauses Query clauses.
	 * @param \WP_Query $query   Query.
	 * @return array
	 */
	public static function sort_clauses( $clauses, $query ) {
		if ( ! $query->is_main_query() || 'llmpulse_citations' !== $query->get( 'orderby' ) ) {
			return $clauses;
		}
		global $wpdb;
		$clauses['join']   .= $wpdb->prepare( " LEFT JOIN {$wpdb->postmeta} AS llmpulse_cite ON ( {$wpdb->posts}.ID = llmpulse_cite.post_id AND llmpulse_cite.meta_key = %s )", CitationSync::META_COUNT );
		$clauses['orderby'] = 'asc' === strtolower( (string) $query->get( 'order' ) )
			? "COALESCE( CAST( llmpulse_cite.meta_value AS SIGNED ), -1 ) ASC, {$wpdb->posts}.post_date DESC"
			: "COALESCE( CAST( llmpulse_cite.meta_value AS SIGNED ), -1 ) DESC, {$wpdb->posts}.post_date DESC";
		return $clauses;
	}

	/**
	 * Post states for drafts written by LLM Pulse.
	 *
	 * @param array    $states States.
	 * @param \WP_Post $post   Post.
	 * @return array
	 */
	public static function states( $states, $post ) {
		$origin = get_post_meta( $post->ID, '_llmpulse_origin', true );
		if ( 'geo_writer' === $origin ) {
			$states['llmpulse'] = __( 'GEO Writer', 'llm-pulse' );
		}
		return $states;
	}

	/**
	 * Row action: AI insights.
	 *
	 * @param array    $actions Actions.
	 * @param \WP_Post $post    Post.
	 * @return array
	 */
	public static function row_actions( $actions, $post ) {
		if ( 'publish' === $post->post_status && in_array( $post->post_type, self::post_types(), true ) ) {
			$actions['llmpulse'] = '<a href="' . esc_url( View::page_url( 'content', array( 'post' => $post->ID ) ) ) . '">' . esc_html__( 'AI insights', 'llm-pulse' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Bulk actions.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		$actions['llmpulse_optimize'] = __( 'Optimize for AI with GEO Writer', 'llm-pulse' );
		$actions['llmpulse_track']    = __( 'Track citations in an LLM Pulse URL list', 'llm-pulse' );
		return $actions;
	}

	/**
	 * Handles bulk actions.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      Post ids.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( ! in_array( $action, array( 'llmpulse_optimize', 'llmpulse_track' ), true ) || ! Capabilities::can_write() ) {
			return $redirect;
		}
		$ids = array_values(
			array_filter(
				array_map( 'intval', (array) $ids ),
				static function ( $id ) {
					return current_user_can( 'edit_post', $id ) && 'publish' === get_post_status( $id );
				}
			)
		);
		$redirect = remove_query_arg( array( 'llmpulse_done', 'llmpulse_error', 'llmpulse_bulk' ), $redirect );
		try {
			if ( 'llmpulse_track' === $action ) {
				$result = self::add_to_url_list( $ids );
				// Adding to the list answers added and updated; creating the list, entries_added.
				$done = isset( $result['entries_added'] ) ? (int) $result['entries_added'] : (int) $result['added'] + (int) $result['updated'];
				return add_query_arg(
					array(
						'llmpulse_bulk' => 'track',
						'llmpulse_done' => $done,
					),
					$redirect
				);
			}
			$done = 0;
			foreach ( array_slice( $ids, 0, 10 ) as $id ) {
				$post = get_post( $id );
				$task = Api::post(
					'/intelligence_tasks',
					array(
						'project_id'           => Api::pid(),
						'task_type'            => 'update',
						'custom_topic'         => wp_strip_all_tags( get_the_title( $post ) ),
						'existing_content'     => wp_strip_all_tags( (string) $post->post_content ),
						'existing_content_url' => get_permalink( $post ),
						'output_language_code' => I18n::post_language( $id ),
					)
				);
				update_post_meta( $id, '_llmpulse_pending_task', \LLMPulse\Api\Api::task_ref( $task ) );
				++$done;
			}
			return add_query_arg(
				array(
					'llmpulse_bulk' => 'optimize',
					'llmpulse_done' => $done,
				),
				$redirect
			);
		} catch ( ApiError $e ) {
			return add_query_arg( 'llmpulse_error', rawurlencode( $e->error_code ), $redirect );
		}
	}

	/**
	 * Adds post URLs to the site's URL list (creating it when needed).
	 *
	 * @param int[] $ids     Posts.
	 * @param int   $list_id List id (0 = the site's default list).
	 * @return array
	 */
	public static function add_to_url_list( array $ids, $list_id = 0 ) {
		$entries = array();
		foreach ( $ids as $id ) {
			$entries[] = array(
				'value'      => get_permalink( $id ),
				'match_type' => 'url',
				'added_on'   => get_the_date( 'Y-m-d', $id ),
				'channel'    => 'wordpress',
			);
		}
		if ( ! $entries ) {
			return array(
				'added'   => 0,
				'updated' => 0,
			);
		}
		if ( ! $list_id ) {
			$list_id = (int) get_option( 'llmpulse_url_list_id', 0 );
		}
		if ( $list_id ) {
			try {
				return Api::post(
					'/url_lists/' . $list_id . '/entries',
					array(
						'project_id' => Api::pid(),
						'entries'    => $entries,
					)
				);
			} catch ( ApiError $e ) {
				if ( 'ERR_NOT_FOUND' !== $e->error_code ) {
					throw $e;
				}
			}
		}
		/* translators: %s: site name. */
		$name    = sprintf( __( 'WordPress: %s', 'llm-pulse' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		$created = Api::post(
			'/url_lists',
			array(
				'project_id'  => Api::pid(),
				'name'        => $name . ' (' . wp_date( 'Y-m-d H:i' ) . ')',
				'description' => __( 'Pages tracked from WordPress with the LLM Pulse plugin.', 'llm-pulse' ),
				'entries'     => $entries,
				'match_type'  => 'url',
			)
		);
		$id = isset( $created['url_list']['id'] ) ? (int) $created['url_list']['id'] : 0;
		if ( $id ) {
			update_option( 'llmpulse_url_list_id', $id, false );
		}
		return $created;
	}

	/**
	 * Notice after bulk actions.
	 */
	public static function bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( ( isset( $_GET['llmpulse_error'] ) || isset( $_GET['llmpulse_bulk'] ) ) && isset( $_SERVER['REQUEST_URI'] ) ) {
			// As edit.php does for its own messages: the list table builds its sort links from the request URI.
			$uri                    = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
			$_SERVER['REQUEST_URI'] = wp_slash( remove_query_arg( self::removable_args( array() ), $uri ) );
		}
		if ( isset( $_GET['llmpulse_error'] ) ) {
			$e = new ApiError( sanitize_text_field( wp_unslash( $_GET['llmpulse_error'] ) ) );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( \LLMPulse\Support\Errors::describe( $e )['message'] ) . '</p></div>';
			return;
		}
		if ( ! isset( $_GET['llmpulse_bulk'], $_GET['llmpulse_done'] ) ) {
			return;
		}
		$done = absint( wp_unslash( $_GET['llmpulse_done'] ) );
		$kind = sanitize_key( wp_unslash( $_GET['llmpulse_bulk'] ) );
		// phpcs:enable
		if ( 'optimize' === $kind ) {
			/* translators: %d: number of posts. */
			$msg = sprintf( _n( 'GEO Writer is optimizing %d post. Open it in the editor to review and apply the changes.', 'GEO Writer is optimizing %d posts. Open them in the editor to review and apply the changes.', $done, 'llm-pulse' ), $done );
		} else {
			/* translators: %d: number of URLs. */
			$msg = sprintf( _n( '%d URL is now tracked in your LLM Pulse URL list.', '%d URLs are now tracked in your LLM Pulse URL list.', $done, 'llm-pulse' ), $done );
		}
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . ' <a href="' . esc_url( View::page_url( 'optimize' === $kind ? 'geo-writer' : 'sources', 'optimize' === $kind ? array() : array( 'tab' => 'lists' ) ) ) . '">' . esc_html__( 'Open', 'llm-pulse' ) . '</a></p></div>';
	}
}
