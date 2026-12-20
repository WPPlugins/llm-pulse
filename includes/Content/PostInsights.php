<?php
/**
 * Everything LLM Pulse knows about one post: AI citations of its URL (by
 * model, over time), the prompts and answers that cite it, whether the cited
 * page mentions the brand or competitors, AI crawler visits and AI referrals.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Content;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;
use LLMPulse\Tracking\BotTracker;
use LLMPulse\Tracking\Bots;
use LLMPulse\Tracking\ReferralTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Per-post insights for the editor sidebar, metabox and admin bar.
 */
final class PostInsights {

	/**
	 * Insights of a post.
	 *
	 * @param int $post_id Post.
	 * @return array
	 */
	public static function get( $post_id ) {
		$post      = get_post( $post_id );
		$published = $post && 'publish' === $post->post_status;
		$url       = $published ? get_permalink( $post ) : '';
		$from      = gmdate( 'Y-m-d', time() - 89 * DAY_IN_SECONDS );
		$out       = array(
			'post_id'    => (int) $post_id,
			'published'  => $published,
			'url'        => $url,
			'url_sha256' => $url ? Url::sha( $url ) : '',
			'language'   => I18n::post_language( $post_id ),
			'cited'      => false,
			'stats'      => null,
			'models'     => array(),
			'series'     => array(),
			'prompts'    => array(),
			'page'       => null,
			'bots'       => array(),
			'referrals'  => array(),
			'task'       => self::pending_task( $post_id ),
			'app_url'    => '',
			'error'      => null,
		);
		if ( $url ) {
			try {
				$detail          = Api::get(
					'/citation_intelligence/urls/' . $out['url_sha256'],
					array(
						'from'           => $from,
						'include_series' => 'true',
					),
					HOUR_IN_SECONDS
				);
				$out['cited']    = true;
				$stats           = isset( $detail['stats'] ) ? $detail['stats'] : array();
				$out['stats']    = array(
					'responses'     => isset( $stats['total_responses'] ) ? (int) $stats['total_responses'] : 0,
					'citations'     => isset( $stats['total_citations'] ) ? (int) $stats['total_citations'] : 0,
					'citation_rate' => isset( $stats['citation_rate'] ) ? (float) $stats['citation_rate'] : null,
					'avg_position'  => isset( $stats['avg_citation_position'] ) ? $stats['avg_citation_position'] : null,
					'first_seen'    => isset( $stats['first_seen_at'] ) ? Format::date( $stats['first_seen_at'] ) : '',
					'last_seen'     => isset( $stats['last_seen_at'] ) ? Format::ago( $stats['last_seen_at'] ) : '',
				);
				foreach ( isset( $stats['models'] ) && is_array( $stats['models'] ) ? $stats['models'] : array() as $model => $count ) {
					if ( (int) $count > 0 ) {
						$out['models'][] = array(
							'model' => $model,
							'label' => I18n::model( $model ),
							'logo'  => I18n::model_logo( $model ),
							'count' => (int) $count,
						);
					}
				}
				usort(
					$out['models'],
					static function ( $a, $b ) {
						return $b['count'] - $a['count'];
					}
				);
				if ( ! empty( $detail['citation_series']['data'] ) ) {
					$out['series'] = \LLMPulse\Support\Metrics::by_cadence( (array) $detail['citation_series']['data'] );
				}
				$pd = isset( $detail['page_details'] ) ? $detail['page_details'] : array();
				if ( $pd ) {
					$pm          = isset( $pd['page_mentions'] ) ? $pd['page_mentions'] : array();
					$out['page'] = array(
						'brand_mentioned'      => isset( $pm['brand_mentioned'] ) ? $pm['brand_mentioned'] : null,
						'competitor_mentioned' => isset( $pm['competitor_mentioned'] ) ? $pm['competitor_mentioned'] : null,
						'gap_status'           => isset( $pm['content_gap_status'] ) ? $pm['content_gap_status'] : '',
						'last_crawled'         => isset( $pd['page_cache']['last_crawled_at'] ) ? Format::ago( $pd['page_cache']['last_crawled_at'] ) : '',
						'competitors'          => array_values(
							array_unique(
								array_filter(
									array_map(
										static function ( $b ) {
											return is_array( $b ) && isset( $b['actor_type'], $b['name'] ) && 'competitor' === $b['actor_type'] && is_string( $b['name'] ) ? $b['name'] : '';
										},
										isset( $pm['brands'] ) && is_array( $pm['brands'] ) ? $pm['brands'] : array()
									)
								)
							)
						),
					);
				}
				$occ = Api::get(
					'/citation_intelligence/urls/' . $out['url_sha256'] . '/occurrences',
					array(
						'from'     => $from,
						'per_page' => 10,
					),
					HOUR_IN_SECONDS
				);
				$seen = array();
				foreach ( isset( $occ['data'] ) ? $occ['data'] : array() as $row ) {
					$key = $row['prompt_id'] . '|' . $row['model'];
					if ( isset( $seen[ $key ] ) ) {
						continue;
					}
					$seen[ $key ]     = true;
					$out['prompts'][] = array(
						'prompt_id' => (int) $row['prompt_id'],
						'text'      => $row['prompt_text'],
						'model'     => $row['model'],
						'model_label' => I18n::model( $row['model'] ),
						'position'  => isset( $row['citation_position'] ) ? (int) $row['citation_position'] : 0,
						'when'      => isset( $row['executed_at'] ) ? Format::ago( $row['executed_at'] ) : '',
						'answer_url' => admin_url( 'admin.php?page=llmpulse-answers&answer=' . (int) $row['answer_id'] ),
					);
				}
				$out['app_url'] = Settings::app_url( '/app/citations', array( 'url_sha256' => $out['url_sha256'] ) );
			} catch ( ApiError $e ) {
				if ( 'ERR_NOT_FOUND' !== $e->error_code ) {
					$out['error'] = \LLMPulse\Support\Errors::for_json( $e );
				}
			}
		}
		foreach ( BotTracker::for_post( $post_id, 30 ) as $row ) {
			$bots          = Bots::crawlers();
			$out['bots'][] = array(
				'bot'       => $row['bot'],
				'name'      => isset( $bots[ $row['bot'] ] ) ? $bots[ $row['bot'] ][0] : $row['bot'],
				'hits'      => (int) $row['hits'],
				'last_seen' => Format::ago( strtotime( $row['last_seen'] . ' UTC' ) ),
			);
		}
		foreach ( ReferralTracker::for_post( $post_id, 30 ) as $row ) {
			$out['referrals'][] = array(
				'source' => $row['source'],
				'name'   => Bots::source_name( $row['source'] ),
				'visits' => (int) $row['visits'],
			);
		}
		return $out;
	}

	/**
	 * The GEO Writer update in flight for this post, if any.
	 *
	 * @param int $post_id Post.
	 * @return array|null
	 */
	private static function pending_task( $post_id ) {
		$id = get_post_meta( $post_id, '_llmpulse_pending_task', true );
		if ( ! $id ) {
			return null;
		}
		try {
			$task = Api::fresh( '/intelligence_tasks/' . rawurlencode( (string) $id ) );
		} catch ( ApiError $e ) {
			return null;
		}
		$out = array(
			'id'           => $id,
			'status'       => isset( $task['status'] ) ? $task['status'] : '',
			'status_label' => I18n::status( isset( $task['status'] ) ? $task['status'] : '' ),
			'title'        => isset( $task['title'] ) ? $task['title'] : '',
			'result'       => null,
		);
		if ( Api::task_ready( $task ) ) {
			$data          = $task['result_data'];
			$out['result'] = array(
				'assessment' => isset( $data['overall_assessment'] ) ? $data['overall_assessment'] : '',
				'score'      => isset( $data['visibility_score'] ) ? $data['visibility_score'] : null,
				'updates'    => isset( $data['priority_updates'] ) && is_array( $data['priority_updates'] ) ? array_slice( $data['priority_updates'], 0, 8 ) : array(),
				'additions'  => array(),
				'seo'        => isset( $data['seo_updates'] ) ? $data['seo_updates'] : array(),
			);
			foreach ( isset( $data['content_additions'] ) && is_array( $data['content_additions'] ) ? $data['content_additions'] : array() as $i => $add ) {
				$out['result']['additions'][] = array(
					'index'     => $i,
					'topic'     => isset( $add['topic'] ) ? $add['topic'] : '',
					'placement' => isset( $add['suggested_placement'] ) ? $add['suggested_placement'] : '',
					'blocks'    => \LLMPulse\Support\Markdown::serialize(
						array(
							'type'  => 'heading',
							'level' => 2,
							'text'  => isset( $add['topic'] ) ? (string) $add['topic'] : '',
						)
					) . \LLMPulse\Support\Markdown::to_blocks( isset( $add['draft_content'] ) ? (string) $add['draft_content'] : '' ),
					'text'      => isset( $add['draft_content'] ) ? $add['draft_content'] : '',
				);
			}
		}
		return $out;
	}
}
