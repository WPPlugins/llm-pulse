<?php
/**
 * Traffic from AI: crawlers (this site's own log and LLM Pulse Agent
 * Analytics), visits referred by AI assistants (own beacon, LLM Pulse AI
 * Traffic, WooCommerce revenue) and live web analytics queries.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Actions;
use LLMPulse\Admin\Notices;
use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Integrations\WooCommerce;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Errors;
use LLMPulse\Support\Format;
use LLMPulse\Support\Metrics;
use LLMPulse\Support\Settings;
use LLMPulse\Tracking\BotTracker;
use LLMPulse\Tracking\Bots;
use LLMPulse\Tracking\Drain;
use LLMPulse\Tracking\ReferralTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Traffic page.
 */
final class Traffic extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'traffic';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'AI Traffic', 'llm-pulse' );
	}

	/**
	 * The crawler and referral logs are this site's own data: they work
	 * without an LLM Pulse account. The LLM Pulse sections join them once
	 * the site is connected.
	 *
	 * @return bool
	 */
	public function needs_connection() {
		return false;
	}

	/** @inheritDoc */
	public function tabs() {
		$tabs = array(
			'crawlers'  => __( 'AI crawlers', 'llm-pulse' ),
			'referrals' => __( 'Visits from AI assistants', 'llm-pulse' ),
		);
		if ( Settings::is_connected() ) {
			$tabs['analytics'] = __( 'Web analytics', 'llm-pulse' );
		}
		return $tabs;
	}

	/** @inheritDoc */
	public function filter_names() {
		return 'analytics' === $this->current_tab() ? array() : array( 'range' );
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( 'crawlers' === $this->current_tab() ? '/app/agent_analytics' : '/app/ai_traffic' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		return array(
			'wa_query'    => array( Capabilities::VIEW, array( __CLASS__, 'query_analytics' ), array( 'query' => 'plain' ) ),
			'drain_flush' => array( Capabilities::MANAGE, array( __CLASS__, 'drain_flush' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		switch ( $this->current_tab() ) {
			case 'referrals':
				$this->referrals();
				break;
			case 'analytics':
				$this->analytics();
				break;
			default:
				$this->crawlers();
		}
	}

	/**
	 * Days × series chart from local rows.
	 *
	 * @param array  $rows   Rows with day, key, count.
	 * @param string $key    Series key column.
	 * @param string $count  Count column.
	 * @param int    $days   Window.
	 * @param callable $label Series label.
	 */
	private function stacked_days( array $rows, $key, $count, $days, $label ) {
		$labels = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$labels[] = gmdate( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
		}
		$series = array();
		foreach ( $rows as $r ) {
			$series[ $r[ $key ] ][ $r['day'] ] = (int) $r[ $count ];
		}
		$datasets = array();
		$i        = 1;
		foreach ( $series as $name => $by_day ) {
			$datasets[] = array(
				'label'           => call_user_func( $label, $name ),
				'data'            => array_map(
					static function ( $d ) use ( $by_day ) {
						return isset( $by_day[ $d ] ) ? $by_day[ $d ] : 0;
					},
					$labels
				),
				'backgroundColor' => Metrics::color( $i++ ),
			);
		}
		if ( ! $datasets ) {
			View::empty_state( __( 'Nothing recorded in this period yet.', 'llm-pulse' ) );
			return;
		}
		View::chart( 'bar', $labels, $datasets, array( 'stacked' => true, 'height' => 260 ) );
	}

	/**
	 * Crawlers tab.
	 */
	private function crawlers() {
		$this->tracking_off_hint( 'bot_tracking', __( 'Logging of AI crawler visits is off.', 'llm-pulse' ) );
		$days  = min( 365, $this->window_days() );
		$stats = BotTracker::stats( $days );
		echo '<div class="llmpulse-kpis">';
		View::kpi( __( 'AI crawler requests', 'llm-pulse' ), Format::number( $stats['total'] ), array(), __( 'Requests from AI crawlers that reached WordPress (page caches can hide some).', 'llm-pulse' ) );
		View::kpi( __( 'Different crawlers', 'llm-pulse' ), Format::number( count( $stats['by_bot'] ) ) );
		View::kpi( __( 'Requests with errors', 'llm-pulse' ), Format::number( $stats['errors'] ), array(), __( 'Crawler requests answered with a 4xx or 5xx status.', 'llm-pulse' ) );
		echo '</div>';
		$this->section(
			__( 'AI crawlers on this site (logged by WordPress)', 'llm-pulse' ),
			function () use ( $stats, $days ) {
				$this->stacked_days( $stats['by_day'], 'company', 'hits', $days, array( Bots::class, 'company_name' ) );
			}
		);
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'By crawler', 'llm-pulse' ),
			static function () use ( $stats ) {
				$bots = Bots::crawlers();
				View::table(
					array(
						'bot'  => array(
							'label'  => __( 'Crawler', 'llm-pulse' ),
							'render' => static function ( $r ) use ( $bots ) {
								return '<strong>' . esc_html( isset( $bots[ $r['bot'] ] ) ? $bots[ $r['bot'] ][0] : $r['bot'] ) . '</strong> <small>' . esc_html( Bots::company_name( $r['company'] ) . ' · ' . Bots::category_label( $r['category'] ) ) . '</small>';
							},
						),
						'hits' => array(
							'label'   => __( 'Requests', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( $r['hits'] ) );
							},
						),
						'last' => array(
							'label'  => __( 'Last seen', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::ago( strtotime( $r['last_seen'] . ' UTC' ) ) );
							},
						),
					),
					$stats['by_bot'],
					array( 'empty' => __( 'No AI crawler has visited yet.', 'llm-pulse' ) )
				);
			}
		);
		$this->section(
			__( 'Most crawled pages', 'llm-pulse' ),
			static function () use ( $stats ) {
				View::table(
					array(
						'path' => array(
							'label'  => __( 'Page', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$name = $r['post_id'] ? get_the_title( (int) $r['post_id'] ) : $r['path'];
								$warn = (int) $r['status'] >= 400 ? ' ' . View::badge( (string) $r['status'], 'bad' ) : '';
								return esc_html( Format::excerpt( $name, 70 ) ) . $warn;
							},
						),
						'hits' => array(
							'label'   => __( 'Requests', 'llm-pulse' ),
							'numeric' => true,
						),
						'bots' => array(
							'label'   => __( 'Crawlers', 'llm-pulse' ),
							'numeric' => true,
						),
					),
					$stats['top_paths']
				);
			}
		);
		echo '</div>';
		if ( ! Settings::is_connected() ) {
			return;
		}
		$this->section(
			__( 'Agent Analytics in LLM Pulse', 'llm-pulse' ),
			function () {
				try {
					$data = Api::get( '/metrics/agent_traffic', $this->query( array( 'group_by' => 'company', 'granularity' => 'day' ) ) );
				} catch ( ApiError $e ) {
					Errors::render( $e, true );
					$this->drain_hint();
					return;
				}
				$labels = array();
				foreach ( isset( $data['timeseries'] ) ? $data['timeseries'] : array() as $by_day ) {
					$labels = array_merge( $labels, array_keys( (array) $by_day ) );
				}
				$labels = array_values( array_unique( $labels ) );
				sort( $labels );
				$datasets = array();
				$i        = 1;
				foreach ( isset( $data['timeseries'] ) ? $data['timeseries'] : array() as $key => $by_day ) {
					$datasets[] = array(
						'label'           => Bots::company_name( $key ),
						'data'            => array_map(
							static function ( $d ) use ( $by_day ) {
								return isset( $by_day[ $d ] ) ? $by_day[ $d ] : 0;
							},
							$labels
						),
						'backgroundColor' => Metrics::color( $i++ ),
					);
				}
				if ( $datasets ) {
					View::chart( 'bar', $labels, $datasets, array( 'stacked' => true, 'height' => 240 ) );
				}
				$this->drain_hint();
			}
		);
	}

	/**
	 * Says when a log is switched off and links to the setting.
	 *
	 * @param string $setting Setting key.
	 * @param string $message Message.
	 */
	private function tracking_off_hint( $setting, $message ) {
		if ( Settings::get( $setting, 'referral_tracking' !== $setting ) ) {
			return;
		}
		echo '<div class="llmpulse-error llmpulse-error--warning"><p>' . esc_html( $message ) . ' ';
		if ( Capabilities::can_manage() ) {
			echo '<a href="' . esc_url( View::page_url( 'settings', array( 'tab' => 'tracking' ) ) ) . '">' . esc_html__( 'Turn it on in Tracking settings', 'llm-pulse' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * Explains forwarding to a log drain.
	 */
	private function drain_hint() {
		$last = Drain::last();
		if ( Drain::enabled() ) {
			/* translators: 1: time ago, 2: HTTP status, 3: count. */
			echo '<p class="description">' . esc_html( ! empty( $last['time'] ) ? sprintf( _n( 'Forwarding crawler hits to LLM Pulse. Last delivery %1$s: HTTP %2$s, %3$s hit.', 'Forwarding crawler hits to LLM Pulse. Last delivery %1$s: HTTP %2$s, %3$s hits.', isset( $last['count'] ) ? (int) $last['count'] : 0, 'llm-pulse' ), Format::ago( $last['time'] ), $last['status'], number_format_i18n( isset( $last['count'] ) ? (int) $last['count'] : 0 ) ) : __( 'Forwarding crawler hits to LLM Pulse every 5 minutes.', 'llm-pulse' ) ) . '</p>';
			if ( Capabilities::can_manage() ) {
				View::render_action_form( 'drain_flush', array(), __( 'Send pending hits now', 'llm-pulse' ) );
			}
		} else {
			echo '<p class="description">' . esc_html__( 'Send this site\'s crawler log to LLM Pulse Agent Analytics: create a log drain in LLM Pulse and paste its ingest URL in Settings > Tracking.', 'llm-pulse' ) . ' <a href="' . esc_url( View::page_url( 'settings', array( 'tab' => 'tracking' ) ) ) . '">' . esc_html__( 'Tracking settings', 'llm-pulse' ) . '</a></p>';
		}
	}

	/**
	 * Referrals tab.
	 */
	private function referrals() {
		$this->tracking_off_hint( 'referral_tracking', __( 'Counting of visits from AI assistants is off.', 'llm-pulse' ) );
		$days  = min( 365, $this->window_days() );
		$stats = ReferralTracker::stats( $days );
		$woo   = WooCommerce::active() ? WooCommerce::ai_revenue( $days ) : null;
		echo '<div class="llmpulse-kpis">';
		View::kpi( __( 'Visits from AI assistants', 'llm-pulse' ), Format::number( $stats['total'] ) );
		View::kpi( __( 'AI assistants sending visits', 'llm-pulse' ), Format::number( count( $stats['by_source'] ) ) );
		if ( $woo ) {
			View::kpi( __( 'Orders from AI', 'llm-pulse' ), Format::number( $woo['orders'] ) );
			View::kpi( __( 'Revenue from AI', 'llm-pulse' ), Format::number( $woo['revenue'], 2 ) . ' ' . $woo['currency'] );
		}
		echo '</div>';
		$this->section(
			__( 'Visits from AI assistants (logged by WordPress)', 'llm-pulse' ),
			function () use ( $stats, $days ) {
				$this->stacked_days( $stats['by_day'], 'source', 'visits', $days, array( Bots::class, 'source_name' ) );
			}
		);
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'By assistant', 'llm-pulse' ),
			static function () use ( $stats, $woo ) {
				$rows = array();
				foreach ( $stats['by_source'] as $r ) {
					$r['orders']  = isset( $woo['by_source'][ $r['source'] ] ) ? $woo['by_source'][ $r['source'] ]['orders'] : 0;
					$r['revenue'] = isset( $woo['by_source'][ $r['source'] ] ) ? $woo['by_source'][ $r['source'] ]['revenue'] : 0;
					$rows[]       = $r;
				}
				$cols = array(
					'source' => array(
						'label'  => __( 'AI assistant', 'llm-pulse' ),
						'render' => static function ( $r ) {
							return esc_html( Bots::source_name( $r['source'] ) );
						},
					),
					'visits' => array(
						'label'   => __( 'Visits', 'llm-pulse' ),
						'numeric' => true,
					),
				);
				if ( $woo ) {
					$cols['orders']  = array(
						'label'   => __( 'Orders', 'llm-pulse' ),
						'numeric' => true,
					);
					$cols['revenue'] = array(
						'label'   => __( 'Revenue', 'llm-pulse' ),
						'numeric' => true,
						'render'  => static function ( $r ) {
							return esc_html( Format::number( $r['revenue'], 2 ) );
						},
					);
				}
				View::table( $cols, $rows, array( 'empty' => __( 'No visits from AI assistants recorded yet.', 'llm-pulse' ) ) );
			}
		);
		$this->section(
			__( 'Landing pages', 'llm-pulse' ),
			static function () use ( $stats ) {
				View::table(
					array(
						'landing' => array(
							'label'  => __( 'Page', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( $r['post_id'] ? get_the_title( (int) $r['post_id'] ) : Format::excerpt( $r['landing'], 70 ) );
							},
						),
						'visits'  => array(
							'label'   => __( 'Visits', 'llm-pulse' ),
							'numeric' => true,
						),
					),
					$stats['landing']
				);
			}
		);
		echo '</div>';
		if ( ! Settings::is_connected() ) {
			return;
		}
		$this->section(
			__( 'AI Traffic in LLM Pulse (from your analytics)', 'llm-pulse' ),
			function () {
				$data = Api::get( '/metrics/ai_traffic', $this->query( array( 'granularity' => 'day' ) ) );
				$t    = isset( $data['totals'] ) ? $data['totals'] : array();
				echo '<div class="llmpulse-kpis">';
				View::kpi( __( 'Users', 'llm-pulse' ), Format::number( isset( $t['users'] ) ? $t['users'] : null ) );
				View::kpi( __( 'Sessions', 'llm-pulse' ), Format::number( isset( $t['sessions'] ) ? $t['sessions'] : null ) );
				View::kpi( __( 'Conversions', 'llm-pulse' ), Format::number( isset( $t['conversions'] ) ? $t['conversions'] : null ) );
				View::kpi( __( 'Conversion rate', 'llm-pulse' ), Format::percent( isset( $t['conversion_rate'] ) ? $t['conversion_rate'] : null ) );
				echo '</div>';
				View::table(
					array(
						'name'        => array( 'label' => __( 'AI assistant', 'llm-pulse' ) ),
						'users'       => array( 'label' => __( 'Users', 'llm-pulse' ), 'numeric' => true ),
						'sessions'    => array( 'label' => __( 'Sessions', 'llm-pulse' ), 'numeric' => true ),
						'conversions' => array( 'label' => __( 'Conversions', 'llm-pulse' ), 'numeric' => true ),
					),
					isset( $data['by_source'] ) ? $data['by_source'] : array()
				);
				/* translators: %s: provider. */
				echo '<p class="description">' . esc_html( sprintf( __( 'Source: %s.', 'llm-pulse' ), isset( $data['provider'] ) ? $data['provider'] : '' ) ) . '</p>';
			}
		);
		$this->section(
			__( 'Store orders from AI (connected Shopify stores)', 'llm-pulse' ),
			function () {
				$q    = $this->query_window();
				$data = Api::get( '/ai_orders', array( 'platform' => 'shopify', 'from' => $q['from'], 'to' => $q['to'] ) );
				$rows = isset( $data['by_source'] ) ? $data['by_source'] : array();
				if ( ! $rows ) {
					View::empty_state( __( 'No store orders from AI were reported to LLM Pulse for this project.', 'llm-pulse' ) );
					return;
				}
				/* translators: 1: orders, 2: revenue, 3: currency. */
				echo '<p>' . esc_html( sprintf( _n( '%1$s order, %2$s %3$s in revenue.', '%1$s orders, %2$s %3$s in revenue.', isset( $data['totals']['orders'] ) ? (int) $data['totals']['orders'] : 0, 'llm-pulse' ), number_format_i18n( isset( $data['totals']['orders'] ) ? (int) $data['totals']['orders'] : 0 ), Format::number( isset( $data['totals']['revenue'] ) ? $data['totals']['revenue'] : 0, 2 ), isset( $data['currency'] ) ? $data['currency'] : '' ) ) . '</p>';
				View::table(
					array(
						'name'    => array( 'label' => __( 'AI assistant', 'llm-pulse' ) ),
						'orders'  => array( 'label' => __( 'Orders', 'llm-pulse' ), 'numeric' => true ),
						'revenue' => array(
							'label'   => __( 'Revenue', 'llm-pulse' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( Format::number( $r['revenue'], 2 ) );
							},
						),
					),
					$rows
				);
			}
		);
	}

	/**
	 * Live web analytics.
	 */
	private function analytics() {
		$this->section(
			__( 'Your connected web analytics', 'llm-pulse' ),
			function () {
				$schema = Api::get( '/web_analytics/schema' );
				/* translators: 1: provider, 2: property. */
				echo '<p>' . esc_html( sprintf( __( 'Provider: %1$s · %2$s', 'llm-pulse' ), isset( $schema['provider'] ) ? $schema['provider'] : '', isset( $schema['property'] ) ? $schema['property'] : '' ) ) . '</p>';
				if ( ! empty( $schema['query_language'] ) ) {
					echo '<p class="description">' . esc_html( $schema['query_language'] ) . ' ';
					View::render_external( isset( $schema['docs_url'] ) ? $schema['docs_url'] : '', __( 'Reference', 'llm-pulse' ) );
					echo '</p>';
				}
				$last    = get_transient( 'llmpulse_wa_' . get_current_user_id() );
				$example = is_array( $last ) && ! empty( $last['query'] ) ? $last['query'] : ( isset( $schema['example'] ) ? wp_json_encode( $schema['example'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) : '{}' );
				View::form_start( 'wa_query', array( 'id' => 'llmpulse-wa-query' ) );
				View::field( __( 'Query (provider format)', 'llm-pulse' ), '<textarea name="query" rows="10" class="llmpulse-code">' . esc_textarea( $example ) . '</textarea>' );
				View::form_end( __( 'Run query', 'llm-pulse' ) );
				if ( is_array( $last ) && isset( $last['result'] ) ) {
					$res  = $last['result'];
					$cols = array();
					foreach ( isset( $res['columns'] ) ? $res['columns'] : array() as $i => $col ) {
						$cols[ 'c' . $i ] = array(
							'label'   => $col['name'],
							'numeric' => 'metric' === $col['kind'],
							'render'  => static function ( $row ) use ( $i ) {
								return esc_html( isset( $row[ $i ] ) ? (string) $row[ $i ] : '' );
							},
						);
					}
					/* translators: %s: rows. */
					echo '<h3>' . esc_html( sprintf( _n( '%s row', '%s rows', isset( $res['row_count'] ) ? (int) $res['row_count'] : 0, 'llm-pulse' ), number_format_i18n( isset( $res['row_count'] ) ? (int) $res['row_count'] : 0 ) ) );
					if ( ! empty( $res['cached'] ) ) {
						echo ' ';
						View::render_badge( __( 'cached', 'llm-pulse' ) );
					}
					echo '</h3>';
					View::table( $cols, isset( $res['rows'] ) ? $res['rows'] : array() );
				} elseif ( is_array( $last ) && isset( $last['error'] ) ) {
					echo '<div class="llmpulse-error llmpulse-error--warning"><p>' . esc_html( $last['error'] ) . '</p></div>';
				}
			}
		);
	}

	/**
	 * Runs a live analytics query and keeps the result for the next page view.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function query_analytics( array $post ) {
		$raw   = isset( $post['query'] ) ? (string) $post['query'] : '';
		$query = json_decode( $raw, true );
		$state = array( 'query' => $raw );
		try {
			$state['result'] = Api::post_read(
				'/web_analytics/query',
				array(
					'project_id' => Api::pid(),
					'query'      => is_array( $query ) ? $query : $raw,
				)
			);
		} catch ( ApiError $e ) {
			$state['error'] = 'ERR_WEB_ANALYTICS_INVALID_QUERY' === $e->error_code && $e->getMessage() ? wp_strip_all_tags( $e->getMessage() ) : \LLMPulse\Support\Errors::describe( $e )['message'];
		}
		set_transient( 'llmpulse_wa_' . get_current_user_id(), $state, 10 * MINUTE_IN_SECONDS );
		return View::page_url( 'traffic', array( 'tab' => 'analytics' ) );
	}

	/**
	 * Forwards pending crawler hits now.
	 *
	 * @return null
	 */
	public static function drain_flush() {
		$r = Drain::flush();
		/* translators: 1: hits, 2: status. */
		Notices::flash( $r['status'] >= 200 && $r['status'] < 300 ? 'success' : 'warning', sprintf( _n( 'Sent %1$s crawler hit (HTTP %2$s).', 'Sent %1$s crawler hits (HTTP %2$s).', (int) $r['sent'], 'llm-pulse' ), number_format_i18n( $r['sent'] ), $r['status'] ) );
		return null;
	}
}
