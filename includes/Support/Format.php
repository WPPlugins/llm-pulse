<?php
/**
 * Number, percent, delta and date formatting in the admin's locale.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Formatting helpers.
 */
final class Format {

	/**
	 * Integer or decimal number.
	 *
	 * @param mixed $value    Value.
	 * @param int   $decimals Decimals.
	 * @return string
	 */
	public static function number( $value, $decimals = 0 ) {
		if ( null === $value || '' === $value ) {
			return '–';
		}
		return number_format_i18n( (float) $value, $decimals );
	}

	/**
	 * Percent of a 0-100 value (the API's scale).
	 *
	 * @param mixed $value    Value 0-100.
	 * @param int   $decimals Decimals.
	 * @return string
	 */
	public static function percent( $value, $decimals = 1 ) {
		if ( null === $value || '' === $value ) {
			return '–';
		}
		/* translators: %s: a number. Percent sign placement follows the language. */
		return sprintf( _x( '%s%%', 'percent value', 'llm-pulse' ), number_format_i18n( (float) $value, $decimals ) );
	}

	/**
	 * Formats a metric by its kind.
	 *
	 * @param string $metric Metric key.
	 * @param mixed  $value  Value.
	 * @return string
	 */
	public static function metric( $metric, $value ) {
		if ( in_array( $metric, array( 'mention_rate', 'visibility', 'citation_rate', 'share_of_voice', 'sov', 'avg_visibility', 'avg_mention_rate' ), true ) || 0 === strpos( (string) $metric, 'sentiment_' ) ) {
			return self::percent( $value );
		}
		if ( in_array( $metric, array( 'ai_visibility_score', 'weighted_visibility', 'net_sentiment' ), true ) ) {
			return self::number( $value, 1 );
		}
		if ( in_array( $metric, array( 'avg_position', 'avg_mention_position', 'avg_citation_position' ), true ) ) {
			return self::number( $value, 2 );
		}
		return self::number( $value );
	}

	/**
	 * Signed delta with direction, for KPI cards.
	 *
	 * @param float|null $current  Current.
	 * @param float|null $previous Previous.
	 * @param bool       $lower_is_better True for positions.
	 * @param bool       $points   Show as percentage points.
	 * @return array { text, direction: up|down|flat, good: bool }
	 */
	public static function delta( $current, $previous, $lower_is_better = false, $points = false ) {
		if ( null === $current || null === $previous ) {
			return array(
				'text'      => '',
				'direction' => 'flat',
				'good'      => true,
			);
		}
		$diff = (float) $current - (float) $previous;
		if ( abs( $diff ) < 0.05 ) {
			return array(
				'text'      => __( 'No change', 'llm-pulse' ),
				'direction' => 'flat',
				'good'      => true,
			);
		}
		$sign = $diff > 0 ? '+' : '−';
		if ( $points ) {
			/* translators: %s: number of percentage points, e.g. +2.5 */
			$text = sprintf( __( '%s pts', 'llm-pulse' ), $sign . number_format_i18n( abs( $diff ), 1 ) );
		} elseif ( 0.0 !== (float) $previous ) {
			$text = $sign . number_format_i18n( abs( $diff / (float) $previous * 100 ), 1 ) . '%';
		} else {
			$text = $sign . number_format_i18n( abs( $diff ), 1 );
		}
		$up = $diff > 0;
		return array(
			'text'      => $text,
			'direction' => $up ? 'up' : 'down',
			'good'      => $lower_is_better ? ! $up : $up,
		);
	}

	/**
	 * Date in the site's format.
	 *
	 * @param string $iso ISO 8601 date or timestamp.
	 * @param bool   $with_time Include time.
	 * @return string
	 */
	public static function date( $iso, $with_time = false ) {
		if ( empty( $iso ) ) {
			return '–';
		}
		$ts = is_numeric( $iso ) ? (int) $iso : strtotime( (string) $iso );
		if ( ! $ts ) {
			return esc_html( (string) $iso );
		}
		$format = get_option( 'date_format' ) . ( $with_time ? ' ' . get_option( 'time_format' ) : '' );
		return wp_date( $format, $ts );
	}

	/**
	 * "3 hours ago".
	 *
	 * @param string|int $iso Date.
	 * @return string
	 */
	public static function ago( $iso ) {
		if ( empty( $iso ) ) {
			return '–';
		}
		$ts = is_numeric( $iso ) ? (int) $iso : strtotime( (string) $iso );
		if ( ! $ts ) {
			return '–';
		}
		/* translators: %s: human readable time difference, e.g. 3 hours. */
		return sprintf( __( '%s ago', 'llm-pulse' ), human_time_diff( $ts, time() ) );
	}

	/**
	 * Truncates text on a word boundary.
	 *
	 * @param string $text  Text.
	 * @param int    $chars Max chars.
	 * @return string
	 */
	public static function excerpt( $text, $chars = 180 ) {
		$text = trim( wp_strip_all_tags( (string) $text ) );
		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $text ) <= $chars : strlen( $text ) <= $chars ) {
			return $text;
		}
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $chars ) : substr( $text, 0, $chars );
		$pos = strrpos( $cut, ' ' );
		return ( $pos ? substr( $cut, 0, $pos ) : $cut ) . '…';
	}

	/**
	 * Host of a URL without www.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function host( $url ) {
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		return preg_replace( '/^www\./', '', strtolower( $host ) );
	}
}
