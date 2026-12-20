<?php
/**
 * Daily sync of the site's own URLs cited by AI answers into post meta, so the
 * Posts, Pages and Products lists can show (and sort by) AI citations without
 * calling the API on every page load.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Content;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Owned citations => post meta.
 */
final class CitationSync {

	const META_COUNT  = '_llmpulse_citations';
	const META_MODELS = '_llmpulse_citation_models';
	const META_LAST   = '_llmpulse_citation_last_seen';
	const OPTION      = 'llmpulse_citation_sync';

	/**
	 * Hooks (nothing at load: the job is scheduled by Cron\Scheduler).
	 */
	public static function register() {}

	/**
	 * Runs the sync.
	 *
	 * @return array Summary.
	 */
	public static function run() {
		if ( ! Settings::is_connected() || ! Settings::get( 'citation_sync', true ) ) {
			return array();
		}
		$from     = gmdate( 'Y-m-d', time() - 89 * DAY_IN_SECONDS );
		$by_post  = array();
		$unmapped = array();
		$urls     = 0;
		try {
			for ( $page = 1; $page <= 10; $page++ ) {
				$data = Api::fresh(
					'/citation_intelligence/groups',
					array(
						'view'        => 'url',
						'source_type' => 'owned',
						'from'        => $from,
						'order'       => 'total_responses',
						'direction'   => 'desc',
						'per_page'    => 100,
						'page'        => $page,
					)
				);
				$rows = isset( $data['data'] ) ? $data['data'] : array();
				foreach ( $rows as $row ) {
					++$urls;
					$url     = isset( $row['url'] ) ? $row['url'] : '';
					$post_id = Url::to_post_id( $url );
					if ( ! $post_id ) {
						if ( count( $unmapped ) < 25 ) {
							$unmapped[] = array(
								'url'       => $url,
								'responses' => isset( $row['total_responses'] ) ? (int) $row['total_responses'] : 0,
							);
						}
						continue;
					}
					if ( ! isset( $by_post[ $post_id ] ) ) {
						$by_post[ $post_id ] = array(
							'count'  => 0,
							'models' => array(),
							'last'   => '',
						);
					}
					$by_post[ $post_id ]['count'] += isset( $row['total_responses'] ) ? (int) $row['total_responses'] : 0;
					// model => answers citing the URL in that model.
					foreach ( isset( $row['models'] ) && is_array( $row['models'] ) ? $row['models'] : array() as $model => $count ) {
						if ( (int) $count > 0 ) {
							$by_post[ $post_id ]['models'][ $model ] = ( isset( $by_post[ $post_id ]['models'][ $model ] ) ? $by_post[ $post_id ]['models'][ $model ] : 0 ) + (int) $count;
						}
					}
					if ( ! empty( $row['last_seen_at'] ) && $row['last_seen_at'] > $by_post[ $post_id ]['last'] ) {
						$by_post[ $post_id ]['last'] = $row['last_seen_at'];
					}
				}
				$total = isset( $data['total'] ) ? (int) $data['total'] : 0;
				if ( count( $rows ) < 100 || $page * 100 >= $total ) {
					break;
				}
			}
		} catch ( ApiError $e ) {
			update_option(
				self::OPTION,
				array(
					'time'  => time(),
					'error' => $e->error_code,
				),
				false
			);
			return array( 'error' => $e->error_code );
		}

		// Reset posts that are no longer cited.
		$previous = get_posts(
			array(
				'post_type'   => 'any',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_key'    => self::META_COUNT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- small daily job.
			)
		);
		foreach ( $previous as $id ) {
			if ( ! isset( $by_post[ $id ] ) ) {
				update_post_meta( $id, self::META_COUNT, 0 );
				update_post_meta( $id, self::META_MODELS, array() );
			}
		}
		foreach ( $by_post as $id => $info ) {
			arsort( $info['models'] );
			update_post_meta( $id, self::META_COUNT, (int) $info['count'] );
			update_post_meta( $id, self::META_MODELS, $info['models'] );
			update_post_meta( $id, self::META_LAST, $info['last'] );
		}
		$summary = array(
			'time'     => time(),
			'urls'     => $urls,
			'mapped'   => count( $by_post ),
			'unmapped' => $unmapped,
			'error'    => '',
		);
		update_option( self::OPTION, $summary, false );
		/**
		 * Fires after the citation sync.
		 *
		 * @param array $summary Summary.
		 */
		do_action( 'llmpulse_citations_synced', $summary );
		return $summary;
	}

	/**
	 * Last run summary.
	 *
	 * @return array
	 */
	public static function last() {
		$last = get_option( self::OPTION, array() );
		return is_array( $last ) ? $last : array();
	}
}
