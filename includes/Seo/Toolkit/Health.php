<?php
/**
 * SEO health checklist: the basics that decide whether search engines and AI
 * assistants can find, read and trust the site. Works whoever handles SEO.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

use LLMPulse\Seo\LlmsTxt;
use LLMPulse\Seo\Robots;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * SEO health checks.
 */
final class Health {

	/**
	 * Runs the checks.
	 *
	 * @return array[] { id, status good|warning|bad, label, detail, tab }
	 */
	public static function checks() {
		global $wpdb;
		$checks = array();
		$add    = static function ( $id, $ok, $label, $detail = '', $tab = '', $warn_only = true ) use ( &$checks ) {
			$checks[] = array(
				'id'     => $id,
				'status' => $ok ? 'good' : ( $warn_only ? 'warning' : 'bad' ),
				'label'  => $label,
				'detail' => $detail,
				'tab'    => $tab,
			);
		};

		$public = '1' === (string) get_option( 'blog_public' );
		$add( 'visibility', $public, $public ? __( 'Search engines may index the site', 'llm-pulse' ) : __( 'The site asks search engines not to index it', 'llm-pulse' ), $public ? '' : __( 'Settings > Reading > "Discourage search engines" is on: every page is noindex and robots.txt blocks everything.', 'llm-pulse' ), '', false );

		$pretty = (bool) get_option( 'permalink_structure' );
		$add( 'permalinks', $pretty, $pretty ? __( 'Readable permalinks', 'llm-pulse' ) : __( 'Plain permalinks (?p=123)', 'llm-pulse' ), $pretty ? '' : __( 'Choose "Post name" in Settings > Permalinks: readable URLs help people and AI understand your pages.', 'llm-pulse' ) );

		$https = 0 === strpos( home_url(), 'https://' );
		$add( 'https', $https, $https ? __( 'Served over HTTPS', 'llm-pulse' ) : __( 'Not served over HTTPS', 'llm-pulse' ) );

		$tagline = (string) get_bloginfo( 'description' );
		$default = in_array( $tagline, array( 'Just another WordPress site', __( 'Just another WordPress site' ) ), true ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core string on purpose.
		$add( 'tagline', ! $default && '' !== $tagline, $default ? __( 'The tagline is still the WordPress default', 'llm-pulse' ) : ( '' === $tagline ? __( 'The site has no tagline', 'llm-pulse' ) : __( 'The site has a tagline', 'llm-pulse' ) ), __( 'AI assistants and search engines use it to describe your site.', 'llm-pulse' ) );

		$owner = Compat::owner( 'meta' );
		if ( $owner || Toolkit::active( 'meta' ) ) {
			$types = array_values( array_intersect( EditorPanel::post_types(), array( 'post', 'page', 'product' ) ) );
			$total = 0;
			$with  = 0;
			if ( ! empty( $types ) ) {
				$holes = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
				$keys  = array( PostFields::DESCRIPTION, '_yoast_wpseo_metadesc', 'rank_math_description', '_seopress_titles_desc', '_aioseo_description' );
				$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only health check.
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$holes})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- dynamic IN () placeholders built from array count.
						$types
					)
				);
				$with  = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only health check.
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- dynamic IN () placeholders built from array count.
					$wpdb->prepare(
						"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_status = 'publish' AND p.post_type IN ({$holes}) AND m.meta_key IN (%s,%s,%s,%s,%s) AND m.meta_value <> ''", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- dynamic IN () placeholders built from array count.
						array_merge( $types, $keys )
					)
				);
			}
			$missing = max( 0, $total - $with );
			/* translators: 1: pages without description, 2: published pages. */
			$add( 'descriptions', 0 === $missing, sprintf( _n( '%1$d of %2$d published pages has no meta description of its own', '%1$d of %2$d published pages have no meta description of their own', $missing, 'llm-pulse' ), $missing, $total ), __( 'A fallback from the excerpt is used, but a written description is what search engines and AI show.', 'llm-pulse' ), 'bulk' );
		} else {
			$add( 'meta', false, __( 'No plugin manages titles and meta descriptions', 'llm-pulse' ), __( 'Turn on "Titles, meta descriptions, robots and canonical" or use an SEO plugin.', 'llm-pulse' ), 'features' );
		}

		$schema = Compat::owner( 'schema' ) || Toolkit::active( 'schema' );
		$add( 'schema', $schema, $schema ? __( 'Structured data describes your organization and pages', 'llm-pulse' ) : __( 'No structured data', 'llm-pulse' ), $schema ? '' : __( 'JSON-LD is how AI assistants and search engines learn who you are with certainty.', 'llm-pulse' ), 'features' );

		$same = Toolkit::same_as();
		/* translators: %d: number of profile URLs. */
		$add( 'same_as', count( $same ) >= 2, sprintf( _n( '%d profile links your brand to its other accounts (sameAs)', '%d profiles link your brand to its other accounts (sameAs)', count( $same ), 'llm-pulse' ), count( $same ) ), __( 'Add your social and directory profiles so AI assistants connect them to your site.', 'llm-pulse' ), 'schema' );

		$sitemap = RobotsTxt::sitemap_url() || Compat::owner( 'sitemaps' );
		$add( 'sitemap', (bool) $sitemap, $sitemap ? __( 'An XML sitemap lists your pages', 'llm-pulse' ) : __( 'No XML sitemap', 'llm-pulse' ), '', 'features' );

		$robots   = RobotsTxt::effective();
		$blocking = ! RobotsTxt::test( $robots, 'Googlebot', '/' )['allowed'];
		$add( 'robots', ! $blocking, $blocking ? __( 'robots.txt blocks search engines from the home page', 'llm-pulse' ) : __( 'robots.txt lets search engines in', 'llm-pulse' ), RobotsTxt::physical_file() ? __( 'A static robots.txt file is in the WordPress folder: WordPress and plugins cannot change it.', 'llm-pulse' ) : '', 'robots', false );

		$blocked = Robots::blocked();
		/* translators: %d: number of AI crawlers. */
		$add( 'ai_bots', ! $blocked, $blocked ? sprintf( _n( '%d AI crawler is blocked', '%d AI crawlers are blocked', count( $blocked ), 'llm-pulse' ), count( $blocked ) ) : __( 'AI crawlers may read the site', 'llm-pulse' ), $blocked ? implode( ', ', $blocked ) : '', 'robots' );

		$llms = 'off' !== Settings::get( 'llms_txt_mode', 'off' ) || '' !== Compat::llms_txt_owner();
		$add( 'llms_txt', $llms, $llms ? __( 'llms.txt is served', 'llm-pulse' ) : __( 'No llms.txt', 'llm-pulse' ), $llms ? '' : __( 'A short, curated guide to your site for AI assistants.', 'llm-pulse' ), 'llms' );

		$alt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt' WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND (m.meta_value IS NULL OR m.meta_value = '')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only count.
		/* translators: %d: number of images. */
		$add( 'alt', 0 === $alt, 0 === $alt ? __( 'Every image has alt text', 'llm-pulse' ) : sprintf( _n( '%d image has no alt text', '%d images have no alt text', $alt, 'llm-pulse' ), $alt ), '', 'images' );

		if ( Toolkit::active( 'redirects' ) ) {
			$table  = \LLMPulse\Install\Installer::tables()['not_found'];
			$recent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE last_seen > %s AND hits >= 3', $table, gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table health check.
			/* translators: %d: number of URLs. */
			$add( 'not_found', 0 === $recent, 0 === $recent ? __( 'No missing page is requested often', 'llm-pulse' ) : sprintf( _n( '%d missing page was requested 3 times or more this week', '%d missing pages were requested 3 times or more this week', $recent, 'llm-pulse' ), $recent ), '', 'redirects' );
		}

		$indexnow = Toolkit::active( 'indexnow' ) || Compat::owner( 'indexnow' );
		$add( 'indexnow', (bool) $indexnow, $indexnow ? __( 'IndexNow notifies Bing and others of changes', 'llm-pulse' ) : __( 'IndexNow is off', 'llm-pulse' ), $indexnow ? '' : __( 'Bing powers ChatGPT search and Copilot: IndexNow gets new pages there in minutes.', 'llm-pulse' ), 'features' );

		// GEO: what AI assistants see and do with the site.
		if ( Settings::get( 'bot_tracking', true ) ) {
			$stats = \LLMPulse\Tracking\BotTracker::stats( 30 );
			$hits  = 0;
			foreach ( (array) $stats['by_bot'] as $row ) {
				$hits += (int) $row['hits'];
			}
			/* translators: %d: visits. */
			$add( 'ai_visits', $hits > 0, $hits > 0 ? sprintf( _n( 'AI crawlers read the site %d time in 30 days', 'AI crawlers read the site %d times in 30 days', $hits, 'llm-pulse' ), $hits ) : __( 'No AI crawler visits recorded in 30 days', 'llm-pulse' ), __( 'Check robots.txt, llms.txt and IndexNow so AI crawlers find your pages.', 'llm-pulse' ), 'robots' );
		}
		if ( Toolkit::wanted( 'analysis' ) ) {
			$d = Analysis::distribution( Analysis::META_GEO );
			if ( null !== $d['avg'] ) {
				/* translators: %d: score. */
				$add( 'geo_score', $d['avg'] >= 70, sprintf( __( 'Average GEO score of your pages: %d', 'llm-pulse' ), $d['avg'] ), __( 'Pages that open with a direct answer, cite sources and use questions and lists get cited more by AI assistants.', 'llm-pulse' ), 'content' );
			} else {
				$add( 'geo_score', false, __( 'Pages not analyzed yet', 'llm-pulse' ), '', 'content' );
			}
		}
		return $checks;
	}

	/**
	 * Score 0-100.
	 *
	 * @param array[] $checks Checks.
	 * @return int
	 */
	public static function score( array $checks ) {
		if ( ! $checks ) {
			return 0;
		}
		$points = 0;
		foreach ( $checks as $c ) {
			$points += 'good' === $c['status'] ? 2 : ( 'warning' === $c['status'] ? 1 : 0 );
		}
		return (int) round( $points / ( 2 * count( $checks ) ) * 100 );
	}
}
