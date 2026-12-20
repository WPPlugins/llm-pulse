<?php
/**
 * LLM Pulse terminology, AI model names, locale helpers and multilingual-site
 * awareness (Polylang, WPML).
 *
 * Metric names follow LLM Pulse's Localization::Terminology in every locale:
 * Mention Rate, AI Visibility Score, Share of Voice, Mentions, Citations.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Labels and locale utilities.
 */
final class I18n {

	/**
	 * Translated metric label.
	 *
	 * @param string $metric API metric key or alias.
	 * @return string
	 */
	public static function metric( $metric ) {
		switch ( $metric ) {
			case 'mention_rate':
			case 'visibility':
				return __( 'Mention Rate', 'llm-pulse' );
			case 'ai_visibility_score':
			case 'weighted_visibility':
				return __( 'AI Visibility Score', 'llm-pulse' );
			case 'share_of_voice':
			case 'sov':
				return __( 'Share of Voice', 'llm-pulse' );
			case 'mentions':
				return __( 'Mentions', 'llm-pulse' );
			case 'citations':
				return __( 'Citations', 'llm-pulse' );
			case 'responses':
				return __( 'Responses', 'llm-pulse' );
			case 'citation_rate':
				return __( 'Citation Rate', 'llm-pulse' );
			case 'avg_position':
				return __( 'Position', 'llm-pulse' );
			case 'avg_mention_position':
				return __( 'Avg Mention Position', 'llm-pulse' );
			case 'net_sentiment':
				return __( 'Net Sentiment', 'llm-pulse' );
			case 'total_responses':
			case 'responses_citing':
				return __( 'Citing Responses', 'llm-pulse' );
			case 'total_citations':
				return __( 'Citations', 'llm-pulse' );
		}
		return ucwords( str_replace( '_', ' ', (string) $metric ) );
	}

	/**
	 * Short explanation of a metric for tooltips.
	 *
	 * @param string $metric Metric.
	 * @return string
	 */
	public static function metric_help( $metric ) {
		switch ( $metric ) {
			case 'mention_rate':
			case 'visibility':
				return __( 'Share of AI answers that mention your brand.', 'llm-pulse' );
			case 'ai_visibility_score':
			case 'weighted_visibility':
				return __( 'Position-weighted visibility: earlier mentions in an answer count more.', 'llm-pulse' );
			case 'share_of_voice':
				return __( 'Your mentions divided by the mentions of your brand and your competitors.', 'llm-pulse' );
			case 'mentions':
				return __( 'How many times AI answers named your brand.', 'llm-pulse' );
			case 'citations':
				return __( 'AI answers that link to your site as a source.', 'llm-pulse' );
			case 'citation_rate':
				return __( 'Share of AI answers that cite your site.', 'llm-pulse' );
			case 'avg_mention_position':
				return __( 'Average position of your brand among the brands an answer names. Lower is better.', 'llm-pulse' );
		}
		return '';
	}

	/**
	 * Display name of an AI model (product names are not translated).
	 *
	 * @param string $model Model key.
	 * @return string
	 */
	public static function model( $model ) {
		$names = array(
			'chatgpt'      => 'ChatGPT',
			'perplexity'   => 'Perplexity',
			'ai_mode'      => 'Google AI Mode',
			'ai_overview'  => 'Google AI Overviews',
			'gemini'       => 'Gemini',
			'copilot'      => 'Copilot',
			'amazon_rufus' => 'Amazon Rufus',
			'claude'       => 'Claude',
			'grok'         => 'Grok',
			'deepseek'     => 'DeepSeek',
			'naver_ai'     => 'Naver AI Briefing',
			'naver_ai_tab' => 'Naver AI Tab',
			'baidu_ai'     => 'Baidu AI',
			'meta_ai'      => 'Meta AI',
			'qwen'         => 'Qwen',
			'doubao'       => 'Doubao',
			'bing_ai_mode' => 'Bing AI Mode',
		);
		return isset( $names[ $model ] ) ? $names[ $model ] : ucwords( str_replace( '_', ' ', (string) $model ) );
	}

	/**
	 * Every model key the API knows.
	 *
	 * @return string[]
	 */
	public static function models() {
		return array( 'chatgpt', 'perplexity', 'ai_mode', 'ai_overview', 'gemini', 'copilot', 'amazon_rufus', 'claude', 'grok', 'deepseek', 'naver_ai', 'baidu_ai', 'meta_ai', 'naver_ai_tab', 'qwen', 'doubao', 'bing_ai_mode' );
	}

	/**
	 * Logo URL of a model, when the plugin ships one.
	 *
	 * @param string $model Model key.
	 * @return string
	 */
	public static function model_logo( $model ) {
		$model = sanitize_key( $model );
		$file  = 'assets/img/models/' . $model . '.png';
		return file_exists( LLMPULSE_DIR . $file ) ? LLMPULSE_URL . $file : '';
	}

	/**
	 * Language name in the admin's language.
	 *
	 * @param string $code ISO 639-1.
	 * @return string
	 */
	public static function language( $code ) {
		$code = (string) $code;
		if ( '' === $code ) {
			return '';
		}
		if ( class_exists( '\Locale' ) ) {
			$name = \Locale::getDisplayLanguage( $code, determine_locale() );
			if ( $name && $name !== $code ) {
				return function_exists( 'mb_convert_case' ) ? mb_convert_case( mb_substr( $name, 0, 1 ), MB_CASE_UPPER ) . mb_substr( $name, 1 ) : ucfirst( $name );
			}
		}
		return strtoupper( $code );
	}

	/**
	 * Country name in the admin's language.
	 *
	 * @param string $code ISO 3166-1 alpha-2.
	 * @return string
	 */
	public static function country( $code ) {
		$code = strtoupper( (string) $code );
		if ( '' === $code ) {
			return '';
		}
		if ( class_exists( '\Locale' ) ) {
			$name = \Locale::getDisplayRegion( 'und-' . $code, determine_locale() );
			if ( $name && $name !== $code ) {
				return $name;
			}
		}
		return $code;
	}

	/**
	 * Two-letter language of the site (en for en_US).
	 *
	 * @return string
	 */
	public static function site_language() {
		return strtolower( substr( get_locale(), 0, 2 ) );
	}

	/**
	 * Two-letter country of the site locale, when it has one (US for en_US).
	 *
	 * @return string
	 */
	public static function site_country() {
		$locale = get_locale();
		if ( preg_match( '/^[a-z]{2,3}_([A-Z]{2})/', $locale, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * The active multilingual plugin, if any.
	 *
	 * @return string polylang|wpml|''
	 */
	public static function multilingual_plugin() {
		if ( function_exists( 'pll_get_post_language' ) ) {
			return 'polylang';
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return 'wpml';
		}
		return '';
	}

	/**
	 * Two-letter language of a post on a multilingual site, else the site language.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function post_language( $post_id ) {
		$plugin = self::multilingual_plugin();
		if ( 'polylang' === $plugin ) {
			$slug = pll_get_post_language( (int) $post_id, 'slug' );
			if ( $slug ) {
				return strtolower( substr( $slug, 0, 2 ) );
			}
		} elseif ( 'wpml' === $plugin ) {
			$details = apply_filters( 'wpml_post_language_details', null, (int) $post_id );
			if ( is_array( $details ) && ! empty( $details['language_code'] ) ) {
				return strtolower( substr( $details['language_code'], 0, 2 ) );
			}
		}
		return self::site_language();
	}

	/**
	 * Languages the site publishes in (two-letter codes).
	 *
	 * @return string[]
	 */
	public static function site_languages() {
		$plugin = self::multilingual_plugin();
		if ( 'polylang' === $plugin && function_exists( 'pll_languages_list' ) ) {
			$list = pll_languages_list( array( 'fields' => 'slug' ) );
			if ( is_array( $list ) && $list ) {
				return array_values( array_unique( array_map( static function ( $s ) { return strtolower( substr( $s, 0, 2 ) ); }, $list ) ) );
			}
		} elseif ( 'wpml' === $plugin ) {
			$langs = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
			if ( is_array( $langs ) && $langs ) {
				return array_values( array_unique( array_map( static function ( $s ) { return strtolower( substr( $s, 0, 2 ) ); }, array_keys( $langs ) ) ) );
			}
		}
		return array( self::site_language() );
	}

	/**
	 * Labels of brand focus (brand_kind).
	 *
	 * @return array
	 */
	public static function brand_kinds() {
		return array(
			''            => __( 'All prompts', 'llm-pulse' ),
			'non_brand'   => __( 'Non-brand prompts', 'llm-pulse' ),
			'brand'       => __( 'Your brand prompts', 'llm-pulse' ),
			'brand_other' => __( 'Other brands prompts', 'llm-pulse' ),
		);
	}

	/**
	 * Labels of search intent (prompt_type).
	 *
	 * @return array
	 */
	public static function prompt_types() {
		return array(
			'informational' => __( 'Informational', 'llm-pulse' ),
			'navigational'  => __( 'Navigational', 'llm-pulse' ),
			'commercial'    => __( 'Commercial', 'llm-pulse' ),
			'transactional' => __( 'Transactional', 'llm-pulse' ),
		);
	}

	/**
	 * Generic label for an API enum value.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function status( $value ) {
		$labels = array(
			'pending'            => __( 'Pending', 'llm-pulse' ),
			'processing'         => __( 'Processing', 'llm-pulse' ),
			'review'             => __( 'In review', 'llm-pulse' ),
			'completed'          => __( 'Completed', 'llm-pulse' ),
			'in_progress'        => __( 'In progress', 'llm-pulse' ),
			'blocked'            => __( 'Failed', 'llm-pulse' ),
			'discarded'          => __( 'Discarded', 'llm-pulse' ),
			'failed'             => __( 'Failed', 'llm-pulse' ),
			'queued'             => __( 'Queued', 'llm-pulse' ),
			'running'            => __( 'Running', 'llm-pulse' ),
			'unreachable'        => __( 'Unreachable', 'llm-pulse' ),
			'active'             => __( 'Active', 'llm-pulse' ),
			'paused'             => __( 'Paused', 'llm-pulse' ),
			'archived'           => __( 'Archived', 'llm-pulse' ),
			'open'               => _x( 'Open', 'issue status', 'llm-pulse' ),
			'accepted'           => __( 'Accepted', 'llm-pulse' ),
			'fixed'              => __( 'Fixed', 'llm-pulse' ),
			'gone'               => __( 'Gone', 'llm-pulse' ),
			'pass'               => __( 'Pass', 'llm-pulse' ),
			'warn'               => __( 'Warning', 'llm-pulse' ),
			'fail'               => __( 'Fail', 'llm-pulse' ),
			'info'               => __( 'Info', 'llm-pulse' ),
			'connected'          => __( 'Connected', 'llm-pulse' ),
			'not_connected'      => __( 'Not connected', 'llm-pulse' ),
			'reconnect_required' => __( 'Reconnect required', 'llm-pulse' ),
			'imported'           => __( 'Imported', 'llm-pulse' ),
			'cited'              => __( 'Cited', 'llm-pulse' ),
			'lost'               => __( 'Lost', 'llm-pulse' ),
			'not_cited'          => __( 'Not cited', 'llm-pulse' ),
			'drafted'            => __( 'Draft created', 'llm-pulse' ),
			'sending'            => __( 'Sending', 'llm-pulse' ),
			'unknown'            => __( 'Unknown', 'llm-pulse' ),
			'critical'           => __( 'Critical', 'llm-pulse' ),
			'high'               => __( 'High', 'llm-pulse' ),
			'medium'             => __( 'Medium', 'llm-pulse' ),
			'low'                => __( 'Low', 'llm-pulse' ),
			'positive'           => __( 'Positive', 'llm-pulse' ),
			'very_positive'      => __( 'Very positive', 'llm-pulse' ),
			'neutral'            => __( 'Neutral', 'llm-pulse' ),
			'negative'           => __( 'Negative', 'llm-pulse' ),
			'very_negative'      => __( 'Very negative', 'llm-pulse' ),
			'owned'              => __( 'Your site', 'llm-pulse' ),
			'competitor'         => __( 'Competitor', 'llm-pulse' ),
			'third_party'        => __( 'Third party', 'llm-pulse' ),
			'new'                => _x( 'New', 'GEO audit issue', 'llm-pulse' ),
			'regressed'          => __( 'Back again', 'llm-pulse' ),
			'persisting'         => __( 'Not resolved', 'llm-pulse' ),
			'appeared'           => __( 'Added', 'llm-pulse' ),
			'disappeared'        => __( 'No longer checked', 'llm-pulse' ),
			'changed'            => __( 'Changed', 'llm-pulse' ),
			'pitch_project'      => __( 'Pitch project', 'llm-pulse' ),
			'project_limit'      => __( 'Over the project limit', 'llm-pulse' ),
			'prompt_limit'       => __( 'Over the prompt limit', 'llm-pulse' ),
			'owner'              => __( 'Account owner', 'llm-pulse' ),
			'member'             => __( 'Member', 'llm-pulse' ),
			'view_only'          => __( 'View only', 'llm-pulse' ),
			'full_access'        => __( 'Full access', 'llm-pulse' ),
			'custom'             => _x( 'Custom', 'team access', 'llm-pulse' ),
		);
		return isset( $labels[ $value ] ) ? $labels[ $value ] : ucfirst( str_replace( '_', ' ', (string) $value ) );
	}

	/**
	 * Labels of GEO Writer task types.
	 *
	 * @return array
	 */
	public static function task_types() {
		return array(
			'create'          => __( 'Article', 'llm-pulse' ),
			'update'          => __( 'Content update', 'llm-pulse' ),
			'brief'           => __( 'Content brief', 'llm-pulse' ),
			'pr_insights'     => __( 'PR opportunities', 'llm-pulse' ),
			'custom'          => __( 'Custom analysis', 'llm-pulse' ),
			'product_listing' => __( 'Product listing', 'llm-pulse' ),
		);
	}

	/**
	 * Labels of technical GEO report types.
	 *
	 * @return array
	 */
	public static function report_types() {
		return array(
			'agent_readiness'   => __( 'AI Agent Readiness', 'llm-pulse' ),
			'crawlability'      => __( 'Crawlability', 'llm-pulse' ),
			'schema'            => __( 'Structured data', 'llm-pulse' ),
			'content_readiness' => __( 'Content readiness', 'llm-pulse' ),
			'discoverability'   => __( 'Discoverability', 'llm-pulse' ),
			'site_structure'    => __( 'Site structure', 'llm-pulse' ),
			'robots_txt'        => __( 'robots.txt', 'llm-pulse' ),
			'llms_txt'          => __( 'llms.txt', 'llm-pulse' ),
			'ai_visibility'     => __( 'AI visibility', 'llm-pulse' ),
		);
	}

	/**
	 * Labels of recommendation types.
	 *
	 * @return array
	 */
	public static function recommendation_types() {
		return array(
			'ai_visibility'        => __( 'AI visibility', 'llm-pulse' ),
			'social_community'     => __( 'Social and community', 'llm-pulse' ),
			'brand_building'       => __( 'Brand building', 'llm-pulse' ),
			'sentiment_reputation' => __( 'Sentiment and reputation', 'llm-pulse' ),
		);
	}

	/**
	 * Labels of webhook events.
	 *
	 * @return array
	 */
	public static function webhook_events() {
		return array(
			'mention.created'             => __( 'Your brand is mentioned in a new AI answer', 'llm-pulse' ),
			'competitor_mention.created'  => __( 'A competitor is mentioned in a new AI answer', 'llm-pulse' ),
			'citation.created'            => __( 'Your site is cited in a new AI answer', 'llm-pulse' ),
			'prompt_execution.completed'  => __( 'A prompt finished running on an AI model', 'llm-pulse' ),
			'sentiment.negative_detected' => __( 'Negative sentiment about your brand detected', 'llm-pulse' ),
			'recommendation.completed'    => __( 'New recommendations are ready', 'llm-pulse' ),
			'intelligence_task.completed' => __( 'A GEO Writer task finished', 'llm-pulse' ),
			'intelligence_task.updated'   => __( 'A GEO Writer task was edited', 'llm-pulse' ),
			'geo_audit_run.completed'     => __( 'A GEO audit run finished', 'llm-pulse' ),
			'geo_audit_alert.triggered'   => __( 'A GEO audit raised an alert', 'llm-pulse' ),
			'tracking_run.completed'      => __( 'A tracking run finished (new data available)', 'llm-pulse' ),
		);
	}
}
