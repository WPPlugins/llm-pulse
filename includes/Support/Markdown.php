<?php
/**
 * Minimal, safe Markdown to HTML and to Gutenberg blocks, for GEO Writer
 * output, support answers and recommendation text.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Markdown conversion (headings, paragraphs, lists, quotes, tables, code, bold, italic, links).
 */
final class Markdown {

	/**
	 * Parses Markdown into a list of blocks.
	 *
	 * @param string $md Markdown.
	 * @return array[] { type: heading|paragraph|list|quote|code|table|html, level, ordered, items, text, rows }
	 */
	public static function parse( $md ) {
		$md     = str_replace( array( "\r\n", "\r" ), "\n", (string) $md );
		$lines  = explode( "\n", $md );
		$blocks = array();
		$para   = array();
		$n      = count( $lines );
		$flush  = static function () use ( &$para, &$blocks ) {
			if ( $para ) {
				$blocks[] = array(
					'type' => 'paragraph',
					'text' => trim( implode( ' ', $para ) ),
				);
				$para     = array();
			}
		};
		for ( $i = 0; $i < $n; $i++ ) {
			$line = $lines[ $i ];
			$trim = trim( $line );
			if ( '' === $trim ) {
				$flush();
				continue;
			}
			if ( 0 === strpos( $trim, '```' ) ) {
				$flush();
				$code = array();
				for ( $i++; $i < $n && 0 !== strpos( trim( $lines[ $i ] ), '```' ); $i++ ) {
					$code[] = $lines[ $i ];
				}
				$blocks[] = array(
					'type' => 'code',
					'text' => implode( "\n", $code ),
				);
				continue;
			}
			if ( preg_match( '/^(#{1,6})\s+(.*)$/', $trim, $m ) ) {
				$flush();
				$blocks[] = array(
					'type'  => 'heading',
					'level' => strlen( $m[1] ),
					'text'  => trim( $m[2], " #\t" ),
				);
				continue;
			}
			if ( preg_match( '/^([-*+]|\d+[.)])\s+/', $trim ) ) {
				$flush();
				$ordered = (bool) preg_match( '/^\d/', $trim );
				$items   = array();
				while ( $i < $n && preg_match( '/^\s*([-*+]|\d+[.)])\s+(.*)$/', $lines[ $i ], $m ) ) {
					$items[] = $m[2];
					$i++;
				}
				$i--;
				$blocks[] = array(
					'type'    => 'list',
					'ordered' => $ordered,
					'items'   => $items,
				);
				continue;
			}
			if ( 0 === strpos( $trim, '>' ) ) {
				$flush();
				$quote = array();
				while ( $i < $n && 0 === strpos( trim( $lines[ $i ] ), '>' ) ) {
					$quote[] = ltrim( substr( trim( $lines[ $i ] ), 1 ) );
					$i++;
				}
				$i--;
				$blocks[] = array(
					'type' => 'quote',
					'text' => implode( ' ', $quote ),
				);
				continue;
			}
			if ( 0 === strpos( $trim, '|' ) && $i + 1 < $n && preg_match( '/^\|?\s*:?-{3,}/', trim( $lines[ $i + 1 ] ) ) ) {
				$flush();
				$rows = array();
				while ( $i < $n && 0 === strpos( trim( $lines[ $i ] ), '|' ) ) {
					$cells = array_map( 'trim', explode( '|', trim( trim( $lines[ $i ] ), '|' ) ) );
					if ( ! preg_match( '/^:?-{3,}/', $cells[0] ) ) {
						$rows[] = $cells;
					}
					$i++;
				}
				$i--;
				$blocks[] = array(
					'type' => 'table',
					'rows' => $rows,
				);
				continue;
			}
			$para[] = $trim;
		}
		$flush();
		return $blocks;
	}

	/**
	 * Inline Markdown (escaped first) to HTML.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function inline( $text ) {
		$html = esc_html( (string) $text );
		$html = preg_replace_callback(
			'/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/',
			static function ( $m ) {
				return '<a href="' . esc_url( html_entity_decode( $m[2] ) ) . '">' . $m[1] . '</a>';
			},
			$html
		);
		$html = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $html );
		$html = preg_replace( '/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/', '<em>$1</em>', $html );
		$html = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $html );
		return $html;
	}

	/**
	 * Markdown to sanitized HTML.
	 *
	 * @param string $md Markdown.
	 * @return string
	 */
	public static function to_html( $md ) {
		$out = '';
		foreach ( self::parse( $md ) as $b ) {
			$out .= self::block_html( $b );
		}
		return wp_kses_post( $out );
	}

	/**
	 * HTML of one parsed block.
	 *
	 * @param array $b Block.
	 * @return string
	 */
	private static function block_html( array $b ) {
		switch ( $b['type'] ) {
			case 'heading':
				$level = min( 6, max( 2, (int) $b['level'] ) );
				return '<h' . $level . '>' . self::inline( $b['text'] ) . '</h' . $level . '>';
			case 'list':
				$tag = $b['ordered'] ? 'ol' : 'ul';
				$li  = '';
				foreach ( $b['items'] as $item ) {
					$li .= '<li>' . self::inline( $item ) . '</li>';
				}
				return '<' . $tag . '>' . $li . '</' . $tag . '>';
			case 'quote':
				return '<blockquote><p>' . self::inline( $b['text'] ) . '</p></blockquote>';
			case 'code':
				return '<pre><code>' . esc_html( $b['text'] ) . '</code></pre>';
			case 'table':
				$html = '<table>';
				foreach ( $b['rows'] as $r => $cells ) {
					$tag   = 0 === $r ? 'th' : 'td';
					$html .= '<tr>';
					foreach ( $cells as $cell ) {
						$html .= '<' . $tag . '>' . self::inline( $cell ) . '</' . $tag . '>';
					}
					$html .= '</tr>';
				}
				return $html . '</table>';
			default:
				return '<p>' . self::inline( $b['text'] ) . '</p>';
		}
	}

	/**
	 * Markdown to serialized Gutenberg blocks.
	 *
	 * @param string $md       Markdown.
	 * @param int    $min_level Smallest heading level to emit (2 inside posts).
	 * @return string
	 */
	public static function to_blocks( $md, $min_level = 2 ) {
		$out = '';
		foreach ( self::parse( $md ) as $b ) {
			$out .= self::serialize( $b, $min_level );
		}
		return $out;
	}

	/**
	 * Serialized block for one parsed element.
	 *
	 * @param array $b         Block.
	 * @param int   $min_level Min heading level.
	 * @return string
	 */
	public static function serialize( array $b, $min_level = 2 ) {
		switch ( $b['type'] ) {
			case 'heading':
				$level = min( 6, max( $min_level, (int) $b['level'] ) );
				$attrs = 2 === $level ? '' : ' {"level":' . $level . '}';
				return '<!-- wp:heading' . $attrs . " -->\n<h" . $level . ' class="wp-block-heading">' . self::inline( $b['text'] ) . '</h' . $level . ">\n<!-- /wp:heading -->\n\n";
			case 'list':
				$tag   = $b['ordered'] ? 'ol' : 'ul';
				$attrs = $b['ordered'] ? ' {"ordered":true}' : '';
				$items = '';
				foreach ( $b['items'] as $item ) {
					$items .= '<!-- wp:list-item --><li>' . self::inline( $item ) . '</li><!-- /wp:list-item -->';
				}
				return '<!-- wp:list' . $attrs . " -->\n<" . $tag . ' class="wp-block-list">' . $items . '</' . $tag . ">\n<!-- /wp:list -->\n\n";
			case 'quote':
				return "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>" . self::inline( $b['text'] ) . "</p>\n<!-- /wp:paragraph --></blockquote>\n<!-- /wp:quote -->\n\n";
			case 'code':
				return "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>" . esc_html( $b['text'] ) . "</code></pre>\n<!-- /wp:code -->\n\n";
			case 'table':
				$html = '';
				foreach ( $b['rows'] as $r => $cells ) {
					$tag   = 0 === $r ? 'th' : 'td';
					$html .= '<tr>';
					foreach ( $cells as $cell ) {
						$html .= '<' . $tag . '>' . self::inline( $cell ) . '</' . $tag . '>';
					}
					$html .= '</tr>';
				}
				return "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody>" . $html . "</tbody></table></figure>\n<!-- /wp:table -->\n\n";
			default:
				return "<!-- wp:paragraph -->\n<p>" . self::inline( $b['text'] ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		}
	}

	/**
	 * Plain readable text from Markdown, for excerpts of AI answers: headings,
	 * emphasis, code, links, images, tables, quotes and list markers removed.
	 *
	 * @param string $md Markdown.
	 * @return string
	 */
	public static function plain( $md ) {
		$text = (string) $md;
		$text = preg_replace( '/```.*?```/s', ' ', $text );
		$text = preg_replace( '/!\[([^\]]*)\]\([^)]*\)/', '$1', $text );
		$text = preg_replace( '/\[([^\]]+)\]\([^)]*\)/', '$1', $text );
		$text = preg_replace( '/^\s{0,3}(#{1,6}\s+|>\s?|[-*+]\s+|\d+[.)]\s+)/m', '', $text );
		$text = preg_replace( '/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*\|?\s*$/m', '', $text );
		$text = preg_replace( '/^\s*([-*_]\s*){3,}$/m', '', $text );
		$text = preg_replace( '/(\|\s*:?-{3,}:?\s*)+\|?/', ' ', $text );
		$text = preg_replace( '/(^|\s)#{1,6}\s+/', '$1', $text );
		$text = str_replace( '|', ' ', $text );
		$text = preg_replace( '/(\*\*|__)(.+?)\1/s', '$2', $text );
		$text = preg_replace( '/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/s', '$1', $text );
		$text = preg_replace( '/`([^`]*)`/', '$1', $text );
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}
}
