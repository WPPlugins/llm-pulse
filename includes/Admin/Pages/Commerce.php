<?php
/**
 * Commerce: products in AI shopping results, ads in AI answers, local
 * businesses, WooCommerce product optimization and catalog prompt
 * suggestions.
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
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Commerce page.
 */
final class Commerce extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'commerce';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'AI Commerce', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function tabs() {
		$tabs = array(
			'shopping' => __( 'Shopping results', 'llm-pulse' ),
			'ads'      => __( 'Ads in AI answers', 'llm-pulse' ),
			'local'    => __( 'Local businesses', 'llm-pulse' ),
		);
		if ( WooCommerce::active() ) {
			$tabs['optimize'] = __( 'Optimize products', 'llm-pulse' );
		}
		$tabs['catalog'] = __( 'Catalog prompts', 'llm-pulse' );
		return $tabs;
	}

	/** @inheritDoc */
	public function filter_names() {
		return in_array( $this->current_tab(), array( 'shopping', 'ads', 'local' ), true ) ? array( 'range', 'model', 'country', 'language', 'tag' ) : array();
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/shopping' );
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		return array(
			'catalog_decide' => array( Capabilities::MANAGE, array( __CLASS__, 'catalog_decide' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		switch ( $this->current_tab() ) {
			case 'ads':
				$this->ads();
				break;
			case 'local':
				$this->local();
				break;
			case 'optimize':
				$this->optimize();
				break;
			case 'catalog':
				$this->catalog();
				break;
			default:
				$this->shopping();
		}
	}

	/**
	 * Shopping products and merchants.
	 */
	private function shopping() {
		$view  = 'merchants' === $this->arg( 'view' ) ? 'merchants' : 'products';
		$owned = 'true' === $this->arg( 'owned' ) ? 'true' : '';
		$q     = $this->query(
			array_filter(
				array(
					'view'      => $view,
					'per_page'  => 25,
					'page'      => $this->paged(),
					'order'     => 'appearances',
					'direction' => 'desc',
					'owned'     => $owned,
				)
			)
		);
		$data = Api::get( '/dimensions/shopping', $q );
		$t    = isset( $data['totals'] ) ? $data['totals'] : array();
		echo '<div class="llmpulse-kpis">';
		foreach ( $t as $k => $v ) {
			if ( is_numeric( $v ) ) {
				View::kpi( ucfirst( str_replace( '_', ' ', (string) $k ) ), Format::number( $v, is_float( $v ) ? 1 : 0 ) );
			}
		}
		echo '</div>';
		$this->section(
			'',
			function () use ( $data, $view, $owned ) {
				echo '<p><a href="' . esc_url( $this->base_url( array( 'view' => 'products' ) ) ) . '">' . esc_html__( 'Products', 'llm-pulse' ) . '</a> | <a href="' . esc_url( $this->base_url( array( 'view' => 'merchants' ) ) ) . '">' . esc_html__( 'Merchants', 'llm-pulse' ) . '</a> · <a href="' . esc_url( $this->base_url( array( 'view' => $view, 'owned' => 'true' ) ) ) . '">' . esc_html__( 'Yours only', 'llm-pulse' ) . '</a> | <a href="' . esc_url( $this->base_url( array( 'view' => $view ) ) ) . '">' . esc_html__( 'All', 'llm-pulse' ) . '</a></p>';
				$merchants = 'merchants' === $view;
				$columns   = array(
					'title' => array(
						'label'  => $merchants ? __( 'Merchant', 'llm-pulse' ) : __( 'Product', 'llm-pulse' ),
						'render' => static function ( $r ) use ( $merchants ) {
							if ( $merchants ) {
								return '<strong>' . esc_html( (string) $r['merchant'] ) . '</strong>';
							}
							$local = ! empty( $r['url'] ) ? Url::to_post_id( $r['url'] ) : 0;
							$link  = $local ? ' · <a href="' . esc_url( View::page_url( 'commerce', array( 'tab' => 'optimize', 'product' => $local ) ) ) . '">' . esc_html__( 'Optimize', 'llm-pulse' ) . '</a>' : '';
							return '<strong>' . esc_html( (string) $r['title'] ) . '</strong>' . ( ! empty( $r['is_client'] ) ? ' ' . View::badge( __( 'Yours', 'llm-pulse' ), 'brand' ) : '' ) . $link . ( ! empty( $r['domain'] ) ? '<br><small>' . esc_html( $r['domain'] ) . '</small>' : '' );
						},
					),
					'apps'  => array(
						'label'   => __( 'Appearances', 'llm-pulse' ),
						'numeric' => true,
						'render'  => static function ( $r ) {
							return esc_html( Format::number( $r['appearances'] ) );
						},
					),
					'price' => array(
						'label'   => __( 'Price', 'llm-pulse' ),
						'numeric' => true,
						'render'  => static function ( $r ) use ( $merchants ) {
							return esc_html( $merchants ? WooCommerce::price( $r['avg_price'], $r['avg_price'], $r['currency'] ) : WooCommerce::price( $r['min_price'], $r['max_price'], $r['currency'] ) );
						},
					),
					'rate'  => array(
						'label'   => __( 'Rating', 'llm-pulse' ),
						'numeric' => true,
						'render'  => static function ( $r ) {
							return esc_html( Format::number( $r['avg_rating'], 1 ) );
						},
					),
				);
				if ( ! $merchants ) {
					// Products carry their best position in the AI shopping results; merchants none.
					$columns['pos'] = array(
						'label'   => __( 'Position', 'llm-pulse' ),
						'numeric' => true,
						'render'  => static function ( $r ) {
							return esc_html( Format::number( $r['best_rank'] ) );
						},
					);
				}
				View::table( $columns, self::rows( $data ), array( 'empty' => __( 'No shopping results in this period.', 'llm-pulse' ) ) );
				View::pagination( $this->paged(), 25, isset( $data['total'] ) ? $data['total'] : 0, $this->base_url( array( 'view' => $view, 'owned' => $owned ) ) );
			}
		);
	}

	/**
	 * Ads.
	 */
	private function ads() {
		$view = 'ads' === $this->arg( 'view' ) ? 'ads' : 'advertisers';
		$data = Api::get( '/dimensions/ads', $this->query( array( 'view' => $view, 'per_page' => 25, 'page' => $this->paged() ) ) );
		$this->section(
			'',
			function () use ( $data, $view ) {
				echo '<p><a href="' . esc_url( $this->base_url( array( 'view' => 'advertisers' ) ) ) . '">' . esc_html__( 'Advertisers', 'llm-pulse' ) . '</a> | <a href="' . esc_url( $this->base_url( array( 'view' => 'ads' ) ) ) . '">' . esc_html__( 'Ads', 'llm-pulse' ) . '</a></p>';
				View::table(
					array(
						'name'    => array(
							'label'  => 'ads' === $view ? __( 'Ad', 'llm-pulse' ) : __( 'Advertiser', 'llm-pulse' ),
							'render' => static function ( $r ) use ( $view ) {
								if ( 'ads' !== $view ) {
									return '<strong>' . esc_html( (string) $r['domain'] ) . '</strong>';
								}
								return '<strong>' . esc_html( (string) ( ! empty( $r['title'] ) ? $r['title'] : $r['domain'] ) ) . '</strong>' . ( ! empty( $r['domain'] ) ? '<br><small>' . esc_html( $r['domain'] ) . '</small>' : '' );
							},
						),
						// An ads row is one ad: it has no ad or prompt counts, and its own position.
						'ads'     => array( 'label' => __( 'Ads', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) use ( $view ) { return esc_html( Format::number( 'ads' === $view ? 1 : $r['ads'] ) ); } ),
						'prompts' => array( 'label' => __( 'Prompts', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) use ( $view ) { return esc_html( Format::number( 'ads' === $view ? null : $r['prompts'] ) ); } ),
						'pos'     => array( 'label' => __( 'Avg. position', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) use ( $view ) { return esc_html( Format::number( 'ads' === $view ? $r['position'] : $r['avg_position'], 1 ) ); } ),
					),
					self::rows( $data ),
					array( 'empty' => __( 'No ads in AI answers for your prompts in this period.', 'llm-pulse' ) )
				);
			}
		);
	}

	/**
	 * Local businesses.
	 */
	private function local() {
		$data = Api::get( '/dimensions/local_businesses', $this->query( array( 'per_page' => 25, 'page' => $this->paged() ) ) );
		$t    = isset( $data['totals'] ) ? $data['totals'] : array();
		echo '<div class="llmpulse-kpis">';
		View::kpi( __( 'Businesses shown', 'llm-pulse' ), Format::number( isset( $t['businesses'] ) ? $t['businesses'] : null ) );
		View::kpi( __( 'Yours', 'llm-pulse' ), Format::number( isset( $t['your_businesses'] ) ? $t['your_businesses'] : null ) );
		View::kpi( __( 'Appearances', 'llm-pulse' ), Format::number( isset( $t['appearances'] ) ? $t['appearances'] : null ) );
		View::kpi( __( 'Avg. rating', 'llm-pulse' ), Format::number( isset( $t['avg_rating'] ) ? $t['avg_rating'] : null, 1 ) );
		echo '</div>';
		$this->section(
			'',
			static function () use ( $data ) {
				View::table(
					array(
						'title'   => array(
							'label'  => __( 'Business', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return '<strong>' . esc_html( $r['title'] ) . '</strong>' . ( ! empty( $r['is_client'] ) ? ' ' . View::badge( __( 'Yours', 'llm-pulse' ), 'brand' ) : ( ! empty( $r['competitor_name'] ) ? ' ' . View::badge( $r['competitor_name'], 'warn' ) : '' ) ) . '<br><small>' . esc_html( (string) $r['address'] ) . '</small>';
							},
						),
						'apps'    => array( 'label' => __( 'Appearances', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['appearances'] ) ); } ),
						'rating'  => array( 'label' => __( 'Rating', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['avg_rating'], 1 ) . ' (' . Format::number( $r['reviews'] ) . ')' ); } ),
						'pos'     => array( 'label' => __( 'Avg. position', 'llm-pulse' ), 'numeric' => true, 'render' => static function ( $r ) { return esc_html( Format::number( $r['avg_position'], 1 ) ); } ),
					),
					self::rows( $data ),
					array( 'empty' => __( 'No local results for your prompts in this period.', 'llm-pulse' ) )
				);
			}
		);
	}

	/**
	 * WooCommerce product optimization.
	 */
	private function optimize() {
		$id = (int) $this->arg( 'product' );
		if ( ! $id ) {
			$this->section(
				__( 'Make your products answer what shoppers ask AI', 'llm-pulse' ),
				static function () {
					echo '<p>' . esc_html__( 'GEO Writer rewrites a product\'s description, FAQ, SEO title and description and image alt texts so AI shopping assistants understand and recommend it. You review every field before it is applied, and you can revert.', 'llm-pulse' ) . '</p>';
					View::table(
						array(
							'name'   => array(
								'label'  => __( 'Product', 'llm-pulse' ),
								'render' => static function ( $p ) {
									return '<a href="' . esc_url( View::page_url( 'commerce', array( 'tab' => 'optimize', 'product' => $p->get_id() ) ) ) . '"><strong>' . esc_html( $p->get_name() ) . '</strong></a>';
								},
							),
							'ai'     => array(
								'label'  => __( 'In AI shopping', 'llm-pulse' ),
								'render' => static function ( $p ) {
									$rows = WooCommerce::shopping_for_product( $p->get_id() );
									if ( null === $rows ) {
										return '–';
									}
									$apps = 0;
									foreach ( $rows as $r ) {
										$apps += isset( $r['appearances'] ) ? (int) $r['appearances'] : 0;
									}
									/* translators: %s: appearances. */
									return $apps ? View::badge( sprintf( _n( '%s appearance', '%s appearances', $apps, 'llm-pulse' ), number_format_i18n( $apps ) ), 'good' ) : View::badge( __( 'Not seen', 'llm-pulse' ) );
								},
							),
							'status' => array(
								'label'  => __( 'Optimization', 'llm-pulse' ),
								'render' => static function ( $p ) {
									if ( get_post_meta( $p->get_id(), WooCommerce::META_ORIGINAL, true ) ) {
										return View::badge( __( 'Applied', 'llm-pulse' ), 'good' );
									}
									return get_post_meta( $p->get_id(), WooCommerce::META_TASK, true ) ? View::badge( __( 'Ready to review', 'llm-pulse' ), 'warn' ) : '–';
								},
							),
						),
						WooCommerce::products(),
						array( 'empty' => __( 'No published products.', 'llm-pulse' ) )
					);
				}
			);
			return;
		}
		$product = wc_get_product( $id );
		if ( ! $product || ! current_user_can( 'edit_post', $id ) ) {
			View::empty_state( __( 'Product not found.', 'llm-pulse' ) );
			return;
		}
		echo '<p><a href="' . esc_url( View::page_url( 'commerce', array( 'tab' => 'optimize' ) ) ) . '">← ' . esc_html__( 'All products', 'llm-pulse' ) . '</a> · <a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html__( 'Edit product', 'llm-pulse' ) . '</a></p>';
		$task_id  = (string) get_post_meta( $id, WooCommerce::META_TASK, true );
		$original = get_post_meta( $id, WooCommerce::META_ORIGINAL, true );
		$this->section(
			$product->get_name(),
			function () use ( $product, $id, $task_id, $original ) {
				$task = null;
				if ( $task_id ) {
					try {
						$task = Api::fresh( '/intelligence_tasks/' . rawurlencode( $task_id ) );
					} catch ( ApiError $e ) {
						Errors::render( $e, true );
					}
				}
				if ( is_array( $original ) && Capabilities::can_write() ) {
					echo '<p>';
					/* translators: %s: time ago. */
					View::render_badge( sprintf( __( 'AI copy applied %s', 'llm-pulse' ), Format::ago( $original['time'] ) ), 'good' );
					echo '</p>';
					View::render_action_form( 'woo_revert', array_filter( array( 'product_id' => $id, 'confirm_overwrite' => $this->arg( 'confirm' ) ? 1 : 0 ) ), $this->arg( 'confirm' ) ? __( 'Revert and overwrite later edits', 'llm-pulse' ) : __( 'Revert to the previous copy', 'llm-pulse' ), array( 'class' => 'button' ) );
				}
				// Only a task being generated has its result still coming: the API sends no result_data for one the team moved to review or in progress.
				if ( $task && ! Api::task_ready( $task ) && in_array( $task['status'], array( 'pending', 'processing' ), true ) ) {
					View::render_poller( '/status/task/' . rawurlencode( $task_id ), __( 'GEO Writer is writing AI-ready copy for this product…', 'llm-pulse' ) );
				}
				if ( Api::task_ready( $task ) && Capabilities::can_write() ) {
					$d = $task['result_data'];
					View::form_start( 'woo_apply', array( 'id' => 'llmpulse-woo-apply' ) );
					echo '<input type="hidden" name="product_id" value="' . esc_attr( $id ) . '" />';
					if ( ! empty( $d['summary'] ) ) {
						echo '<p class="description">' . esc_html( $d['summary'] ) . '</p>';
					}
					$rows = array(
						'title'       => array( __( 'Title', 'llm-pulse' ), $product->get_name(), isset( $d['title'] ) ? $d['title'] : '', false ),
						'description' => array( __( 'Description', 'llm-pulse' ), wp_strip_all_tags( $product->get_description() ), isset( $d['description_html'] ) ? $d['description_html'] : '', true ),
						'faq'         => array( __( 'FAQ appended to the description', 'llm-pulse' ), '', ! empty( $d['faq'] ) ? WooCommerce::faq_html( (array) $d['faq'] ) : '', true ),
						'seo'         => array( __( 'SEO title and description', 'llm-pulse' ), '', trim( ( isset( $d['seo_title'] ) ? $d['seo_title'] : '' ) . "\n" . ( isset( $d['seo_description'] ) ? $d['seo_description'] : '' ) ), true ),
						'alts'        => array( __( 'Image alt texts', 'llm-pulse' ), '', implode( "\n", wp_list_pluck( isset( $d['image_alts'] ) ? (array) $d['image_alts'] : array(), 'alt' ) ), true ),
					);
					echo '<table class="widefat striped llmpulse-table"><thead><tr><th></th><th>' . esc_html__( 'Field', 'llm-pulse' ) . '</th><th>' . esc_html__( 'Now', 'llm-pulse' ) . '</th><th>' . esc_html__( 'Proposed', 'llm-pulse' ) . '</th></tr></thead><tbody>';
					foreach ( $rows as $key => $row ) {
						if ( '' === trim( (string) $row[2] ) ) {
							continue;
						}
						echo '<tr><td><input type="checkbox" name="fields[]" value="' . esc_attr( $key ) . '"' . checked( $row[3], true, false ) . ' aria-label="' . esc_attr( $row[0] ) . '" /></td><td><strong>' . esc_html( $row[0] ) . '</strong></td><td>' . esc_html( Format::excerpt( $row[1], 300 ) ) . '</td><td>' . wp_kses( $row[2], WooCommerce::ALLOWED_HTML ) . '</td></tr>';
					}
					echo '</tbody></table>';
					if ( ! empty( $d['changes'] ) ) {
						echo '<h3>' . esc_html__( 'Why', 'llm-pulse' ) . '</h3><ul>';
						foreach ( (array) $d['changes'] as $c ) {
							echo '<li><strong>' . esc_html( isset( $c['field'] ) ? $c['field'] : '' ) . ':</strong> ' . esc_html( isset( $c['reason'] ) ? $c['reason'] : '' ) . '</li>';
						}
						echo '</ul>';
					}
					View::form_end( __( 'Apply selected fields to the product', 'llm-pulse' ) );
				}
				if ( Capabilities::can_write() ) {
					View::form_start( 'woo_optimize', array( 'id' => 'llmpulse-woo-optimize' ) );
					echo '<input type="hidden" name="product_id" value="' . esc_attr( $id ) . '" />';
					$prompts = self::rows( Api::try_get( '/metrics/prompt_summary', array( 'range' => 90, 'per_page' => 100 ) ) );
					if ( $prompts ) {
						echo '<details><summary>' . esc_html__( 'Prompts the copy should answer (optional, up to 20)', 'llm-pulse' ) . '</summary><div class="llmpulse-checkgrid">';
						foreach ( $prompts as $p ) {
							echo '<label><input type="checkbox" name="prompt_ids[]" value="' . esc_attr( $p['prompt_id'] ) . '" /> ' . esc_html( $p['prompt_text'] ) . '</label>';
						}
						echo '</div></details>';
					}
					View::form_end( $task_id ? __( 'Generate new AI copy', 'llm-pulse' ) : __( 'Optimize product for AI', 'llm-pulse' ) );
				}
			}
		);
	}

	/**
	 * Catalog prompt suggestions (created by LLM Pulse store integrations).
	 */
	private function catalog() {
		$this->section(
			__( 'Buyer prompts suggested from your catalog', 'llm-pulse' ),
			static function () {
				$data = Api::get( '/catalog_prompt_suggestions', array( 'status' => 'pending', 'per_page' => 100 ) );
				$rows = self::rows( $data );
				if ( ! $rows ) {
					View::empty_state( __( 'No catalog suggestions are waiting. They come from LLM Pulse store integrations.', 'llm-pulse' ) );
					return;
				}
				View::form_start( 'catalog_decide', array( 'id' => 'llmpulse-catalog' ) );
				echo '<div class="llmpulse-checkgrid">';
				foreach ( $rows as $s ) {
					echo '<label><input type="checkbox" name="ids[]" value="' . esc_attr( $s['id'] ) . '" checked /> ' . esc_html( (string) $s['prompt'] ) . ( ! empty( $s['product']['title'] ) ? ' <span>' . esc_html( $s['product']['title'] ) . '</span>' : '' ) . '</label>';
				}
				echo '</div><p><button class="button button-primary" name="decision" value="accept">' . esc_html__( 'Track selected', 'llm-pulse' ) . '</button> <button class="button" name="decision" value="reject">' . esc_html__( 'Dismiss selected', 'llm-pulse' ) . '</button></p>';
				View::form_end();
			}
		);
	}

	/**
	 * Accepts or rejects catalog suggestions.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function catalog_decide( array $post ) {
		$ids = Actions::ids( $post, 'ids' );
		if ( ! $ids ) {
			return null;
		}
		$path = 'reject' === Actions::text( $post, 'decision' ) ? '/catalog_prompt_suggestions/reject' : '/catalog_prompt_suggestions/accept';
		Api::post(
			$path,
			array(
				'project_id' => Api::pid(),
				'ids'        => $ids,
			)
		);
		Notices::flash( 'success', __( 'Catalog suggestions updated.', 'llm-pulse' ) );
		return null;
	}
}
