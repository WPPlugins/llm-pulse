<?php
/**
 * The LLM Pulse traffic light: two scores for every page, SEO (can search
 * engines find and show it) and GEO (will AI assistants understand, trust and
 * cite it). Each check is green, orange or red; the score is the weighted share
 * of green. GEO checks use what only LLM Pulse knows: whether AI answers cite
 * the page, whether AI crawlers visit it and how well it covers the prompt it
 * should win.
 *
 * It prints nothing on the site, so it works next to any SEO plugin.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo\Toolkit;

use LLMPulse\Content\CitationSync;
use LLMPulse\Seo\LlmsTxt;
use LLMPulse\Seo\Robots;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Settings;
use LLMPulse\Tracking\BotTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Content analysis.
 */
final class Analysis {

	const META_SEO   = '_llmpulse_seo_score';
	const META_GEO   = '_llmpulse_geo_score';
	const META_FOCUS = '_llmpulse_focus';

	/**
	 * Hooks.
	 */
	public static function register() {
		// Not save_post: the block editor saves the SEO fields (REST meta) after it.
		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_save' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		if ( is_admin() ) {
			add_action( 'admin_init', array( __CLASS__, 'columns' ) );
		}
	}

	/**
	 * Status of a score.
	 *
	 * @param int $score Score.
	 * @return string good|ok|bad
	 */
	public static function status( $score ) {
		return $score >= 80 ? 'good' : ( $score >= 50 ? 'ok' : 'bad' );
	}

	/**
	 * Label of a status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'good' => __( 'Good', 'llm-pulse' ),
			'ok'   => __( 'Needs work', 'llm-pulse' ),
			'bad'  => __( 'Poor', 'llm-pulse' ),
			'none' => __( 'Not analyzed', 'llm-pulse' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	/**
	 * The traffic light HTML.
	 *
	 * @param int|null $score Score or null.
	 * @param string   $kind  SEO|GEO.
	 * @return string
	 */
	/**
	 * Outputs a traffic-light badge for a score.
	 *
	 * @param int|null $score Score.
	 * @param string   $kind  SEO|GEO.
	 */
	public static function render_light( $score, $kind ) {
		$status = null === $score || '' === $score ? 'none' : self::status( (int) $score );
		$text   = 'none' === $status ? self::status_label( 'none' ) : self::status_label( $status ) . ' (' . (int) $score . ')';
		$shown  = 'none' === $status ? $kind : $kind . ' ' . (int) $score;
		echo '<span class="llmpulse-light is-' . esc_attr( $status ) . '" title="' . esc_attr( $kind . ': ' . $text ) . '"><span class="llmpulse-light__dot" aria-hidden="true"></span>' . esc_html( $shown ) . '<span class="screen-reader-text">: ' . esc_html( self::status_label( $status ) ) . '</span></span>';
	}

	/**
	 * Traffic-light badge HTML for a score.
	 *
	 * @param int|null $score Score.
	 * @param string   $kind  SEO|GEO.
	 * @return string
	 */
	public static function light( $score, $kind ) {
		ob_start();
		self::render_light( $score, $kind );
		return (string) ob_get_clean();
	}

	/**
	 * Utility pages that are not content (cart, checkout, account).
	 *
	 * @return int[]
	 */
	public static function excluded_ids() {
		$ids = array();
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
				$ids[] = (int) wc_get_page_id( $page );
			}
		}
		return array_values( array_filter( (array) apply_filters( 'llmpulse_analysis_excluded_ids', $ids ), static function ( $id ) {
			return (int) $id > 0;
		} ) );
	}

	/**
	 * Focus keyphrase or target prompt: ours, then Yoast's or Rank Math's.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	public static function focus( $post_id ) {
		foreach ( array( self::META_FOCUS, '_yoast_wpseo_focuskw', 'rank_math_focus_keyword' ) as $key ) {
			$value = trim( (string) get_post_meta( $post_id, $key, true ) );
			if ( '' !== $value ) {
				return 'rank_math_focus_keyword' === $key ? trim( explode( ',', $value )[0] ) : $value;
			}
		}
		return '';
	}

	/**
	 * Analyzes a saved post.
	 *
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	public static function for_post( $post ) {
		return self::analyze(
			array(
				'post_id'     => $post->ID,
				'title'       => $post->post_title,
				'seo_title'   => PostFields::title( $post->ID ),
				'description' => PostFields::description( $post->ID, false ),
				'content'     => $post->post_content,
				'slug'        => $post->post_name,
				'focus'       => self::focus( $post->ID ),
			)
		);
	}

	/**
	 * Stores both scores when a post is saved.
	 *
	 * @param int      $post_id Post.
	 * @param \WP_Post $post    Post.
	 */
	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! in_array( $post->post_type, EditorPanel::post_types(), true ) || 'auto-draft' === $post->post_status || in_array( (int) $post_id, self::excluded_ids(), true ) ) {
			return;
		}
		self::store( $post );
	}

	/**
	 * Computes and stores the scores.
	 *
	 * @param \WP_Post $post Post.
	 * @return array Analysis.
	 */
	public static function store( $post ) {
		$a = self::for_post( $post );
		update_post_meta( $post->ID, self::META_SEO, $a['seo']['score'] );
		update_post_meta( $post->ID, self::META_GEO, $a['geo']['score'] );
		return $a;
	}

	/**
	 * Runs every check.
	 *
	 * @param array $in post_id, title, seo_title, description, content, slug, focus.
	 * @return array { seo: {score, status, checks}, geo: {...} }
	 */
	public static function analyze( array $in ) {
		$id      = isset( $in['post_id'] ) ? (int) $in['post_id'] : 0;
		$post    = $id ? get_post( $id ) : null;
		$html    = isset( $in['content'] ) ? (string) $in['content'] : '';
		if ( ! preg_match( '//u', $html ) ) {
			// Invalid UTF-8 makes every /u pattern below fail (and count(false) is fatal).
			$html = function_exists( 'mb_scrub' ) ? mb_scrub( $html, 'UTF-8' ) : wp_check_invalid_utf8( $html, true );
		}
		$html    = preg_replace( '/<!--.*?-->/s', '', $html );
		$html    = strip_shortcodes( $html );
		$text    = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES ) ) );
		$words   = $text ? preg_split( '/\s+/u', $text ) : array();
		$n_words = count( $words );
		$focus   = trim( isset( $in['focus'] ) ? (string) $in['focus'] : '' );
		$title   = trim( (string) ( isset( $in['title'] ) ? $in['title'] : '' ) );
		$seo_t   = trim( (string) ( isset( $in['seo_title'] ) ? $in['seo_title'] : '' ) );
		$shown   = Meta::render( '' !== $seo_t ? $seo_t : (string) Toolkit::options()['title_template'], $title );
		$desc    = trim( (string) ( isset( $in['description'] ) ? $in['description'] : '' ) );
		$slug    = (string) ( isset( $in['slug'] ) ? $in['slug'] : '' );

		preg_match_all( '#<h([1-6])[^>]*>(.*?)</h\1>#is', $html, $hm, PREG_SET_ORDER );
		$headings = array();
		foreach ( $hm as $h ) {
			$headings[] = trim( html_entity_decode( wp_strip_all_tags( $h[2] ), ENT_QUOTES ) );
		}
		preg_match_all( '#<p[^>]*>(.*?)</p>#is', $html, $pm );
		$paras = array_values( array_filter( array_map( static function ( $p ) {
			return trim( html_entity_decode( wp_strip_all_tags( $p ), ENT_QUOTES ) );
		}, $pm[1] ) ) );
		if ( ! $paras && $text ) {
			$paras = array_values( array_filter( array_map( 'trim', preg_split( '/\n\s*\n/', wp_strip_all_tags( $html ) ) ) ) );
		}
		$first = $paras ? $paras[0] : '';
		preg_match_all( '#<a\s[^>]*href=["\']([^"\']+)["\']#i', $html, $am );
		$home_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$internal  = 0;
		$external  = array();
		foreach ( $am[1] as $href ) {
			if ( preg_match( '#^(?!https?:)[a-z][a-z0-9+.-]*:#i', $href ) ) {
				continue; // mailto:, tel:, javascript: link to no page.
			}
			$host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
			if ( '' === $host || $host === $home_host ) {
				$internal += 0 === strpos( $href, '#' ) ? 0 : 1;
			} elseif ( preg_match( '#^https?://#i', $href ) ) {
				$external[ $host ] = true;
			}
		}
		preg_match_all( '#<img\s[^>]*>#i', $html, $im );
		$images  = count( $im[0] );
		$no_alt  = 0;
		foreach ( $im[0] as $img ) {
			if ( ! preg_match( '#\balt=["\'][^"\']+["\']#i', $img ) ) {
				++$no_alt;
			}
		}
		$sentences = array_values( array_filter( preg_split( '/(?<=[.!?¿¡。])\s+/u', $text ) ) );
		$avg_sent  = $sentences ? $n_words / count( $sentences ) : 0;
		$max_para  = 0;
		foreach ( $paras as $p ) {
			$max_para = max( $max_para, count( preg_split( '/\s+/u', $p ) ) );
		}
		$lc        = static function ( $s ) {
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $s ) : strtolower( (string) $s );
		};
		$has       = static function ( $hay, $needle ) use ( $lc ) {
			return '' !== $needle && false !== strpos( $lc( $hay ), $lc( $needle ) );
		};

		$seo = array();
		$geo = array();
		$add = static function ( array &$list, $id, $status, $text, $weight = 1 ) {
			$list[] = array(
				'id'     => $id,
				'status' => $status,
				'text'   => $text,
				'weight' => $weight,
			);
		};

		// SEO.
		$tl = function_exists( 'mb_strlen' ) ? mb_strlen( $shown ) : strlen( $shown );
		/* translators: %d: characters. */
		$add( $seo, 'title_length', $tl >= 30 && $tl <= 60 ? 'good' : ( $tl > 0 && $tl <= 70 ? 'ok' : 'bad' ), sprintf( _n( 'The title shown in search results has %d character (30 to 60 is best).', 'The title shown in search results has %d characters (30 to 60 is best).', $tl, 'llm-pulse' ), $tl ), 2 );
		$dl = function_exists( 'mb_strlen' ) ? mb_strlen( $desc ) : strlen( $desc );
		if ( 0 === $dl ) {
			$add( $seo, 'description', 'ok', __( 'No meta description: search engines and AI pick text from the page. Write one of 120 to 158 characters.', 'llm-pulse' ), 2 );
		} else {
			/* translators: %d: characters. */
			$add( $seo, 'description', $dl >= 120 && $dl <= 158 ? 'good' : ( $dl >= 70 && $dl <= 180 ? 'ok' : 'bad' ), sprintf( _n( 'The meta description has %d character (120 to 158 is best).', 'The meta description has %d characters (120 to 158 is best).', $dl, 'llm-pulse' ), $dl ), 2 );
		}
		/* translators: %d: words. */
		$add( $seo, 'length', $n_words >= 300 ? 'good' : ( $n_words >= 150 ? 'ok' : 'bad' ), sprintf( _n( '%d word. Pages with at least 300 words rank and get cited more often.', '%d words. Pages with at least 300 words rank and get cited more often.', $n_words, 'llm-pulse' ), $n_words ), 2 );
		$sub = count( array_filter( $hm, static function ( $h ) {
			return in_array( (int) $h[1], array( 2, 3 ), true );
		} ) );
		$add( $seo, 'subheadings', $sub > 0 || $n_words < 300 ? 'good' : 'bad', $sub > 0 ? __( 'The text is organized with subheadings.', 'llm-pulse' ) : __( 'Add subheadings (H2, H3) to break up the text.', 'llm-pulse' ) );
		$add( $seo, 'internal_links', $internal > 0 ? 'good' : 'ok', $internal > 0 ? __( 'Links to other pages of your site.', 'llm-pulse' ) : __( 'Add links to related pages of your site.', 'llm-pulse' ) );
		if ( $images ) {
			/* translators: %d: images. */
			$add( $seo, 'alt', 0 === $no_alt ? 'good' : 'bad', 0 === $no_alt ? __( 'Every image has alt text.', 'llm-pulse' ) : sprintf( _n( '%d image has no alt text.', '%d images have no alt text.', $no_alt, 'llm-pulse' ), $no_alt ) );
		} else {
			$add( $seo, 'images', 'ok', __( 'No images: one relevant image with alt text helps search and AI.', 'llm-pulse' ) );
		}
		$add( $seo, 'slug', strlen( $slug ) <= 75 ? 'good' : 'ok', strlen( $slug ) <= 75 ? __( 'The URL is short.', 'llm-pulse' ) : __( 'The URL is long: keep it under 75 characters.', 'llm-pulse' ) );
		if ( $id && PostFields::noindex( $id ) ) {
			$add( $seo, 'noindex', 'bad', __( 'This page is hidden from search engines (noindex).', 'llm-pulse' ), 3 );
		}
		if ( '' === $focus ) {
			$add( $seo, 'focus', 'ok', __( 'Set a focus keyphrase or the prompt this page should win to get keyword checks.', 'llm-pulse' ) );
		} else {
			$in_title = $has( $shown, $focus ) || $has( $title, $focus );
			$add( $seo, 'focus_title', $in_title ? 'good' : 'bad', $in_title ? __( 'The focus keyphrase is in the title.', 'llm-pulse' ) : __( 'Put the focus keyphrase in the title.', 'llm-pulse' ), 2 );
			$add( $seo, 'focus_desc', $has( $desc, $focus ) ? 'good' : 'ok', $has( $desc, $focus ) ? __( 'The focus keyphrase is in the meta description.', 'llm-pulse' ) : __( 'Use the focus keyphrase in the meta description.', 'llm-pulse' ) );
			$add( $seo, 'focus_intro', $has( $first, $focus ) ? 'good' : 'ok', $has( $first, $focus ) ? __( 'The focus keyphrase is in the first paragraph.', 'llm-pulse' ) : __( 'Use the focus keyphrase in the first paragraph.', 'llm-pulse' ) );
			$in_head = (bool) array_filter( $headings, static function ( $h ) use ( $has, $focus ) {
				return $has( $h, $focus );
			} );
			$add( $seo, 'focus_heading', $in_head ? 'good' : 'ok', $in_head ? __( 'A subheading uses the focus keyphrase.', 'llm-pulse' ) : __( 'Use the focus keyphrase in a subheading.', 'llm-pulse' ) );
			$slug_words = array_filter( explode( '-', sanitize_title( $focus ) ) );
			$in_slug    = $slug_words && count( array_intersect( $slug_words, explode( '-', $slug ) ) ) >= ceil( count( $slug_words ) / 2 );
			$add( $seo, 'focus_slug', $in_slug ? 'good' : 'ok', $in_slug ? __( 'The URL contains the focus keyphrase.', 'llm-pulse' ) : __( 'Use the focus keyphrase in the URL.', 'llm-pulse' ) );
			$count   = $n_words ? substr_count( $lc( $text ), $lc( $focus ) ) : 0;
			$density = $n_words ? $count * max( 1, count( preg_split( '/\s+/u', $focus ) ) ) / $n_words * 100 : 0;
			/* translators: 1: times, 2: density percent. */
			$add( $seo, 'focus_density', $density >= 0.5 && $density <= 3 ? 'good' : ( $density > 3 ? 'bad' : 'ok' ), sprintf( _n( 'The focus keyphrase appears %1$d time (%2$s%% of the text; 0.5%% to 3%% is natural).', 'The focus keyphrase appears %1$d times (%2$s%% of the text; 0.5%% to 3%% is natural).', $count, 'llm-pulse' ), $count, number_format_i18n( $density, 1 ) ) );
		}

		// GEO.
		$first_words = $first ? count( preg_split( '/\s+/u', $first ) ) : 0;
		if ( ! $first_words ) {
			$add( $geo, 'answer_first', 'bad', __( 'Open with a short paragraph that answers the main question directly: AI assistants quote opening answers.', 'llm-pulse' ), 3 );
		} else {
			/* translators: %d: words. */
			$add( $geo, 'answer_first', $first_words >= 15 && $first_words <= 80 ? 'good' : 'ok', $first_words <= 80 ? sprintf( _n( 'The page opens with a direct answer of %d word.', 'The page opens with a direct answer of %d words.', $first_words, 'llm-pulse' ), $first_words ) : sprintf( _n( 'The first paragraph has %d word: lead with a direct answer of 40 to 60 words.', 'The first paragraph has %d words: lead with a direct answer of 40 to 60 words.', $first_words, 'llm-pulse' ), $first_words ), 3 );
		}
		// Whole words only: "Our story" or "Island trails" are not questions.
		$q_words = '/^(?:(?:what|how|why|when|where|which|who|can|does|is|are|should|qu[eé]|c[oó]mo|por qu[eé]|cu[aá]ndo|d[oó]nde|cu[aá]l|qui[eé]n|o que|como|porque|quando|onde|qual|quem|was|wie|warum|wann|wo|welche|wer|que|comment|pourquoi|quand|o[uù]|quel|qui)(?![\p{L}\p{N}])|¿)/iu';
		$questions = array_filter( $headings, static function ( $h ) use ( $q_words ) {
			return preg_match( '/[?？؟]$/u', $h ) || preg_match( $q_words, $h );
		} );
		/* translators: %d: headings. */
		$add( $geo, 'question_headings', $questions ? 'good' : 'ok', $questions ? sprintf( _n( '%d subheading is a question people ask AI.', '%d subheadings are questions people ask AI.', count( $questions ), 'llm-pulse' ), count( $questions ) ) : __( 'Phrase some subheadings as the questions people ask AI assistants.', 'llm-pulse' ), 2 );
		$faq = $post ? Schema::faq( (object) array_merge( (array) $post, array( 'post_content' => (string) $in['content'] ) ) ) : array();
		$add( $geo, 'faq', $faq ? 'good' : 'ok', $faq ? __( 'Has an FAQ section that becomes FAQPage structured data.', 'llm-pulse' ) : __( 'Add an FAQ section: AI assistants reuse question and answer pairs.', 'llm-pulse' ), 2 );
		$lists = preg_match( '#<(ul|ol|table)[\s>]#i', $html );
		$add( $geo, 'structure', $lists ? 'good' : 'ok', $lists ? __( 'Uses lists or tables that AI can extract.', 'llm-pulse' ) : __( 'Add a list or a table: structured content is easier for AI to extract and cite.', 'llm-pulse' ) );
		$numbers = preg_match_all( '/\b\d+(?:[.,]\d+)?\s?(?:%|percent|por ciento|por cento|prozent|pour cent|€|\$|£)|\b(?:19|20)\d{2}\b|\b\d{2,}(?:[.,]\d+)?\b/u', $text );
		/* translators: %d: data points. */
		$add( $geo, 'data', $numbers >= 3 ? 'good' : 'ok', $numbers >= 3 ? sprintf( _n( 'Includes %d figure or data point.', 'Includes %d figures or data points.', $numbers, 'llm-pulse' ), $numbers ) : __( 'Add figures, statistics or dates: AI answers favor specific data.', 'llm-pulse' ), 2 );
		$ext = count( $external );
		/* translators: %d: sources. */
		$add( $geo, 'sources', $ext >= 2 ? 'good' : ( 1 === $ext ? 'ok' : 'bad' ), $ext ? sprintf( _n( 'Cites %d external source.', 'Cites %d external sources.', $ext, 'llm-pulse' ), $ext ) : __( 'Cite and link reliable sources: it builds the trust AI assistants look for.', 'llm-pulse' ), 2 );
		if ( $n_words >= 150 ) { // Short texts have nothing to chunk: these checks would only flatter them.
			/* translators: %d: words. */
			$add( $geo, 'paragraphs', $max_para <= 120 ? 'good' : ( $max_para <= 200 ? 'ok' : 'bad' ), $max_para <= 120 ? __( 'Paragraphs are short, self-contained chunks.', 'llm-pulse' ) : sprintf( _n( 'The longest paragraph has %d word: split it so each one holds one idea.', 'The longest paragraph has %d words: split it so each one holds one idea.', $max_para, 'llm-pulse' ), $max_para ) );
			/* translators: %s: words. */
			$add( $geo, 'sentences', $avg_sent <= 20 ? 'good' : ( $avg_sent <= 26 ? 'ok' : 'bad' ), sprintf( _n( 'Sentences average %s word (20 or fewer reads best).', 'Sentences average %s words (20 or fewer reads best).', (int) round( $avg_sent ), 'llm-pulse' ), number_format_i18n( $avg_sent, 0 ) ) );
		}
		$modified = $post && 'publish' === $post->post_status ? strtotime( $post->post_modified_gmt . ' UTC' ) : time();
		$age      = (int) floor( ( time() - $modified ) / DAY_IN_SECONDS );
		/* translators: %d: days. */
		$add( $geo, 'freshness', $age <= 365 ? 'good' : ( $age <= 730 ? 'ok' : 'bad' ), $age <= 365 ? __( 'Updated within the last year.', 'llm-pulse' ) : sprintf( _n( 'Last updated %d day ago: AI assistants prefer fresh content.', 'Last updated %d days ago: AI assistants prefer fresh content.', $age, 'llm-pulse' ), $age ), 2 );
		$author = $post ? get_userdata( (int) $post->post_author ) : wp_get_current_user();
		$bio    = $author && $author->ID ? trim( (string) get_the_author_meta( 'description', $author->ID ) ) : '';
		$add( $geo, 'author', '' !== $bio ? 'good' : 'ok', '' !== $bio ? __( 'The author has a bio that shows expertise.', 'llm-pulse' ) : __( 'Add a bio to the author\'s profile: AI weighs who wrote the content.', 'llm-pulse' ) );
		$brand = Settings::get( 'project_name' ) ? (string) Settings::get( 'project_name' ) : Toolkit::org_name();
		$add( $geo, 'brand', $has( $text, $brand ) ? 'good' : 'ok', $has( $text, $brand ) ? __( 'Mentions your brand, so AI links the content to it.', 'llm-pulse' ) : sprintf( /* translators: %s: brand. */ __( 'Mention %s in the text so AI links the content to your brand.', 'llm-pulse' ), $brand ) );
		$schema = Toolkit::active( 'schema' ) || '' !== Compat::owner( 'schema' );
		$add( $geo, 'schema', $schema ? 'good' : 'bad', $schema ? __( 'The page has structured data.', 'llm-pulse' ) : __( 'Turn on structured data so AI knows exactly what the page is about.', 'llm-pulse' ), 2 );
		$blocked = Robots::blocked();
		/* translators: %s: crawler names. */
		$add( $geo, 'crawlers', $blocked ? 'bad' : 'good', $blocked ? sprintf( __( 'robots.txt blocks these AI crawlers: %s.', 'llm-pulse' ), implode( ', ', $blocked ) ) : __( 'AI crawlers may read the page.', 'llm-pulse' ), 2 );
		if ( '' !== $focus ) {
			$terms = array_values( array_unique( array_filter( preg_split( '/[^\p{L}\p{N}]+/u', $lc( $focus ) ), static function ( $w ) {
				return ( function_exists( 'mb_strlen' ) ? mb_strlen( $w ) : strlen( $w ) ) >= 4;
			} ) ) );
			$zone  = $lc( implode( ' ', $headings ) . ' ' . $first . ' ' . $title );
			$hit   = count( array_filter( $terms, static function ( $t ) use ( $zone ) {
				return false !== strpos( $zone, $t );
			} ) );
			$share = $terms ? $hit / count( $terms ) : 1;
			/* translators: %d: percent. */
			$add( $geo, 'prompt_coverage', $share >= 0.6 ? 'good' : ( $share >= 0.3 ? 'ok' : 'bad' ), sprintf( __( 'The title, headings and opening cover %d%% of the words of the target prompt.', 'llm-pulse' ), (int) round( $share * 100 ) ), 2 );
		}
		if ( $post && 'publish' === $post->post_status ) {
			if ( Settings::is_connected() ) {
				$cites = (int) get_post_meta( $post->ID, CitationSync::META_COUNT, true );
				/* translators: %d: answers. */
				$add( $geo, 'cited', $cites > 0 ? 'good' : 'ok', $cites > 0 ? sprintf( _n( 'Cited in %d AI answer in the last 90 days (LLM Pulse).', 'Cited in %d AI answers in the last 90 days (LLM Pulse).', $cites, 'llm-pulse' ), $cites ) : __( 'Not cited in the AI answers LLM Pulse tracks yet.', 'llm-pulse' ), 3 );
			}
			if ( Settings::get( 'bot_tracking', true ) ) {
				$hits = 0;
				foreach ( (array) BotTracker::for_post( $post->ID, 30 ) as $row ) {
					$hits += (int) $row['hits'];
				}
				/* translators: %d: visits. */
				$add( $geo, 'bot_visits', $hits > 0 ? 'good' : 'ok', $hits > 0 ? sprintf( _n( 'AI crawlers read it %d time in 30 days.', 'AI crawlers read it %d times in 30 days.', $hits, 'llm-pulse' ), $hits ) : __( 'No AI crawler visits in 30 days: link to it from popular pages and llms.txt.', 'llm-pulse' ) );
			}
			if ( 'off' !== Settings::get( 'llms_txt_mode', 'off' ) ) {
				$listed = false !== strpos( LlmsTxt::content( 'main' ) . LlmsTxt::content( 'full' ), untrailingslashit( (string) get_permalink( $post ) ) );
				$add( $geo, 'llms_txt', $listed ? 'good' : 'ok', $listed ? __( 'Listed in llms.txt.', 'llm-pulse' ) : __( 'Not listed in llms.txt.', 'llm-pulse' ) );
			}
		}

		return array(
			'seo' => self::summarize( $seo ),
			'geo' => self::summarize( $geo ),
		);
	}

	/**
	 * Score and status of a list of checks (worst first).
	 *
	 * @param array $checks Checks.
	 * @return array
	 */
	private static function summarize( array $checks ) {
		$total  = 0;
		$points = 0;
		foreach ( $checks as $c ) {
			$total  += $c['weight'];
			$points += $c['weight'] * ( 'good' === $c['status'] ? 1 : ( 'ok' === $c['status'] ? 0.5 : 0 ) );
		}
		$order = array(
			'bad'  => 0,
			'ok'   => 1,
			'good' => 2,
		);
		usort(
			$checks,
			static function ( $a, $b ) use ( $order ) {
				return $order[ $a['status'] ] - $order[ $b['status'] ];
			}
		);
		$score = $total ? (int) round( $points / $total * 100 ) : 0;
		return array(
			'score'  => $score,
			'status' => self::status( $score ),
			'checks' => $checks,
		);
	}

	/**
	 * REST route for the editor (live analysis of unsaved content).
	 */
	public static function routes() {
		register_rest_route(
			'llmpulse/v1',
			'/seo/analysis',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( $request ) {
					$id = (int) $request['post_id'];
					return $id ? current_user_can( 'edit_post', $id ) : current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'post_id'     => array(
						'type'     => 'integer',
						'required' => true,
					),
					'title'       => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'seo_title'   => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'description' => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'content'     => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'wp_kses_post',
					),
					'slug'        => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_title',
					),
					'focus'       => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
				'callback'            => static function ( $request ) {
					$in = array();
					foreach ( array( 'post_id', 'title', 'seo_title', 'description', 'content', 'slug', 'focus' ) as $k ) {
						$in[ $k ] = $request[ $k ];
					}
					// Cut on a character boundary: a split multibyte character is invalid UTF-8.
					$in['content'] = function_exists( 'mb_strcut' ) ? mb_strcut( (string) $in['content'], 0, 1000000, 'UTF-8' ) : substr( (string) $in['content'], 0, 1000000 );
					$id            = (int) $in['post_id'];
					// Empty in the panel but saved by Yoast SEO or Rank Math, which own those fields then.
					$saved = array(
						'seo_title'   => array( PostFields::TITLE, PostFields::title( $id ) ),
						'description' => array( PostFields::DESCRIPTION, PostFields::description( $id, false ) ),
						'focus'       => array( self::META_FOCUS, self::focus( $id ) ),
					);
					foreach ( $saved as $k => $field ) {
						if ( $id && '' === trim( (string) $in[ $k ] ) && '' === (string) get_post_meta( $id, $field[0], true ) ) {
							$in[ $k ] = $field[1];
						}
					}
					return rest_ensure_response( self::analyze( $in ) );
				},
			)
		);
	}

	/**
	 * Posts list column.
	 */
	public static function columns() {
		foreach ( EditorPanel::post_types() as $pt ) {
			add_filter( "manage_{$pt}_posts_columns", array( __CLASS__, 'add_column' ) );
			add_action( "manage_{$pt}_posts_custom_column", array( __CLASS__, 'render_column' ), 10, 2 );
		}
	}

	/**
	 * Adds the column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function add_column( $columns ) {
		$columns['llmpulse_light'] = '<span title="' . esc_attr__( 'LLM Pulse traffic light: SEO and GEO', 'llm-pulse' ) . '">' . esc_html__( 'SEO · GEO', 'llm-pulse' ) . '</span>';
		return $columns;
	}

	/**
	 * Renders the column.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post.
	 */
	public static function render_column( $column, $post_id ) {
		if ( 'llmpulse_light' !== $column ) {
			return;
		}
		$seo = get_post_meta( $post_id, self::META_SEO, true );
		$geo = get_post_meta( $post_id, self::META_GEO, true );
		self::render_light( '' === $seo ? null : (int) $seo, 'SEO' );
		echo ' ';
		self::render_light( '' === $geo ? null : (int) $geo, 'GEO' );
	}

	/**
	 * Analyzes many posts (SEO page and WP-CLI).
	 *
	 * @param int $limit Posts.
	 * @return int Analyzed.
	 */
	public static function analyze_all( $limit = 500 ) {
		$ids = get_posts(
			array(
				'post_type'   => EditorPanel::post_types(),
				'post_status' => 'publish',
				'numberposts' => $limit,
				'fields'      => 'ids',
				'exclude'     => self::excluded_ids(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a few utility pages.
			)
		);
		foreach ( $ids as $id ) {
			self::store( get_post( $id ) );
		}
		return count( $ids );
	}

	/**
	 * Counts of pages per status.
	 *
	 * @param string $meta META_SEO or META_GEO.
	 * @return array good, ok, bad, none, avg.
	 */
	public static function distribution( $meta ) {
		global $wpdb;
		$out = array(
			'good' => 0,
			'ok'   => 0,
			'bad'  => 0,
			'none' => 0,
			'avg'  => null,
		);
		$types = array_values( EditorPanel::post_types() );
		if ( empty( $types ) ) {
			return $out;
		}
		$holes = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$skip  = array_values( array_filter( array_map( 'intval', self::excluded_ids() ) ) );
		if ( ! empty( $skip ) ) {
			$skip_placeholders = implode( ', ', array_fill( 0, count( $skip ), '%d' ) );
			$rows              = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregate distribution query.
				$wpdb->prepare(
					"SELECT m.meta_value FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_status = 'publish' AND p.post_type IN ({$holes}) AND p.ID NOT IN ({$skip_placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- dynamic IN () placeholders built from array counts.
					array_merge( array( $meta ), $types, $skip )
				)
			);
		} else {
			$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregate distribution query.
				$wpdb->prepare(
					"SELECT m.meta_value FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_status = 'publish' AND p.post_type IN ({$holes})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- dynamic IN () placeholders built from array counts.
					array_merge( array( $meta ), $types )
				)
			);
		}
		$sum   = 0;
		$n     = 0;
		foreach ( $rows as $v ) {
			if ( null === $v || '' === $v ) {
				++$out['none'];
				continue;
			}
			++$out[ self::status( (int) $v ) ];
			$sum += (int) $v;
			++$n;
		}
		$out['avg'] = $n ? (int) round( $sum / $n ) : null;
		return $out;
	}

	/**
	 * Whether the current user may see the analysis.
	 *
	 * @return bool
	 */
	public static function can_see() {
		return current_user_can( 'edit_posts' ) || Capabilities::can_view();
	}
}
