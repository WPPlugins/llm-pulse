<?php
/**
 * Small, escaped rendering helpers shared by every admin page.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin;

use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Metrics;

defined( 'ABSPATH' ) || exit;

/**
 * HTML helpers. Every helper escapes its own output.
 */
final class View {

	/**
	 * Allowed HTML tags and attributes for wp_kses() on trusted admin fragments
	 * (table cells, form fields, card actions, markdown prose).
	 *
	 * @return array
	 */
	public static function allowed_html() {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}
		$allowed = wp_kses_allowed_html( 'post' );
		$extra   = array(
			'a'        => array(
				'href'             => true,
				'class'            => true,
				'target'           => true,
				'rel'              => true,
				'title'            => true,
				'style'            => true,
				'aria-label'       => true,
				'data-report-type' => true,
				'data-tab'         => true,
			),
			'button'   => array(
				'type'               => true,
				'name'               => true,
				'value'              => true,
				'class'              => true,
				'id'                 => true,
				'disabled'           => true,
				'aria-label'         => true,
				'data-action'        => true,
				'data-llmpulse-copy' => true,
			),
			'datalist' => array(
				'id' => true,
			),
			'details'  => array(
				'class' => true,
				'open'  => true,
			),
			'div'      => array(
				'class'              => true,
				'id'                 => true,
				'style'              => true,
				'aria-live'          => true,
				'data-connection'    => true,
				'data-error-code'    => true,
				'data-item'          => true,
				'data-llmpulse-poll' => true,
				'data-metric'        => true,
				'data-source'        => true,
			),
			'form'     => array(
				'action'       => true,
				'method'       => true,
				'class'        => true,
				'id'           => true,
				'data-confirm' => true,
			),
			'img'      => array(
				'src'     => true,
				'alt'     => true,
				'width'   => true,
				'height'  => true,
				'loading' => true,
				'class'   => true,
				'title'   => true,
			),
			'input'    => array(
				'type'                    => true,
				'name'                    => true,
				'value'                   => true,
				'id'                      => true,
				'class'                   => true,
				'placeholder'             => true,
				'checked'                 => true,
				'disabled'                => true,
				'readonly'                => true,
				'required'                => true,
				'min'                     => true,
				'max'                     => true,
				'maxlength'               => true,
				'autocomplete'            => true,
				'list'                    => true,
				'aria-label'              => true,
				'data-llmpulse-check-all' => true,
				'data-llmpulse-count'     => true,
			),
			'label'    => array(
				'for'   => true,
				'class' => true,
				'style' => true,
			),
			'mark'     => array(
				'class' => true,
			),
			'option'   => array(
				'value'    => true,
				'selected' => true,
				'disabled' => true,
			),
			'select'   => array(
				'name'        => true,
				'id'          => true,
				'class'       => true,
				'disabled'    => true,
				'required'    => true,
				'multiple'    => true,
				'aria-label'  => true,
				'data-filter' => true,
				'data-target' => true,
			),
			'span'     => array(
				'class'        => true,
				'style'        => true,
				'title'        => true,
				'aria-hidden'  => true,
				'aria-label'   => true,
				'aria-current' => true,
				'data-count'   => true,
			),
			'summary'  => array(
				'class' => true,
			),
			'textarea' => array(
				'name'                => true,
				'id'                  => true,
				'class'               => true,
				'rows'                => true,
				'cols'                => true,
				'placeholder'         => true,
				'disabled'            => true,
				'readonly'            => true,
				'required'            => true,
				'spellcheck'          => true,
				'aria-label'          => true,
				'data-llmpulse-count' => true,
			),
		);
		foreach ( $extra as $tag => $attrs ) {
			$allowed[ $tag ] = isset( $allowed[ $tag ] ) ? array_merge( $allowed[ $tag ], $attrs ) : $attrs;
		}
		return $allowed;
	}

	/**
	 * Opens a card.
	 *
	 * @param string          $title   Title.
	 * @param string|callable $actions Header actions (callable or HTML).
	 * @param array           $opts    id, class, subtitle.
	 */
	public static function card_start( $title = '', $actions = '', array $opts = array() ) {
		$class = 'llmpulse-card' . ( isset( $opts['class'] ) ? ' ' . $opts['class'] : '' );
		echo '<section class="' . esc_attr( $class ) . '"';
		if ( isset( $opts['id'] ) ) {
			echo ' id="' . esc_attr( $opts['id'] ) . '"';
		}
		echo '>';
		if ( $title || $actions ) {
			echo '<header class="llmpulse-card__header"><div>';
			if ( $title ) {
				echo '<h2 class="llmpulse-card__title">' . esc_html( $title ) . '</h2>';
			}
			if ( ! empty( $opts['subtitle'] ) ) {
				echo '<p class="llmpulse-card__subtitle">' . esc_html( $opts['subtitle'] ) . '</p>';
			}
			echo '</div>';
			if ( $actions ) {
				echo '<div class="llmpulse-card__actions">';
				if ( is_callable( $actions ) ) {
					call_user_func( $actions );
				} else {
					echo wp_kses( $actions, self::allowed_html() );
				}
				echo '</div>';
			}
			echo '</header>';
		}
		echo '<div class="llmpulse-card__body">';
	}

	/**
	 * Closes a card.
	 */
	public static function card_end() {
		echo '</div></section>';
	}

	/**
	 * KPI tile.
	 *
	 * @param string $label  Label.
	 * @param string $value  Formatted value.
	 * @param array  $delta  From Format::delta().
	 * @param string $help   Tooltip.
	 * @param array  $spark  Numbers for a sparkline.
	 * @param string $metric Metric key (data attribute for tests).
	 */
	public static function kpi( $label, $value, array $delta = array(), $help = '', array $spark = array(), $metric = '' ) {
		echo '<div class="llmpulse-kpi" data-metric="' . esc_attr( $metric ) . '">';
		echo '<div class="llmpulse-kpi__label">' . esc_html( $label );
		if ( $help ) {
			echo ' <span class="llmpulse-help dashicons dashicons-info-outline" title="' . esc_attr( $help ) . '" aria-label="' . esc_attr( $help ) . '"></span>';
		}
		echo '</div>';
		echo '<div class="llmpulse-kpi__value">' . esc_html( $value ) . '</div>';
		if ( ! empty( $delta['text'] ) ) {
			$cls = 'llmpulse-delta is-' . $delta['direction'] . ( $delta['good'] ? ' is-good' : ' is-bad' );
			echo '<div class="' . esc_attr( $cls ) . '">' . esc_html( $delta['text'] ) . ' <span class="llmpulse-delta__hint">' . esc_html__( 'vs previous period', 'llm-pulse' ) . '</span></div>';
		}
		if ( count( $spark ) > 1 ) {
			self::render_sparkline( $spark );
		}
		echo '</div>';
	}

	/**
	 * Outputs an inline SVG sparkline.
	 *
	 * @param array $values Numbers.
	 */
	public static function render_sparkline( array $values ) {
		$values = array_values( $values );
		$n      = count( $values );
		// Periods without a run are null: the line bridges them instead of dropping to 0.
		$known  = array_map( 'floatval', array_filter( $values, 'is_numeric' ) );
		if ( count( $known ) < 2 ) {
			return;
		}
		$max    = max( $known );
		$min    = min( $known );
		$range  = $max - $min > 0 ? $max - $min : 1;
		$points = array();
		foreach ( $values as $i => $v ) {
			if ( ! is_numeric( $v ) ) {
				continue;
			}
			$x        = round( $i / max( 1, $n - 1 ) * 100, 2 );
			$y        = round( 28 - ( ( (float) $v - $min ) / $range ) * 26, 2 );
			$points[] = $x . ',' . $y;
		}
		echo '<svg class="llmpulse-spark" viewBox="0 0 100 30" preserveAspectRatio="none" aria-hidden="true"><polyline fill="none" stroke="currentColor" stroke-width="2" vector-effect="non-scaling-stroke" points="' . esc_attr( implode( ' ', $points ) ) . '"/></svg>';
	}

	/**
	 * Inline SVG sparkline string.
	 *
	 * @param array $values Numbers.
	 * @return string
	 */
	public static function sparkline( array $values ) {
		ob_start();
		self::render_sparkline( $values );
		return (string) ob_get_clean();
	}

	/**
	 * Chart.js canvas; admin.js builds the chart from the JSON config.
	 *
	 * @param string $type     line|bar|doughnut.
	 * @param array  $labels   X labels.
	 * @param array  $datasets Chart.js datasets.
	 * @param array  $opts     height, annotations [{date,title,color}], percent (bool), stacked, horizontal.
	 */
	public static function chart( $type, array $labels, array $datasets, array $opts = array() ) {
		$height   = isset( $opts['height'] ) ? (int) $opts['height'] : 280;
		$datasets = array_values( $datasets );
		foreach ( array( 'borderColor', 'backgroundColor' ) as $key ) {
			$colors = array();
			foreach ( $datasets as $i => $set ) {
				if ( isset( $set[ $key ] ) && is_string( $set[ $key ] ) ) {
					$colors[ $i ] = $set[ $key ];
				}
			}
			foreach ( Metrics::distinct_colors( $colors ) as $i => $color ) {
				$datasets[ $i ][ $key ] = $color;
			}
		}
		// A doughnut colors its slices with one list.
		if ( 1 === count( $datasets ) && isset( $datasets[0]['backgroundColor'] ) && is_array( $datasets[0]['backgroundColor'] ) ) {
			$datasets[0]['backgroundColor'] = array_values( Metrics::distinct_colors( $datasets[0]['backgroundColor'] ) );
		}
		$config = array(
			'type'        => $type,
			'labels'      => array_values( $labels ),
			'datasets'    => $datasets,
			'percent'     => ! empty( $opts['percent'] ),
			'stacked'     => ! empty( $opts['stacked'] ),
			'horizontal'  => ! empty( $opts['horizontal'] ),
			'annotations' => isset( $opts['annotations'] ) ? array_values( $opts['annotations'] ) : array(),
			'reverse'     => ! empty( $opts['reverse'] ),
		);
		echo '<div class="llmpulse-chart" style="height:' . (int) $height . 'px"><canvas data-llmpulse-chart="' . esc_attr( wp_json_encode( $config ) ) . '" role="img" aria-label="' . esc_attr( isset( $opts['label'] ) ? $opts['label'] : '' ) . '"></canvas></div>';
	}

	/**
	 * Data table.
	 *
	 * @param array $columns key => [label, render(callable row=>trusted html), sort (api key), class, numeric].
	 * @param array $rows    Rows.
	 * @param array $opts    empty (message), sort_key, sort_dir, base_url, class, row_attr(callable).
	 */
	public static function table( array $columns, array $rows, array $opts = array() ) {
		if ( empty( $rows ) ) {
			self::empty_state( isset( $opts['empty'] ) ? $opts['empty'] : __( 'No data for these filters yet.', 'llm-pulse' ) );
			return;
		}
		$sort_key = isset( $opts['sort_key'] ) ? $opts['sort_key'] : '';
		$sort_dir = isset( $opts['sort_dir'] ) ? $opts['sort_dir'] : 'desc';
		$base     = isset( $opts['base_url'] ) ? $opts['base_url'] : '';
		echo '<div class="llmpulse-table-wrap"><table class="widefat striped llmpulse-table ' . esc_attr( isset( $opts['class'] ) ? $opts['class'] : '' ) . '"><thead><tr>';
		foreach ( $columns as $key => $col ) {
			$cls = ! empty( $col['numeric'] ) ? 'num' : '';
			echo '<th scope="col" class="' . esc_attr( $cls . ' col-' . $key ) . '">';
			if ( ! empty( $col['sort'] ) && $base ) {
				$is   = $sort_key === $col['sort'];
				$next = $is && 'desc' === $sort_dir ? 'asc' : 'desc';
				$url  = add_query_arg(
					array(
						'orderby' => $col['sort'],
						'order'   => $next,
						'paged'   => 1,
					),
					$base
				);
				echo '<a href="' . esc_url( $url ) . '" class="llmpulse-sort' . ( $is ? ' is-' . esc_attr( $sort_dir ) : '' ) . '">' . esc_html( $col['label'] ) . '</a>';
			} else {
				echo esc_html( $col['label'] );
			}
			echo '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$attr = isset( $opts['row_attr'] ) && is_callable( $opts['row_attr'] ) ? call_user_func( $opts['row_attr'], $row ) : array();
			echo '<tr';
			if ( is_array( $attr ) ) {
				foreach ( $attr as $attr_name => $attr_value ) {
					echo ' ' . esc_attr( $attr_name ) . '="' . esc_attr( $attr_value ) . '"';
				}
			}
			echo '>';
			foreach ( $columns as $key => $col ) {
				$cls = ! empty( $col['numeric'] ) ? 'num' : '';
				echo '<td class="' . esc_attr( $cls . ' col-' . $key ) . '">';
				if ( isset( $col['render'] ) && is_callable( $col['render'] ) ) {
					echo wp_kses( (string) call_user_func( $col['render'], $row ), self::allowed_html() );
				} else {
					$value = isset( $row[ $key ] ) ? $row[ $key ] : '';
					echo esc_html( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) );
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Pagination links.
	 *
	 * @param int    $page     Current page.
	 * @param int    $per_page Per page.
	 * @param int    $total    Total rows.
	 * @param string $base     Base URL.
	 */
	public static function pagination( $page, $per_page, $total, $base ) {
		$pages = (int) ceil( max( 0, (int) $total ) / max( 1, (int) $per_page ) );
		if ( $pages <= 1 ) {
			return;
		}
		echo '<nav class="llmpulse-pagination" aria-label="' . esc_attr__( 'Pagination', 'llm-pulse' ) . '">';
		/* translators: 1: number of items. */
		echo '<span class="llmpulse-pagination__total">' . esc_html( sprintf( _n( '%s item', '%s items', (int) $total, 'llm-pulse' ), number_format_i18n( (int) $total ) ) ) . '</span>';
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page - 1, $base ) ) . '">‹ ' . esc_html__( 'Previous', 'llm-pulse' ) . '</a>';
		}
		/* translators: 1: current page, 2: total pages. */
		echo '<span class="llmpulse-pagination__pages">' . esc_html( sprintf( __( 'Page %1$s of %2$s', 'llm-pulse' ), number_format_i18n( $page ), number_format_i18n( $pages ) ) ) . '</span>';
		if ( $page < $pages ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page + 1, $base ) ) . '">' . esc_html__( 'Next', 'llm-pulse' ) . ' ›</a>';
		}
		echo '</nav>';
	}

	/**
	 * Empty state.
	 *
	 * @param string          $message Message.
	 * @param string|callable $action  Action callable or HTML.
	 */
	public static function empty_state( $message, $action = '' ) {
		echo '<div class="llmpulse-empty"><p>' . esc_html( $message ) . '</p>';
		if ( is_callable( $action ) ) {
			call_user_func( $action );
		} elseif ( '' !== $action ) {
			echo wp_kses( $action, self::allowed_html() );
		}
		echo '</div>';
	}

	/**
	 * Outputs a badge.
	 *
	 * @param string $text    Text.
	 * @param string $variant neutral|good|bad|warn|info|brand.
	 */
	public static function render_badge( $text, $variant = 'neutral' ) {
		echo '<span class="llmpulse-badge is-' . esc_attr( $variant ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Badge HTML.
	 *
	 * @param string $text    Text.
	 * @param string $variant neutral|good|bad|warn|info|brand.
	 * @return string
	 */
	public static function badge( $text, $variant = 'neutral' ) {
		ob_start();
		self::render_badge( $text, $variant );
		return (string) ob_get_clean();
	}

	/**
	 * Outputs a badge for an API status value.
	 *
	 * @param string $status Status.
	 */
	public static function render_status( $status ) {
		$good    = array( 'completed', 'connected', 'active', 'pass', 'fixed', 'cited', 'drafted', 'accepted', 'positive', 'very_positive' );
		$bad     = array( 'failed', 'blocked', 'fail', 'unreachable', 'lost', 'negative', 'very_negative', 'critical', 'reconnect_required' );
		$warn    = array( 'pending', 'processing', 'queued', 'running', 'in_progress', 'review', 'warn', 'paused', 'high', 'sending' );
		$variant = in_array( $status, $good, true ) ? 'good' : ( in_array( $status, $bad, true ) ? 'bad' : ( in_array( $status, $warn, true ) ? 'warn' : 'neutral' ) );
		self::render_badge( I18n::status( $status ), $variant );
	}

	/**
	 * Badge HTML for an API status value.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status( $status ) {
		ob_start();
		self::render_status( $status );
		return (string) ob_get_clean();
	}

	/**
	 * Outputs an AI model with its logo.
	 *
	 * @param string $model Model key.
	 */
	public static function render_model( $model ) {
		$logo = I18n::model_logo( $model );
		echo '<span class="llmpulse-model">';
		if ( $logo ) {
			echo '<img src="' . esc_url( $logo ) . '" alt="" width="16" height="16" loading="lazy" />';
		}
		echo esc_html( I18n::model( $model ) ) . '</span>';
	}

	/**
	 * AI model HTML with its logo.
	 *
	 * @param string $model Model key.
	 * @return string
	 */
	public static function model( $model ) {
		ob_start();
		self::render_model( $model );
		return (string) ob_get_clean();
	}

	/**
	 * Outputs an external link to the LLM Pulse app.
	 *
	 * @param string $url   URL.
	 * @param string $label Label.
	 * @param string $class Extra classes.
	 */
	public static function render_external( $url, $label, $class = '' ) {
		if ( ! $url ) {
			return;
		}
		echo '<a class="llmpulse-external ' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . ' <span class="dashicons dashicons-external" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( '(opens in a new tab)', 'llm-pulse' ) . '</span></a>';
	}

	/**
	 * External link HTML to the LLM Pulse app.
	 *
	 * @param string $url   URL.
	 * @param string $label Label.
	 * @param string $class Extra classes.
	 * @return string
	 */
	public static function external( $url, $label, $class = '' ) {
		ob_start();
		self::render_external( $url, $label, $class );
		return (string) ob_get_clean();
	}

	/**
	 * Outputs a score ring (0-100) with optional grade.
	 *
	 * @param float|null $score Score.
	 * @param string     $grade Grade letter.
	 * @param string     $label Caption.
	 */
	public static function render_score( $score, $grade = '', $label = '' ) {
		if ( null === $score || '' === $score ) {
			echo '<div class="llmpulse-score is-empty"><span>–</span>';
			if ( $label ) {
				echo '<small>' . esc_html( $label ) . '</small>';
			}
			echo '</div>';
			return;
		}
		$score   = max( 0, min( 100, (float) $score ) );
		$variant = $score >= 75 ? 'good' : ( $score >= 50 ? 'warn' : 'bad' );
		$deg     = round( $score * 3.6 );
		echo '<div class="llmpulse-score is-' . esc_attr( $variant ) . '" style="--llmpulse-score:' . esc_attr( (string) $deg ) . 'deg"><span>' . esc_html( number_format_i18n( $score ) );
		if ( $grade ) {
			echo '<em>' . esc_html( $grade ) . '</em>';
		}
		echo '</span>';
		if ( $label ) {
			echo '<small>' . esc_html( $label ) . '</small>';
		}
		echo '</div>';
	}

	/**
	 * Score ring HTML (0-100) with optional grade.
	 *
	 * @param float|null $score Score.
	 * @param string     $grade Grade letter.
	 * @param string     $label Caption.
	 * @return string
	 */
	public static function score( $score, $grade = '', $label = '' ) {
		ob_start();
		self::render_score( $score, $grade, $label );
		return (string) ob_get_clean();
	}

	/**
	 * Outputs a horizontal bar 0-100.
	 *
	 * @param float  $value Value 0-100.
	 * @param string $label Text inside.
	 */
	public static function render_bar( $value, $label = '' ) {
		$value = max( 0, min( 100, (float) $value ) );
		echo '<div class="llmpulse-bar"><span style="width:' . esc_attr( (string) round( $value, 1 ) ) . '%"></span><em>' . esc_html( $label ? $label : Format::percent( $value ) ) . '</em></div>';
	}

	/**
	 * Horizontal bar HTML 0-100.
	 *
	 * @param float  $value Value 0-100.
	 * @param string $label Text inside.
	 * @return string
	 */
	public static function bar( $value, $label = '' ) {
		ob_start();
		self::render_bar( $value, $label );
		return (string) ob_get_clean();
	}

	/**
	 * Tabs navigation.
	 *
	 * @param array  $tabs    key => label.
	 * @param string $current Current key.
	 * @param string $base    Base URL.
	 */
	public static function tabs( array $tabs, $current, $base ) {
		echo '<nav class="nav-tab-wrapper llmpulse-tabs">';
		foreach ( $tabs as $key => $label ) {
			$url = add_query_arg( 'tab', $key, remove_query_arg( array( 'paged', 'orderby', 'order', 'id', 'view' ), $base ) );
			echo '<a href="' . esc_url( $url ) . '" class="nav-tab' . ( $key === $current ? ' nav-tab-active' : '' ) . '" data-tab="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Outputs a POST form to admin-post.php running one plugin action.
	 *
	 * @param string $action Action name (Actions::handle_<action>).
	 * @param array  $fields Hidden fields name => value.
	 * @param string $label  Button label.
	 * @param array  $opts   class (button classes), confirm (text), inline (bool), inner (callable or HTML before the button), id.
	 */
	public static function render_action_form( $action, array $fields, $label, array $opts = array() ) {
		$class = isset( $opts['class'] ) ? $opts['class'] : 'button';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="llmpulse-action-form' . ( ! empty( $opts['inline'] ) ? ' llmpulse-inline-form' : '' ) . '"';
		if ( isset( $opts['confirm'] ) ) {
			echo ' data-confirm="' . esc_attr( $opts['confirm'] ) . '"';
		}
		if ( isset( $opts['id'] ) ) {
			echo ' id="' . esc_attr( $opts['id'] ) . '"';
		}
		echo '>';
		echo '<input type="hidden" name="action" value="llmpulse" />';
		echo '<input type="hidden" name="llmpulse_action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( 'llmpulse_' . $action, '_llmpulse_nonce' );
		foreach ( $fields as $name => $value ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $v ) {
					echo '<input type="hidden" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $v ) . '" />';
				}
			} else {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
			}
		}
		if ( isset( $opts['inner'] ) ) {
			if ( is_callable( $opts['inner'] ) ) {
				call_user_func( $opts['inner'] );
			} elseif ( '' !== $opts['inner'] ) {
				echo wp_kses( $opts['inner'], self::allowed_html() );
			}
		}
		echo '<button type="submit" class="' . esc_attr( $class ) . '" data-action="' . esc_attr( $action ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Action form HTML.
	 *
	 * @param string $action Action name (Actions::handle_<action>).
	 * @param array  $fields Hidden fields name => value.
	 * @param string $label  Button label.
	 * @param array  $opts   class (button classes), confirm (text), inline (bool), inner (callable or HTML before the button), id.
	 * @return string
	 */
	public static function action_form( $action, array $fields, $label, array $opts = array() ) {
		ob_start();
		self::render_action_form( $action, $fields, $label, $opts );
		return (string) ob_get_clean();
	}

	/**
	 * Opens a POST form for a richer action form; close with form_end().
	 *
	 * @param string $action Action.
	 * @param array  $opts   class, id, confirm.
	 */
	public static function form_start( $action, array $opts = array() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="llmpulse-form ' . esc_attr( isset( $opts['class'] ) ? $opts['class'] : '' ) . '"';
		if ( isset( $opts['confirm'] ) ) {
			echo ' data-confirm="' . esc_attr( $opts['confirm'] ) . '"';
		}
		if ( isset( $opts['id'] ) ) {
			echo ' id="' . esc_attr( $opts['id'] ) . '"';
		}
		echo '>';
		echo '<input type="hidden" name="action" value="llmpulse" />';
		echo '<input type="hidden" name="llmpulse_action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( 'llmpulse_' . $action, '_llmpulse_nonce' );
		if ( isset( $_SERVER['REQUEST_URI'] ) ) {
			echo '<input type="hidden" name="_llmpulse_back" value="' . esc_attr( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) . '" />'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw.
		}
	}

	/**
	 * Closes form_start().
	 *
	 * @param string $label Submit label ('' for none).
	 * @param string $class Button class.
	 */
	public static function form_end( $label = '', $class = 'button button-primary' ) {
		if ( $label ) {
			echo '<p class="submit"><button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></p>';
		}
		echo '</form>';
	}

	/**
	 * Labeled field row.
	 *
	 * @param string          $label Label.
	 * @param string|callable $input Input callable or HTML.
	 * @param string          $help  Help text.
	 * @param string          $for   Input id.
	 */
	public static function field( $label, $input, $help = '', $for = '' ) {
		echo '<div class="llmpulse-field">';
		echo '<label';
		if ( $for ) {
			echo ' for="' . esc_attr( $for ) . '"';
		}
		echo '>' . esc_html( $label ) . '</label>';
		if ( is_callable( $input ) ) {
			call_user_func( $input );
		} else {
			echo wp_kses( $input, self::allowed_html() );
		}
		if ( $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Outputs a <select> element.
	 *
	 * @param string $name     Name.
	 * @param array  $options  value => label.
	 * @param string $selected Selected.
	 * @param array  $attrs    Extra attributes.
	 */
	public static function render_select( $name, array $options, $selected = '', array $attrs = array() ) {
		echo '<select name="' . esc_attr( $name ) . '"';
		foreach ( $attrs as $k => $v ) {
			echo ' ' . esc_attr( $k ) . '="' . esc_attr( $v ) . '"';
		}
		echo '>';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"';
			selected( (string) $selected, (string) $value );
			echo '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * <select> HTML.
	 *
	 * @param string $name     Name.
	 * @param array  $options  value => label.
	 * @param string $selected Selected.
	 * @param array  $attrs    Extra attributes.
	 * @return string
	 */
	public static function select( $name, array $options, $selected = '', array $attrs = array() ) {
		ob_start();
		self::render_select( $name, $options, $selected, $attrs );
		return (string) ob_get_clean();
	}

	/**
	 * Escaped multi-line text with paragraph breaks and **bold** support.
	 *
	 * @param string $text Text (markdown-ish).
	 * @return string
	 */
	public static function rich_text( $text ) {
		return \LLMPulse\Support\Markdown::to_html( (string) $text );
	}

	/**
	 * Admin URL of a plugin page.
	 *
	 * @param string $page Page slug without llmpulse- prefix ('' for overview).
	 * @param array  $args Args.
	 * @return string
	 */
	public static function page_url( $page, array $args = array() ) {
		$slug = '' === $page ? 'llmpulse' : 'llmpulse-' . $page;
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Outputs progress steps for async work, polled by admin.js.
	 *
	 * @param string $rest_path REST path under llmpulse/v1 returning {status, done}.
	 * @param string $label     Label.
	 */
	public static function render_poller( $rest_path, $label ) {
		echo '<div class="llmpulse-poller" data-llmpulse-poll="' . esc_attr( $rest_path ) . '"><span class="spinner is-active"></span> <span class="llmpulse-poller__label">' . esc_html( $label ) . '</span></div>';
	}

	/**
	 * Progress steps HTML for async work, polled by admin.js.
	 *
	 * @param string $rest_path REST path under llmpulse/v1 returning {status, done}.
	 * @param string $label     Label.
	 * @return string
	 */
	public static function poller( $rest_path, $label ) {
		ob_start();
		self::render_poller( $rest_path, $label );
		return (string) ob_get_clean();
	}
}
