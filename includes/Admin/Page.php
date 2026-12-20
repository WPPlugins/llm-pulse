<?php
/**
 * Base class of every LLM Pulse admin page: header, filters, tabs, sections
 * that degrade one by one on API errors.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin;

use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Errors;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin page skeleton.
 */
abstract class Page {

	/**
	 * Query args that describe the view being filtered and survive a filter change.
	 */
	const VIEW_STATE = array( 'agent', 'answer', 'audit', 'basis', 'bots', 'brand2', 'citation_filter', 'competitor', 'content_type', 'draft', 'edit', 'event', 'gap', 'item', 'item_status', 'kind', 'list', 'mention_filter', 'missing', 'order', 'orderby', 'owned', 'p404', 'path', 'post', 'product', 'prompt', 'property', 'provider', 'q', 'report', 'run', 's', 'sha', 'sort', 'source', 'source_type', 'state', 'status', 'study', 'task', 'task_type', 'topic', 'type', 'unmatched', 'url', 'view' );

	/**
	 * Parsed filters.
	 *
	 * @var array|null
	 */
	protected $filters = null;

	/**
	 * Page slug suffix ('' for the overview): llmpulse-<slug>.
	 *
	 * @return string
	 */
	abstract public function slug();

	/**
	 * Page title.
	 *
	 * @return string
	 */
	abstract public function title();

	/**
	 * Page body.
	 */
	abstract protected function content();

	/**
	 * Menu label.
	 *
	 * @return string
	 */
	public function menu_title() {
		return $this->title();
	}

	/**
	 * Capability needed.
	 *
	 * @return string
	 */
	public function capability() {
		return Capabilities::VIEW;
	}

	/**
	 * Filters this page shows (subset of range, model, country, language, tag, brand_kind).
	 *
	 * @return string[]
	 */
	public function filter_names() {
		return array();
	}

	/**
	 * Tabs key => label.
	 *
	 * @return array
	 */
	public function tabs() {
		return array();
	}

	/**
	 * Whether the page needs a connected project.
	 *
	 * @return bool
	 */
	public function needs_connection() {
		return true;
	}

	/**
	 * Whether the page appears in the menu.
	 *
	 * @return bool
	 */
	public function in_menu() {
		return true;
	}

	/**
	 * Full page slug.
	 *
	 * @return string
	 */
	public function page_slug() {
		return '' === $this->slug() ? 'llmpulse' : 'llmpulse-' . $this->slug();
	}

	/**
	 * Current tab key.
	 *
	 * @return string
	 */
	public function current_tab() {
		$tabs = $this->tabs();
		if ( ! $tabs ) {
			return '';
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		return isset( $tabs[ $tab ] ) ? $tab : (string) array_key_first( $tabs );
	}

	/**
	 * Renders the page.
	 */
	public function render() {
		if ( ! current_user_can( $this->capability() ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'llm-pulse' ) );
		}
		echo '<div class="wrap llmpulse-wrap" data-llmpulse-page="' . esc_attr( $this->page_slug() ) . '">';
		$this->header();
		Notices::render();
		if ( $this->needs_connection() && ! Settings::is_connected() ) {
			$this->connect_prompt();
			echo '</div>';
			return;
		}
		$tabs = $this->tabs();
		if ( $tabs ) {
			View::tabs( $tabs, $this->current_tab(), $this->base_url( array(), false ) );
		}
		if ( $this->filter_names() ) {
			$this->filter_bar();
		}
		echo '<div class="llmpulse-content">';
		try {
			$this->content();
		} catch ( ApiError $e ) {
			Errors::render( $e );
		}
		echo '</div>';
		$this->footer();
		echo '</div>';
	}

	/**
	 * Header with brand, project and actions.
	 */
	protected function header() {
		echo '<header class="llmpulse-header">';
		echo '<div class="llmpulse-header__brand"><img src="' . esc_url( LLMPULSE_URL . 'assets/img/llmpulse-mark.svg' ) . '" alt="" width="28" height="28" />';
		echo '<div><span class="llmpulse-header__product">LLM Pulse</span><h1>' . esc_html( $this->title() ) . '</h1></div></div>';
		echo '<div class="llmpulse-header__meta">';
		if ( Settings::is_connected() ) {
			$name = Settings::get( 'project_name' );
			echo '<span class="llmpulse-project-chip" title="' . esc_attr__( 'Connected LLM Pulse project', 'llm-pulse' ) . '"><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>' . esc_html( $name ? $name : '#' . Settings::project_id() ) . '</span>';
			if ( Api::is_mcp() ) {
				View::render_badge( __( 'Signed in', 'llm-pulse' ), 'info' );
			}
			View::render_action_form( 'refresh', array( 'back' => $this->current_url() ), __( 'Refresh data', 'llm-pulse' ), array( 'class' => 'button', 'inline' => true ) );
			View::render_external( $this->app_link(), __( 'Open in LLM Pulse', 'llm-pulse' ), 'button button-secondary' );
		}
		echo '</div></header>';
	}

	/**
	 * The matching page in the LLM Pulse app.
	 *
	 * @return string
	 */
	protected function app_link() {
		return Settings::app_url( '/app/overview' );
	}

	/**
	 * Footer with data freshness.
	 */
	protected function footer() {
		if ( ! Settings::is_connected() ) {
			return;
		}
		echo '<footer class="llmpulse-footer"><p>';
		esc_html_e( 'Data from LLM Pulse. Reports are cached to keep your site fast; use Refresh data to fetch the latest numbers.', 'llm-pulse' );
		echo '</p></footer>';
	}

	/**
	 * Shown when the site is not connected yet.
	 */
	protected function connect_prompt() {
		echo '<div class="llmpulse-hero">';
		echo '<img src="' . esc_url( LLMPULSE_URL . 'assets/img/llmpulse-mark.svg' ) . '" alt="" width="56" height="56" />';
		echo '<h2>' . esc_html__( 'See how AI assistants talk about your brand', 'llm-pulse' ) . '</h2>';
		echo '<p>' . esc_html__( 'Connect this site to LLM Pulse to track your visibility in ChatGPT, Perplexity, Gemini, Google AI Overviews and more, and act on it without leaving WordPress.', 'llm-pulse' ) . '</p>';
		if ( Settings::key_unreadable() ) {
			Errors::render( new ApiError( 'ERR_KEY_UNREADABLE' ) );
		}
		if ( Capabilities::can_manage() ) {
			echo '<p><a class="button button-primary button-hero" href="' . esc_url( View::page_url( 'setup' ) ) . '">' . esc_html__( 'Connect LLM Pulse', 'llm-pulse' ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'Ask an administrator to connect LLM Pulse.', 'llm-pulse' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Runs a section, catching its own errors.
	 *
	 * @param string   $title    Card title ('' for none).
	 * @param callable $callback Renders the body.
	 * @param array    $opts     card options + actions (trusted HTML).
	 */
	protected function section( $title, callable $callback, array $opts = array() ) {
		View::card_start( $title, isset( $opts['actions'] ) ? $opts['actions'] : '', $opts );
		try {
			call_user_func( $callback );
		} catch ( ApiError $e ) {
			Errors::render( $e, true );
		}
		View::card_end();
	}

	/**
	 * Current URL of this page with its tab, filters and extra args.
	 *
	 * @param array $args         Args to add.
	 * @param bool  $keep_filters Keep the filter args.
	 * @return string
	 */
	public function base_url( array $args = array(), $keep_filters = true ) {
		$base = array( 'page' => $this->page_slug() );
		if ( $this->tabs() ) {
			$base['tab'] = $this->current_tab();
		}
		if ( $keep_filters ) {
			foreach ( array( 'range', 'from', 'to', 'model', 'country', 'language', 'tag', 'brand_kind' ) as $name ) {
				if ( isset( $_GET[ $name ] ) && '' !== $_GET[ $name ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view state.
					$base[ $name ] = sanitize_text_field( wp_unslash( $_GET[ $name ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view state.
				}
			}
		}
		return add_query_arg( array_merge( $base, $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Current URL including every query arg.
	 *
	 * @return string
	 */
	protected function current_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw.
		return $uri ? $uri : $this->base_url();
	}

	/**
	 * Parsed, validated filters.
	 *
	 * @return array
	 */
	public function filters() {
		if ( null !== $this->filters ) {
			return $this->filters;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view filters.
		$get   = static function ( $name ) {
			return isset( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
		};
		// phpcs:enable
		$range = (int) $get( 'range' );
		if ( ! in_array( $range, array( 7, 14, 30, 90, 180, 365 ), true ) ) {
			$range = (int) Settings::get( 'default_range', 30 );
		}
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $get( 'from' ) ) ? $get( 'from' ) : '';
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $get( 'to' ) ) ? $get( 'to' ) : '';
		if ( $from && $to && $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		$model = $get( 'model' );
		if ( $model && ! in_array( $model, I18n::models(), true ) ) {
			$model = '';
		}
		$country    = preg_match( '/^[A-Z]{2}$/', strtoupper( $get( 'country' ) ) ) ? strtoupper( $get( 'country' ) ) : '';
		$language   = preg_match( '/^[a-z]{2,3}$/', strtolower( $get( 'language' ) ) ) ? strtolower( $get( 'language' ) ) : '';
		$tag        = ctype_digit( $get( 'tag' ) ) ? (int) $get( 'tag' ) : 0;
		$brand_kind = isset( $_GET['brand_kind'] ) ? $get( 'brand_kind' ) : (string) Settings::get( 'default_brand_kind', 'non_brand' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view state.
		if ( ! array_key_exists( $brand_kind, I18n::brand_kinds() ) ) {
			$brand_kind = '';
		}
		$this->filters = compact( 'range', 'from', 'to', 'model', 'country', 'language', 'tag', 'brand_kind' );
		return $this->filters;
	}

	/**
	 * Filters as API query params.
	 *
	 * @param array $extra   Extra params.
	 * @param array $exclude Filter names to leave out (e.g. brand_kind).
	 * @return array
	 */
	protected function query( array $extra = array(), array $exclude = array() ) {
		$f = $this->filters();
		$q = array();
		if ( $f['from'] ) {
			$q['from'] = $f['from'];
			$q['to']   = $f['to'] ? $f['to'] : gmdate( 'Y-m-d' );
		} else {
			$q['range'] = $f['range'];
		}
		$map = array(
			'model'      => 'model',
			'country'    => 'country_code',
			'language'   => 'language_code',
			'tag'        => 'collection_id',
			'brand_kind' => 'brand_kind',
		);
		foreach ( $map as $filter => $param ) {
			if ( in_array( $filter, $exclude, true ) || ! in_array( $filter, $this->filter_names(), true ) ) {
				continue;
			}
			if ( ! empty( $f[ $filter ] ) ) {
				$q[ $param ] = $f[ $filter ];
			}
		}
		return array_merge( $q, $extra );
	}

	/**
	 * The same filters with an explicit from/to window (endpoints that take no range).
	 *
	 * @param array $extra   Extra.
	 * @param array $exclude Excluded filters.
	 * @return array
	 */
	protected function query_window( array $extra = array(), array $exclude = array() ) {
		$q = $this->query( $extra, $exclude );
		if ( isset( $q['range'] ) ) {
			$q['from'] = gmdate( 'Y-m-d', time() - ( (int) $q['range'] - 1 ) * DAY_IN_SECONDS );
			$q['to']   = gmdate( 'Y-m-d' );
			unset( $q['range'] );
		}
		return $q;
	}

	/**
	 * The window right before the selected one, for deltas.
	 *
	 * @param array $extra Extra.
	 * @return array
	 */
	protected function previous_query( array $extra = array() ) {
		$q = $this->query( $extra );
		if ( isset( $q['range'] ) ) {
			$days = (int) $q['range'];
			unset( $q['range'] );
			$q['from'] = gmdate( 'Y-m-d', time() - ( 2 * $days - 1 ) * DAY_IN_SECONDS );
			$q['to']   = gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
		} else {
			$from      = strtotime( $q['from'] );
			$to        = strtotime( $q['to'] );
			$span      = max( 1, (int) round( ( $to - $from ) / DAY_IN_SECONDS ) + 1 );
			$q['to']   = gmdate( 'Y-m-d', $from - DAY_IN_SECONDS );
			$q['from'] = gmdate( 'Y-m-d', $from - $span * DAY_IN_SECONDS );
		}
		return $q;
	}

	/**
	 * Days in the selected window.
	 *
	 * @return int
	 */
	protected function window_days() {
		$f = $this->filters();
		if ( $f['from'] ) {
			$to = $f['to'] ? strtotime( $f['to'] ) : time();
			return max( 1, (int) round( ( $to - strtotime( $f['from'] ) ) / DAY_IN_SECONDS ) + 1 );
		}
		return (int) $f['range'];
	}

	/**
	 * Annotations in the selected window, as chart markers.
	 *
	 * @return array
	 */
	protected function chart_annotations() {
		$q    = $this->query_window();
		$data = Api::try_get(
			'/annotations',
			array(
				'from'     => $q['from'],
				'to'       => $q['to'],
				'per_page' => 100,
			)
		);
		$out  = array();
		foreach ( self::rows( $data ) as $a ) {
			$out[] = array(
				'date'  => isset( $a['annotation_date'] ) ? $a['annotation_date'] : '',
				'title' => isset( $a['title'] ) ? $a['title'] : '',
				'color' => ! empty( $a['color'] ) ? $a['color'] : '#6366f1',
			);
		}
		return $out;
	}

	/**
	 * Ids of the first tracked competitors, for the charts that draw the brand
	 * against them: /metrics/timeseries and /metrics/summary return only the
	 * actors named in their competitors param.
	 *
	 * @param int $max How many.
	 * @return int[]
	 */
	protected function chart_competitor_ids( $max = 4 ) {
		$ids = array();
		foreach ( self::rows( Api::try_get( '/dimensions/competitors' ), 'competitors' ) as $c ) {
			if ( count( $ids ) < $max ) {
				$ids[] = (int) $c['id'];
			}
		}
		return $ids;
	}

	/**
	 * Requested page number.
	 *
	 * @return int
	 */
	protected function paged() {
		return isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view state.
	}

	/**
	 * A sanitized GET value.
	 *
	 * @param string $name     Name.
	 * @param string $fallback Default.
	 * @return string
	 */
	protected function arg( $name, $fallback = '' ) {
		return isset( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : $fallback; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view state.
	}

	/**
	 * Sort state validated against a whitelist.
	 *
	 * @param array  $allowed  Allowed keys.
	 * @param string $default  Default key.
	 * @return array { key, dir }
	 */
	protected function sort( array $allowed, $default ) {
		$key = $this->arg( 'orderby', $default );
		$dir = 'asc' === $this->arg( 'order' ) ? 'asc' : 'desc';
		return array(
			'key' => in_array( $key, $allowed, true ) ? $key : $default,
			'dir' => $dir,
		);
	}

	/**
	 * The filter bar (GET form).
	 */
	protected function filter_bar() {
		$f     = $this->filters();
		$names = $this->filter_names();
		echo '<form method="get" class="llmpulse-filters" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $this->page_slug() ) . '" />';
		if ( $this->tabs() ) {
			echo '<input type="hidden" name="tab" value="' . esc_attr( $this->current_tab() ) . '" />';
		}
		// The view being filtered (one prompt's answers, a Search Console property, a provider,
		// a URL list, a search...) survives a filter change; only the page number starts over.
		foreach ( self::VIEW_STATE as $key ) {
			$value = $this->arg( $key );
			if ( '' !== $value ) {
				echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '" />';
			}
		}
		if ( in_array( 'range', $names, true ) ) {
			$ranges = array(
				7   => __( 'Last 7 days', 'llm-pulse' ),
				14  => __( 'Last 14 days', 'llm-pulse' ),
				30  => __( 'Last 30 days', 'llm-pulse' ),
				90  => __( 'Last 90 days', 'llm-pulse' ),
				180 => __( 'Last 6 months', 'llm-pulse' ),
				365 => __( 'Last 12 months', 'llm-pulse' ),
			);
			echo '<label><span class="screen-reader-text">' . esc_html__( 'Date range', 'llm-pulse' ) . '</span>';
			View::render_select( 'range', $ranges, (string) $f['range'], array( 'data-filter' => 'range' ) );
			echo '</label>';
			echo '<details class="llmpulse-custom-range"' . ( $f['from'] ? ' open' : '' ) . '><summary>' . esc_html__( 'Custom dates', 'llm-pulse' ) . '</summary>';
			echo '<input type="date" name="from" value="' . esc_attr( $f['from'] ) . '" aria-label="' . esc_attr__( 'From', 'llm-pulse' ) . '" /> – <input type="date" name="to" value="' . esc_attr( $f['to'] ) . '" aria-label="' . esc_attr__( 'To', 'llm-pulse' ) . '" /></details>';
		}
		if ( in_array( 'model', $names, true ) ) {
			$models = array( '' => __( 'All AI models', 'llm-pulse' ) );
			$data   = Api::try_get( '/dimensions/models' );
			foreach ( ( is_array( $data ) && isset( $data['models'] ) ? $data['models'] : array() ) as $m ) {
				$models[ $m ] = I18n::model( $m );
			}
			echo '<label><span class="screen-reader-text">' . esc_html__( 'AI model', 'llm-pulse' ) . '</span>';
			View::render_select( 'model', $models, $f['model'], array( 'data-filter' => 'model' ) );
			echo '</label>';
		}
		if ( in_array( 'country', $names, true ) || in_array( 'language', $names, true ) ) {
			$locales = Api::try_get( '/dimensions/locales' );
			if ( in_array( 'country', $names, true ) ) {
				$countries = array( '' => __( 'All countries', 'llm-pulse' ) );
				foreach ( ( is_array( $locales ) && isset( $locales['countries'] ) ? $locales['countries'] : array() ) as $c ) {
					$countries[ $c ] = I18n::country( $c );
				}
				if ( count( $countries ) > 2 || $f['country'] ) {
					echo '<label><span class="screen-reader-text">' . esc_html__( 'Country', 'llm-pulse' ) . '</span>';
					View::render_select( 'country', $countries, $f['country'], array( 'data-filter' => 'country' ) );
					echo '</label>';
				}
			}
			if ( in_array( 'language', $names, true ) ) {
				$languages = array( '' => __( 'All languages', 'llm-pulse' ) );
				foreach ( ( is_array( $locales ) && isset( $locales['languages'] ) ? $locales['languages'] : array() ) as $l ) {
					$languages[ $l ] = I18n::language( $l );
				}
				if ( count( $languages ) > 2 || $f['language'] ) {
					echo '<label><span class="screen-reader-text">' . esc_html__( 'Language', 'llm-pulse' ) . '</span>';
					View::render_select( 'language', $languages, $f['language'], array( 'data-filter' => 'language' ) );
					echo '</label>';
				}
			}
		}
		if ( in_array( 'tag', $names, true ) ) {
			$tags = array( '' => __( 'All tags', 'llm-pulse' ) );
			$data = Api::try_get( '/dimensions/collections' );
			foreach ( self::rows( $data, 'collections' ) as $t ) {
				$tags[ $t['id'] ] = $t['name'];
			}
			if ( count( $tags ) > 1 ) {
				echo '<label><span class="screen-reader-text">' . esc_html__( 'Tag', 'llm-pulse' ) . '</span>';
				View::render_select( 'tag', $tags, (string) $f['tag'], array( 'data-filter' => 'tag' ) );
				echo '</label>';
			}
		}
		if ( in_array( 'brand_kind', $names, true ) ) {
			echo '<label><span class="screen-reader-text">' . esc_html__( 'Prompt focus', 'llm-pulse' ) . '</span>';
			View::render_select( 'brand_kind', I18n::brand_kinds(), $f['brand_kind'], array( 'data-filter' => 'brand_kind' ) );
			echo '</label>';
		}
		echo '<button type="submit" class="button">' . esc_html__( 'Apply', 'llm-pulse' ) . '</button>';
		echo '</form>';
	}

	/**
	 * Rows of a listing response, whatever key it uses.
	 *
	 * @param array|null $data Response.
	 * @param string     $key  Preferred key.
	 * @return array
	 */
	public static function rows( $data, $key = 'data' ) {
		if ( ! is_array( $data ) ) {
			return array();
		}
		foreach ( array( $key, 'data', 'items', 'results' ) as $k ) {
			if ( isset( $data[ $k ] ) && is_array( $data[ $k ] ) ) {
				return $data[ $k ];
			}
		}
		return array();
	}
}
