<?php
/**
 * Built-in catalog of AI crawlers (user-agent tokens, robots.txt tokens) and
 * AI assistant referrers. Matching runs on the front end without any API call;
 * LLM Pulse's own catalog (/dimensions/agent_bots, Scale) enriches the admin.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Tracking;

defined( 'ABSPATH' ) || exit;

/**
 * Bot and referrer catalogs.
 */
final class Bots {

	/**
	 * AI crawlers: slug => [name, company, category, ua pattern, robots token].
	 * Categories: training (model training), search (AI search index), assistant (fetches for a user).
	 *
	 * @return array
	 */
	public static function crawlers() {
		$bots = array(
			'gptbot'            => array( 'GPTBot', 'openai', 'training', 'GPTBot', 'GPTBot' ),
			'oai-searchbot'     => array( 'OAI-SearchBot', 'openai', 'search', 'OAI-SearchBot', 'OAI-SearchBot' ),
			'chatgpt-user'      => array( 'ChatGPT-User', 'openai', 'assistant', 'ChatGPT-User', 'ChatGPT-User' ),
			'claudebot'         => array( 'ClaudeBot', 'anthropic', 'training', 'ClaudeBot', 'ClaudeBot' ),
			'claude-searchbot'  => array( 'Claude-SearchBot', 'anthropic', 'search', 'Claude-SearchBot', 'Claude-SearchBot' ),
			'claude-user'       => array( 'Claude-User', 'anthropic', 'assistant', 'Claude-User', 'Claude-User' ),
			'anthropic-ai'      => array( 'anthropic-ai', 'anthropic', 'training', 'anthropic-ai', 'anthropic-ai' ),
			'perplexitybot'     => array( 'PerplexityBot', 'perplexity', 'search', 'PerplexityBot', 'PerplexityBot' ),
			'perplexity-user'   => array( 'Perplexity-User', 'perplexity', 'assistant', 'Perplexity-User', 'Perplexity-User' ),
			'google-extended'   => array( 'Google-Extended', 'google', 'training', '', 'Google-Extended' ),
			'googleother'       => array( 'GoogleOther', 'google', 'training', 'GoogleOther', 'GoogleOther' ),
			'google-vertex'     => array( 'Google-CloudVertexBot', 'google', 'assistant', 'Google-CloudVertexBot', 'Google-CloudVertexBot' ),
			'applebot-extended' => array( 'Applebot-Extended', 'apple', 'training', '', 'Applebot-Extended' ),
			'meta-externalagent' => array( 'Meta-ExternalAgent', 'meta', 'training', 'meta-externalagent', 'meta-externalagent' ),
			'meta-externalfetcher' => array( 'Meta-ExternalFetcher', 'meta', 'assistant', 'meta-externalfetcher', 'meta-externalfetcher' ),
			'bytespider'        => array( 'Bytespider', 'bytedance', 'training', 'Bytespider', 'Bytespider' ),
			'amazonbot'         => array( 'Amazonbot', 'amazon', 'search', 'Amazonbot', 'Amazonbot' ),
			'ccbot'             => array( 'CCBot', 'commoncrawl', 'training', 'CCBot', 'CCBot' ),
			'cohere-ai'         => array( 'cohere-ai', 'cohere', 'training', 'cohere-ai', 'cohere-ai' ),
			'duckassistbot'     => array( 'DuckAssistBot', 'duckduckgo', 'assistant', 'DuckAssistBot', 'DuckAssistBot' ),
			'mistralai-user'    => array( 'MistralAI-User', 'mistral', 'assistant', 'MistralAI-User', 'MistralAI-User' ),
			'youbot'            => array( 'YouBot', 'you', 'search', 'YouBot', 'YouBot' ),
			'timpibot'          => array( 'Timpibot', 'timpi', 'training', 'Timpibot', 'Timpibot' ),
		);
		/**
		 * Filters the AI crawler catalog.
		 *
		 * @param array $bots slug => [name, company, category, ua pattern, robots token].
		 */
		return apply_filters( 'llmpulse_ai_crawlers', $bots );
	}

	/**
	 * The crawler a user agent belongs to.
	 *
	 * @param string $user_agent User agent.
	 * @return array|null { slug, name, company, category }
	 */
	public static function match_crawler( $user_agent ) {
		$user_agent = (string) $user_agent;
		if ( '' === $user_agent ) {
			return null;
		}
		foreach ( self::crawlers() as $slug => $bot ) {
			if ( '' !== $bot[3] && false !== stripos( $user_agent, $bot[3] ) ) {
				return array(
					'slug'     => $slug,
					'name'     => $bot[0],
					'company'  => $bot[1],
					'category' => $bot[2],
				);
			}
		}
		return null;
	}

	/**
	 * AI assistant referrers: host => [source slug, display name].
	 *
	 * @return array
	 */
	public static function referrers() {
		$hosts = array(
			'chatgpt.com'             => array( 'chatgpt', 'ChatGPT' ),
			'chat.openai.com'         => array( 'chatgpt', 'ChatGPT' ),
			'perplexity.ai'           => array( 'perplexity', 'Perplexity' ),
			'gemini.google.com'       => array( 'gemini', 'Gemini' ),
			'bard.google.com'         => array( 'gemini', 'Gemini' ),
			'claude.ai'               => array( 'claude', 'Claude' ),
			'copilot.microsoft.com'   => array( 'copilot', 'Copilot' ),
			'copilot.cloud.microsoft' => array( 'copilot', 'Copilot' ),
			'chat.deepseek.com'       => array( 'deepseek', 'DeepSeek' ),
			'grok.com'                => array( 'grok', 'Grok' ),
			'meta.ai'                 => array( 'meta_ai', 'Meta AI' ),
			'chat.mistral.ai'         => array( 'mistral', 'Le Chat' ),
			'you.com'                 => array( 'you', 'You.com' ),
			'phind.com'               => array( 'phind', 'Phind' ),
			'poe.com'                 => array( 'poe', 'Poe' ),
			'chat.qwen.ai'            => array( 'qwen', 'Qwen' ),
			'kimi.com'                => array( 'kimi', 'Kimi' ),
		);
		/**
		 * Filters the AI referrer catalog.
		 *
		 * @param array $hosts host => [source slug, display name].
		 */
		return apply_filters( 'llmpulse_ai_referrers', $hosts );
	}

	/**
	 * AI source of a referrer URL or utm_source value.
	 *
	 * @param string $referrer   Referrer URL.
	 * @param string $utm_source utm_source value.
	 * @return array|null { source, name, host }
	 */
	public static function match_referrer( $referrer, $utm_source = '' ) {
		$catalog = self::referrers();
		$host    = strtolower( (string) wp_parse_url( (string) $referrer, PHP_URL_HOST ) );
		$host    = preg_replace( '/^www\./', '', $host );
		foreach ( array( $host, strtolower( preg_replace( '#^https?://#', '', (string) $utm_source ) ) ) as $candidate ) {
			if ( '' === $candidate ) {
				continue;
			}
			foreach ( $catalog as $known => $info ) {
				if ( $candidate === $known || substr( $candidate, -strlen( '.' . $known ) ) === '.' . $known ) {
					return array(
						'source' => $info[0],
						'name'   => $info[1],
						'host'   => $candidate,
					);
				}
			}
			// utm_source=chatgpt, perplexity, etc.
			foreach ( $catalog as $known => $info ) {
				if ( $candidate === $info[0] ) {
					return array(
						'source' => $info[0],
						'name'   => $info[1],
						'host'   => $candidate,
					);
				}
			}
		}
		return null;
	}

	/**
	 * Display name of a referrer source slug.
	 *
	 * @param string $source Slug.
	 * @return string
	 */
	public static function source_name( $source ) {
		foreach ( self::referrers() as $info ) {
			if ( $info[0] === $source ) {
				return $info[1];
			}
		}
		return ucfirst( (string) $source );
	}

	/**
	 * Company display names.
	 *
	 * @param string $company Slug.
	 * @return string
	 */
	public static function company_name( $company ) {
		$names = array(
			'openai'      => 'OpenAI',
			'anthropic'   => 'Anthropic',
			'perplexity'  => 'Perplexity',
			'google'      => 'Google',
			'apple'       => 'Apple',
			'meta'        => 'Meta',
			'bytedance'   => 'ByteDance',
			'amazon'      => 'Amazon',
			'commoncrawl' => 'Common Crawl',
			'cohere'      => 'Cohere',
			'duckduckgo'  => 'DuckDuckGo',
			'mistral'     => 'Mistral AI',
			'you'         => 'You.com',
			'timpi'       => 'Timpi',
		);
		return isset( $names[ $company ] ) ? $names[ $company ] : ucfirst( (string) $company );
	}

	/**
	 * Category labels.
	 *
	 * @param string $category Category.
	 * @return string
	 */
	public static function category_label( $category ) {
		switch ( $category ) {
			case 'training':
				return __( 'Model training', 'llm-pulse' );
			case 'search':
				return __( 'AI search index', 'llm-pulse' );
			case 'assistant':
				return __( 'Live fetch for a user', 'llm-pulse' );
		}
		return (string) $category;
	}
}
