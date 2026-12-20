<?php
/**
 * Readers for the metrics response shapes.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts project figures from /metrics/* answers.
 */
final class Metrics {

	/**
	 * Chart palette, the brand color first.
	 */
	const PALETTE = array( '#2f00ff', '#f97316', '#10b981', '#e11d48', '#0ea5e9', '#a855f7', '#eab308', '#64748b', '#14b8a6', '#db2777' );

	/**
	 * Tracking cadence of the account for this request.
	 *
	 * @var string|null
	 */
	private static $cadence = null;

	/**
	 * Summary total of an actor for a metric.
	 *
	 * @param array|null $summary  /metrics/summary response.
	 * @param string     $metric   Metric key.
	 * @param string     $type     project|competitor.
	 * @param int|null   $actor_id Actor id (competitors).
	 * @return float|null
	 */
	public static function total( $summary, $metric, $type = 'project', $actor_id = null ) {
		$rows = self::summary_rows( $summary, $metric );
		foreach ( $rows as $row ) {
			if ( isset( $row['actor']['type'] ) && $row['actor']['type'] === $type && ( null === $actor_id || (int) $row['actor']['id'] === (int) $actor_id ) ) {
				return isset( $row['total'] ) && null !== $row['total'] ? (float) $row['total'] : null;
			}
		}
		return null;
	}

	/**
	 * Summary rows of a metric, trying the aliases the API may return it under.
	 *
	 * @param array|null $summary Summary.
	 * @param string     $metric  Metric.
	 * @return array
	 */
	public static function summary_rows( $summary, $metric ) {
		if ( ! is_array( $summary ) || ! isset( $summary['summary'] ) || ! is_array( $summary['summary'] ) ) {
			return array();
		}
		foreach ( self::aliases( $metric ) as $key ) {
			if ( isset( $summary['summary'][ $key ] ) && is_array( $summary['summary'][ $key ] ) ) {
				return $summary['summary'][ $key ];
			}
		}
		return array();
	}

	/**
	 * Metric aliases.
	 *
	 * @param string $metric Metric.
	 * @return string[]
	 */
	public static function aliases( $metric ) {
		$groups = array(
			array( 'visibility', 'mention_rate' ),
			array( 'ai_visibility_score', 'weighted_visibility' ),
		);
		foreach ( $groups as $group ) {
			if ( in_array( $metric, $group, true ) ) {
				return $group;
			}
		}
		return array( $metric );
	}

	/**
	 * Series of one actor as date => value.
	 *
	 * @param array|null $response Timeseries or summary response.
	 * @param string     $metric   Metric.
	 * @param string     $type     Actor type.
	 * @param int|null   $actor_id Actor id.
	 * @return array
	 */
	public static function series( $response, $metric, $type = 'project', $actor_id = null ) {
		if ( ! is_array( $response ) || empty( $response['series'] ) ) {
			return array();
		}
		foreach ( self::aliases( $metric ) as $key ) {
			if ( empty( $response['series'][ $key ] ) ) {
				continue;
			}
			foreach ( $response['series'][ $key ] as $s ) {
				if ( isset( $s['actor']['type'] ) && $s['actor']['type'] === $type && ( null === $actor_id || (int) $s['actor']['id'] === (int) $actor_id ) ) {
					$out = array();
					foreach ( isset( $s['data'] ) ? $s['data'] : array() as $p ) {
						$out[ $p['date'] ] = null === $p['value'] ? null : (float) $p['value'];
					}
					return self::without_empty_periods( $out, $response, $key );
				}
			}
		}
		return array();
	}

	/**
	 * Every actor series of a metric: [ [actor, data(date=>value)] ].
	 *
	 * @param array|null $response Response.
	 * @param string     $metric   Metric.
	 * @return array
	 */
	public static function all_series( $response, $metric ) {
		$out = array();
		if ( ! is_array( $response ) || empty( $response['series'] ) ) {
			return $out;
		}
		foreach ( self::aliases( $metric ) as $key ) {
			if ( empty( $response['series'][ $key ] ) ) {
				continue;
			}
			foreach ( $response['series'][ $key ] as $s ) {
				$data = array();
				foreach ( isset( $s['data'] ) ? $s['data'] : array() as $p ) {
					$data[ $p['date'] ] = null === $p['value'] ? null : (float) $p['value'];
				}
				$out[] = array(
					'actor' => $s['actor'],
					'data'  => self::without_empty_periods( $data, $response, $key ),
				);
			}
			break;
		}
		return $out;
	}

	/**
	 * Whether any series of all_series() holds a value. The API returns every
	 * day or period of the window, so a window without tracking runs has dates
	 * but no values.
	 *
	 * @param array $all all_series() result.
	 * @return bool
	 */
	public static function has_values( array $all ) {
		foreach ( $all as $s ) {
			foreach ( $s['data'] as $value ) {
				if ( null !== $value ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Current Share of Voice of the project from /metrics/sov.
	 *
	 * @param array|null $sov Response.
	 * @return array { share, previous, avg }
	 */
	public static function project_sov( $sov ) {
		if ( is_array( $sov ) && ! empty( $sov['current'] ) ) {
			foreach ( $sov['current'] as $row ) {
				if ( isset( $row['actor']['type'] ) && 'project' === $row['actor']['type'] ) {
					return array(
						'share'    => isset( $row['share'] ) ? (float) $row['share'] : null,
						'previous' => isset( $row['previous_share'] ) ? $row['previous_share'] : null,
						'avg'      => isset( $row['avg_share'] ) ? $row['avg_share'] : null,
					);
				}
			}
		}
		return array(
			'share'    => null,
			'previous' => null,
			'avg'      => null,
		);
	}

	/**
	 * Granularity that keeps a chart readable for a window.
	 *
	 * @param int $days Days.
	 * @return string
	 */
	public static function granularity_for( $days ) {
		$by_range = $days > 200 ? 'month' : ( $days > 45 ? 'week' : 'day' );
		$order    = array(
			'day'   => 0,
			'week'  => 1,
			'month' => 2,
		);
		$cadence  = self::cadence();
		// Never finer than the account's tracking cadence: a weekly account has
		// one point per week, not six days of nothing between runs.
		return $order[ $cadence ] > $order[ $by_range ] ? $cadence : $by_range;
	}

	/**
	 * The account's tracking cadence as a granularity: day, week or month.
	 *
	 * @return string
	 */
	public static function cadence() {
		if ( null !== self::$cadence ) {
			return self::$cadence;
		}
		$cadence = 'day';
		if ( \LLMPulse\Support\Settings::is_connected() ) {
			$account = \LLMPulse\Api\Api::try_get( '/account' );
			$map     = array(
				'daily'   => 'day',
				'weekly'  => 'week',
				'monthly' => 'month',
			);
			$freq    = is_array( $account ) && isset( $account['tracking_frequency'] ) ? (string) $account['tracking_frequency'] : '';
			$cadence = isset( $map[ $freq ] ) ? $map[ $freq ] : 'day';
		}
		self::$cadence = $cadence;
		return $cadence;
	}

	/**
	 * Drops the points of periods without a tracking run: the API reports 0
	 * mentions for them, and a 0 there would be invented, not measured. The
	 * line bridges the gap instead. Needs the "responses" metric in the same
	 * response (Api::get adds it to every metrics read).
	 *
	 * @param array  $data     date => value.
	 * @param array  $response Metrics response.
	 * @param string $metric   Metric key of $data.
	 * @return array
	 */
	public static function without_empty_periods( array $data, $response, $metric ) {
		if ( 'responses' === $metric || empty( $response['series']['responses'] ) ) {
			return $data;
		}
		$runs = array();
		foreach ( $response['series']['responses'] as $s ) {
			if ( isset( $s['actor']['type'] ) && 'project' === $s['actor']['type'] ) {
				foreach ( isset( $s['data'] ) ? $s['data'] : array() as $p ) {
					$runs[ $p['date'] ] = (float) $p['value'] > 0;
				}
			}
		}
		foreach ( $data as $date => $value ) {
			if ( isset( $runs[ $date ] ) && ! $runs[ $date ] ) {
				$data[ $date ] = null;
			}
		}
		return $data;
	}

	/**
	 * Stable color of an actor: the brand is always LLM Pulse blue, each
	 * competitor keeps its color on every chart.
	 *
	 * @param array $actor Actor (type, id or competitor_id, name).
	 * @return string
	 */
	public static function actor_color( $actor ) {
		if ( ! is_array( $actor ) || ( isset( $actor['type'] ) && 'project' === $actor['type'] ) ) {
			return self::color( 0 );
		}
		$id = isset( $actor['competitor_id'] ) && $actor['competitor_id'] ? (int) $actor['competitor_id'] : ( isset( $actor['id'] ) ? (int) $actor['id'] : 0 );
		if ( ! $id && isset( $actor['name'] ) ) {
			$id = (int) sprintf( '%u', crc32( (string) $actor['name'] ) );
		}
		return self::color( 1 + ( $id % 9 ) );
	}

	/**
	 * Brand palette for chart series (project first).
	 *
	 * @param int $i Index.
	 * @return string
	 */
	public static function color( $i ) {
		return self::PALETTE[ $i % count( self::PALETTE ) ];
	}

	/**
	 * Colors of the series of one chart, each palette color used once: a series
	 * whose color an earlier one took gets the next free color (never the
	 * brand's). actor_color() derives a competitor's color from its id, so two
	 * competitors can share one. Colors outside the palette stay as they are.
	 *
	 * @param string[] $colors Colors, in series order.
	 * @return string[] Same keys.
	 */
	public static function distinct_colors( array $colors ) {
		$used = array();
		foreach ( $colors as $key => $color ) {
			if ( in_array( $color, self::PALETTE, true ) && in_array( $color, $used, true ) ) {
				foreach ( array_slice( self::PALETTE, 1 ) as $free ) {
					if ( ! in_array( $free, $used, true ) ) {
						$colors[ $key ] = $free;
						break;
					}
				}
			}
			$used[] = $colors[ $key ];
		}
		return $colors;
	}

	/**
	 * Groups a daily count series ([{date, value}]) into the account's
	 * tracking periods (weeks start on Monday), so a weekly account sees one
	 * bar per run instead of six empty days between runs.
	 *
	 * @param array $points Points with date (Y-m-d) and value.
	 * @return array Points with date (period start) and value (sum).
	 */
	public static function by_cadence( array $points ) {
		$cadence = self::cadence();
		if ( 'day' === $cadence ) {
			return array_values( $points );
		}
		$out = array();
		foreach ( $points as $p ) {
			if ( ! is_array( $p ) || empty( $p['date'] ) ) {
				continue;
			}
			$ts  = strtotime( substr( (string) $p['date'], 0, 10 ) . ' 00:00:00 UTC' );
			$key = 'month' === $cadence ? gmdate( 'Y-m-01', $ts ) : gmdate( 'Y-m-d', $ts - ( (int) gmdate( 'N', $ts ) - 1 ) * DAY_IN_SECONDS );
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'date'  => $key,
					'value' => 0,
				);
			}
			$out[ $key ]['value'] += isset( $p['value'] ) ? (float) $p['value'] : 0;
		}
		ksort( $out );
		return array_values( $out );
	}
}
