<?php
/**
 * AI crawler rules in the virtual robots.txt (allow or block each AI bot),
 * plus a pointer to llms.txt.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Seo;

use LLMPulse\Support\Settings;
use LLMPulse\Tracking\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * robots.txt filter.
 */
final class Robots {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_filter( 'robots_txt', array( __CLASS__, 'filter' ), 20, 2 );
	}

	/**
	 * Appends the AI crawler rules.
	 *
	 * @param string $output Robots body.
	 * @param bool   $public Whether the site is public.
	 * @return string
	 */
	public static function filter( $output, $public ) {
		if ( ! $public ) {
			return $output;
		}
		$block = self::rules_block();
		if ( '' === $block ) {
			return $output;
		}
		return rtrim( (string) $output ) . "\n\n" . $block;
	}

	/**
	 * The plugin's section of robots.txt.
	 *
	 * @return string
	 */
	public static function rules_block() {
		$rules   = (array) Settings::get( 'robots_rules', array() );
		$bots    = Bots::crawlers();
		$lines   = array();
		foreach ( $rules as $slug => $rule ) {
			if ( ! isset( $bots[ $slug ] ) || ! in_array( $rule, array( 'allow', 'disallow' ), true ) ) {
				continue;
			}
			$lines[] = 'User-agent: ' . $bots[ $slug ][4];
			$lines[] = 'allow' === $rule ? 'Allow: /' : 'Disallow: /';
			$lines[] = '';
		}
		if ( 'off' !== Settings::get( 'llms_txt_mode', 'off' ) ) {
			$lines[] = '# LLM-friendly site summary: ' . home_url( '/llms.txt' );
		}
		if ( ! $lines ) {
			return '';
		}
		return "# BEGIN LLM Pulse AI crawler rules\n" . trim( implode( "\n", $lines ) ) . "\n# END LLM Pulse AI crawler rules\n";
	}

	/**
	 * Bots blocked by these rules.
	 *
	 * @return string[]
	 */
	public static function blocked() {
		$out = array();
		foreach ( (array) Settings::get( 'robots_rules', array() ) as $slug => $rule ) {
			if ( 'disallow' === $rule ) {
				$out[] = $slug;
			}
		}
		return $out;
	}
}
