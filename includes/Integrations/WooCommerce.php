<?php
/**
 * WooCommerce: products in AI shopping results, "Optimize product for AI"
 * (GEO Writer product_listing tasks applied to the product with a revert),
 * and orders attributed to AI assistants.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Integrations;

use LLMPulse\Admin\Notices;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;
use LLMPulse\Tracking\Bots;
use LLMPulse\Tracking\ReferralTracker;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce integration.
 */
final class WooCommerce {

	const META_SOURCE   = '_llmpulse_ai_source';
	const META_TASK     = '_llmpulse_product_task';
	const META_ORIGINAL = '_llmpulse_product_original';
	// SEO plugin fields that Importer::set_seo_title() and set_meta_description() write.
	const SEO_META_KEYS = array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', 'rank_math_title', 'rank_math_description', '_seopress_titles_title', '_seopress_titles_desc', '_aioseo_description' );
	const ALLOWED_HTML  = array(
		'p'      => array(),
		'ul'     => array(),
		'ol'     => array(),
		'li'     => array(),
		'strong' => array(),
		'em'     => array(),
		'h3'     => array(),
		'br'     => array(),
	);

	/**
	 * Whether WooCommerce is active and the integration enabled.
	 *
	 * @return bool
	 */
	public static function active() {
		return class_exists( 'WooCommerce' ) && Settings::get( 'woocommerce', true );
	}

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compat' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'late_register' ), 20 );
	}

	/**
	 * Declares HPOS compatibility.
	 */
	public static function declare_compat() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', LLMPULSE_FILE, true );
		}
	}

	/**
	 * Hooks that need WooCommerce loaded.
	 */
	public static function late_register() {
		if ( ! self::active() ) {
			return;
		}
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'attribute_order' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'attribute_order' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'order_source' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'product_metabox' ) );
	}

	/**
	 * Admin actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$w = Capabilities::WRITE;
		return array(
			'woo_optimize' => array( $w, array( __CLASS__, 'action_optimize' ) ),
			'woo_apply'    => array( $w, array( __CLASS__, 'action_apply' ), array( 'edit' => 'html' ) ),
			'woo_revert'   => array( $w, array( __CLASS__, 'action_revert' ) ),
		);
	}

	/**
	 * Stores the AI source of a new order (cookie, else WooCommerce's own attribution).
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function attribute_order( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$source = self::source_for_order( $order );
		if ( $source ) {
			$order->update_meta_data( self::META_SOURCE, $source );
			$order->save_meta_data();
		}
	}

	/**
	 * AI source of an order: our cookie, then WooCommerce order attribution.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function source_for_order( $order ) {
		$stored = (string) $order->get_meta( self::META_SOURCE );
		if ( $stored ) {
			return $stored;
		}
		$cookie = ReferralTracker::current_source();
		if ( $cookie && did_action( 'woocommerce_checkout_order_created' ) + did_action( 'woocommerce_store_api_checkout_order_processed' ) > 0 ) {
			return $cookie;
		}
		$match = Bots::match_referrer( (string) $order->get_meta( '_wc_order_attribution_referrer' ), (string) $order->get_meta( '_wc_order_attribution_utm_source' ) );
		return $match ? $match['source'] : '';
	}

	/**
	 * Shows the AI source in the order screen.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function order_source( $order ) {
		$source = self::source_for_order( $order );
		if ( $source ) {
			echo '<p class="form-field form-field-wide"><strong>' . esc_html__( 'Referred by AI assistant:', 'llm-pulse' ) . '</strong> ' . esc_html( Bots::source_name( $source ) ) . '</p>';
		}
	}

	/**
	 * AI-referred orders in a window.
	 *
	 * @param int $days Days.
	 * @return array { orders, revenue, currency, by_source, by_day, total_orders, total_revenue }
	 */
	public static function ai_revenue( $days = 30 ) {
		$orders   = wc_get_orders(
			array(
				'limit'        => 2000,
				'date_created' => '>=' . gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ),
				'status'       => array( 'wc-completed', 'wc-processing', 'wc-on-hold' ),
				'type'         => 'shop_order',
			)
		);
		$out = array(
			'orders'        => 0,
			'revenue'       => 0.0,
			'currency'      => get_woocommerce_currency(),
			'by_source'     => array(),
			'by_day'        => array(),
			'total_orders'  => 0,
			'total_revenue' => 0.0,
		);
		foreach ( $orders as $order ) {
			$total = (float) $order->get_total() - (float) $order->get_total_refunded();
			++$out['total_orders'];
			$out['total_revenue'] += $total;
			$source = self::source_for_order( $order );
			if ( ! $source ) {
				continue;
			}
			++$out['orders'];
			$out['revenue'] += $total;
			if ( ! isset( $out['by_source'][ $source ] ) ) {
				$out['by_source'][ $source ] = array(
					'orders'  => 0,
					'revenue' => 0.0,
				);
			}
			++$out['by_source'][ $source ]['orders'];
			$out['by_source'][ $source ]['revenue'] += $total;
			$day = $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d' ) : '';
			if ( $day ) {
				$out['by_day'][ $day ] = ( isset( $out['by_day'][ $day ] ) ? $out['by_day'][ $day ] : 0 ) + $total;
			}
		}
		ksort( $out['by_day'] );
		return $out;
	}

	/**
	 * Product metabox.
	 *
	 * @param string $post_type Post type.
	 */
	public static function product_metabox( $post_type ) {
		if ( 'product' !== $post_type || ! Settings::is_connected() || ! Capabilities::can_view() ) {
			return;
		}
		add_meta_box( 'llmpulse_product', __( 'LLM Pulse: product in AI answers', 'llm-pulse' ), array( __CLASS__, 'render_product_metabox' ), 'product', 'side', 'default' );
	}

	/**
	 * Product metabox body.
	 *
	 * @param \WP_Post $post Product post.
	 */
	public static function render_product_metabox( $post ) {
		$rows = self::shopping_for_product( $post->ID );
		if ( null === $rows ) {
			echo '<p class="description">' . esc_html__( 'AI shopping data needs the Scale plan.', 'llm-pulse' ) . '</p>';
		} elseif ( ! $rows ) {
			echo '<p>' . esc_html__( 'This product has not appeared in AI shopping results in the last 90 days.', 'llm-pulse' ) . '</p>';
		} else {
			foreach ( $rows as $row ) {
				/* translators: %s: appearances. */
				echo '<p><strong>' . esc_html( sprintf( _n( '%s appearance', '%s appearances', (int) $row['appearances'], 'llm-pulse' ), number_format_i18n( (int) $row['appearances'] ) ) ) . '</strong>' . ( isset( $row['best_rank'] ) ? ' · ' . esc_html( __( 'Position', 'llm-pulse' ) . ' ' . number_format_i18n( (int) $row['best_rank'] ) ) : '' ) . '</p>';
				if ( isset( $row['min_price'] ) ) {
					/* translators: %s: price. */
					echo '<p>' . esc_html( sprintf( __( 'Price shown by AI: %s', 'llm-pulse' ), self::price( $row['min_price'], $row['max_price'], $row['currency'] ) ) ) . '</p>';
				}
			}
		}
		$task = get_post_meta( $post->ID, self::META_TASK, true );
		echo '<p><a class="button button-primary" href="' . esc_url( View::page_url( 'commerce', array( 'tab' => 'optimize', 'product' => $post->ID ) ) ) . '">' . esc_html( $task ? __( 'Review AI optimization', 'llm-pulse' ) : __( 'Optimize product for AI', 'llm-pulse' ) ) . '</a></p>';
	}

	/**
	 * Owned shopping rows that match a product (by URL, then by title).
	 *
	 * @param int $product_id Product.
	 * @return array|null Null when the plan has no shopping data.
	 */
	public static function shopping_for_product( $product_id ) {
		try {
			$data = Api::get(
				'/dimensions/shopping',
				array(
					'view'     => 'products',
					'owned'    => 'true',
					'range'    => 90,
					'per_page' => 100,
				)
			);
		} catch ( ApiError $e ) {
			return 'ERR_PLAN_REQUIRED' === $e->error_code ? null : array();
		}
		$url   = Url::normalize( get_permalink( $product_id ) );
		$title = self::normalize_title( get_the_title( $product_id ) );
		$out   = array();
		foreach ( isset( $data['data'] ) ? $data['data'] : array() as $row ) {
			$row_url = isset( $row['url'] ) ? Url::normalize( $row['url'] ) : '';
			if ( ( $row_url && $row_url === $url ) || ( isset( $row['title'] ) && self::normalize_title( $row['title'] ) === $title ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * A price, or the range a product was shown at, in its currency.
	 *
	 * @param mixed  $min      Lowest price (null when none was shown).
	 * @param mixed  $max      Highest price.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function price( $min, $max, $currency ) {
		if ( null === $min || '' === $min ) {
			return '–';
		}
		$text = Format::number( $min, 2 );
		if ( null !== $max && '' !== $max && (float) $max !== (float) $min ) {
			$text .= '-' . Format::number( $max, 2 );
		}
		return trim( $text . ' ' . (string) $currency );
	}

	/**
	 * Title normalization for matching.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public static function normalize_title( $title ) {
		$title = strtolower( remove_accents( wp_strip_all_tags( (string) $title ) ) );
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', $title ) );
	}

	/**
	 * The product object sent to GEO Writer.
	 *
	 * @param \WC_Product $product Product.
	 * @return array
	 */
	public static function product_payload( $product ) {
		$images = array();
		$ids    = array_filter( array_merge( array( $product->get_image_id() ), $product->get_gallery_image_ids() ) );
		foreach ( array_slice( array_unique( $ids ), 0, 20 ) as $id ) {
			$images[] = array(
				'id'  => (string) $id,
				'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			);
		}
		$terms = wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) );
		$seo   = get_post_meta( $product->get_id(), '_llmpulse_seo_title', true );
		return array_filter(
			array(
				'title'            => $product->get_name(),
				'external_id'      => (string) $product->get_id(),
				'description_html' => wp_kses( (string) $product->get_description(), self::ALLOWED_HTML ),
				'seo_title'        => $seo ? $seo : '',
				'seo_description'  => (string) get_post_meta( $product->get_id(), '_llmpulse_meta_description', true ),
				'url'              => get_permalink( $product->get_id() ),
				'product_type'     => is_array( $terms ) && $terms ? implode( ', ', $terms ) : '',
				'images'           => $images,
			),
			static function ( $v ) {
				return '' !== $v && array() !== $v;
			}
		);
	}

	/**
	 * Creates a product_listing task.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function action_optimize( array $post ) {
		$id      = isset( $post['product_id'] ) ? absint( $post['product_id'] ) : 0;
		$product = $id ? wc_get_product( $id ) : null;
		if ( ! $product || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'llm-pulse' ), 403 );
		}
		$body = array(
			'project_id' => Api::pid(),
			'task_type'  => 'product_listing',
			'prompt_id'  => null,
			'product'    => self::product_payload( $product ),
		);
		$prompts = isset( $post['prompt_ids'] ) ? array_slice( array_filter( array_map( 'absint', (array) $post['prompt_ids'] ) ), 0, 20 ) : array();
		if ( $prompts ) {
			$body['prompt_ids'] = array_values( $prompts );
		}
		$task = Api::post( '/intelligence_tasks', $body );
		update_post_meta( $id, self::META_TASK, \LLMPulse\Api\Api::task_ref( $task ) );
		Notices::flash( 'success', __( 'GEO Writer is writing AI-ready copy for this product. This page refreshes when it is ready.', 'llm-pulse' ) );
		return View::page_url(
			'commerce',
			array(
				'tab'     => 'optimize',
				'product' => $id,
			)
		);
	}

	/**
	 * Applies the chosen fields of the finished task to the product.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function action_apply( array $post ) {
		$id      = isset( $post['product_id'] ) ? absint( $post['product_id'] ) : 0;
		$product = $id ? wc_get_product( $id ) : null;
		if ( ! $product || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'llm-pulse' ), 403 );
		}
		$task_id = (string) get_post_meta( $id, self::META_TASK, true );
		$task    = Api::fresh( '/intelligence_tasks/' . rawurlencode( $task_id ) );
		$data    = isset( $task['result_data'] ) && is_array( $task['result_data'] ) ? $task['result_data'] : array();
		$fields  = isset( $post['fields'] ) ? array_map( 'sanitize_key', (array) $post['fields'] ) : array();
		$edits   = isset( $post['edit'] ) && is_array( $post['edit'] ) ? $post['edit'] : array();

		$original = array(
			'task'        => $task_id,
			'time'        => time(),
			'title'       => $product->get_name(),
			'description' => $product->get_description(),
			'short'       => $product->get_short_description(),
			'seo_title'   => (string) get_post_meta( $id, '_llmpulse_seo_title', true ),
			'seo_desc'    => (string) get_post_meta( $id, '_llmpulse_meta_description', true ),
			'alts'        => array(),
			'modified'    => '',
		);
		$sent_edits = array();
		if ( in_array( 'title', $fields, true ) && ! empty( $data['title'] ) ) {
			$title = sanitize_text_field( isset( $edits['title'] ) ? (string) $edits['title'] : (string) $data['title'] );
			$product->set_name( $title );
			$sent_edits['title'] = $title;
		}
		if ( in_array( 'description', $fields, true ) && ! empty( $data['description_html'] ) ) {
			$html = wp_kses( isset( $edits['description_html'] ) ? (string) $edits['description_html'] : (string) $data['description_html'], self::ALLOWED_HTML );
			if ( in_array( 'faq', $fields, true ) && ! empty( $data['faq'] ) && is_array( $data['faq'] ) ) {
				$html .= self::faq_html( $data['faq'], isset( $data['labels']['faq'] ) ? (string) $data['labels']['faq'] : '' );
			}
			$product->set_description( $html );
			$sent_edits['description_html'] = $html;
		} elseif ( in_array( 'faq', $fields, true ) && ! empty( $data['faq'] ) && is_array( $data['faq'] ) ) {
			$product->set_description( self::strip_faq( $product->get_description() ) . self::faq_html( $data['faq'], isset( $data['labels']['faq'] ) ? (string) $data['labels']['faq'] : '' ) );
		}
		// The task's "summary" explains to the merchant why AI assistants miss the
		// product: it is never published as the short description.
		if ( in_array( 'seo', $fields, true ) ) {
			// The SEO plugin's own fields are overwritten too: keep them for the revert.
			$original['seo_meta'] = array();
			foreach ( self::SEO_META_KEYS as $key ) {
				$original['seo_meta'][ $key ] = metadata_exists( 'post', $id, $key ) ? get_post_meta( $id, $key, true ) : null;
			}
			if ( ! empty( $data['seo_title'] ) ) {
				\LLMPulse\Content\Importer::set_seo_title( $id, (string) $data['seo_title'] );
			}
			if ( ! empty( $data['seo_description'] ) ) {
				\LLMPulse\Content\Importer::set_meta_description( $id, (string) $data['seo_description'] );
			}
		}
		if ( in_array( 'alts', $fields, true ) && ! empty( $data['image_alts'] ) && is_array( $data['image_alts'] ) ) {
			$own = array_map( 'intval', array_filter( array_merge( array( $product->get_image_id() ), $product->get_gallery_image_ids() ) ) );
			foreach ( $data['image_alts'] as $alt ) {
				$image = isset( $alt['image_id'] ) ? (int) $alt['image_id'] : 0;
				if ( $image && in_array( $image, $own, true ) && ! empty( $alt['alt'] ) ) {
					$original['alts'][ $image ] = (string) get_post_meta( $image, '_wp_attachment_image_alt', true );
					update_post_meta( $image, '_wp_attachment_image_alt', sanitize_text_field( (string) $alt['alt'] ) );
				}
			}
		}
		$product->save();
		$original['modified'] = get_post_field( 'post_modified_gmt', $id );
		update_post_meta( $id, self::META_ORIGINAL, $original );

		// Best effort: send the merchant's edits back to GEO Writer.
		if ( $sent_edits && ! empty( $task['result_version'] ) ) {
			try {
				Api::patch(
					'/intelligence_tasks/' . rawurlencode( $task_id ),
					array(
						'project_id'     => Api::pid(),
						'result_version' => (string) $task['result_version'],
						'edits'          => $sent_edits,
					)
				);
			} catch ( ApiError $e ) {
				unset( $e );
			}
		}
		do_action( 'llmpulse_product_optimized', $id );
		Notices::flash( 'success', __( 'The product was updated with the AI-ready copy. You can revert it from this page.', 'llm-pulse' ) );
		return View::page_url(
			'commerce',
			array(
				'tab'     => 'optimize',
				'product' => $id,
			)
		);
	}

	/**
	 * Restores the values saved before the last apply.
	 *
	 * @param array $post POST.
	 * @return string
	 */
	public static function action_revert( array $post ) {
		$id       = isset( $post['product_id'] ) ? absint( $post['product_id'] ) : 0;
		$product  = $id ? wc_get_product( $id ) : null;
		$original = $id ? get_post_meta( $id, self::META_ORIGINAL, true ) : null;
		if ( ! $product || ! is_array( $original ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Nothing to revert.', 'llm-pulse' ), 400 );
		}
		$changed_since = get_post_field( 'post_modified_gmt', $id ) !== $original['modified'];
		if ( $changed_since && empty( $post['confirm_overwrite'] ) ) {
			Notices::flash( 'warning', __( 'The product was edited after the AI optimization. Confirm to overwrite those edits.', 'llm-pulse' ) );
			return View::page_url(
				'commerce',
				array(
					'tab'     => 'optimize',
					'product' => $id,
					'confirm' => 1,
				)
			);
		}
		$product->set_name( $original['title'] );
		$product->set_description( $original['description'] );
		$product->set_short_description( $original['short'] );
		$product->save();
		update_post_meta( $id, '_llmpulse_seo_title', $original['seo_title'] );
		update_post_meta( $id, '_llmpulse_meta_description', $original['seo_desc'] );
		foreach ( isset( $original['seo_meta'] ) ? (array) $original['seo_meta'] : array() as $key => $value ) {
			if ( ! in_array( $key, self::SEO_META_KEYS, true ) ) {
				continue;
			}
			if ( null === $value ) {
				delete_post_meta( $id, $key );
			} else {
				update_post_meta( $id, $key, $value );
			}
		}
		foreach ( (array) $original['alts'] as $image => $alt ) {
			update_post_meta( (int) $image, '_wp_attachment_image_alt', $alt );
		}
		delete_post_meta( $id, self::META_ORIGINAL );
		Notices::flash( 'success', __( 'The product is back to its previous copy.', 'llm-pulse' ) );
		return View::page_url(
			'commerce',
			array(
				'tab'     => 'optimize',
				'product' => $id,
			)
		);
	}

	/**
	 * FAQ HTML block appended to a description.
	 *
	 * @param array  $faq     Entries.
	 * @param string $heading Heading.
	 * @return string
	 */
	public static function faq_html( array $faq, $heading = '' ) {
		$html = '<h3>' . esc_html( $heading ? $heading : __( 'Frequently asked questions', 'llm-pulse' ) ) . '</h3>';
		foreach ( $faq as $entry ) {
			if ( empty( $entry['question'] ) ) {
				continue;
			}
			$html .= '<p><strong>' . esc_html( (string) $entry['question'] ) . '</strong><br>' . esc_html( isset( $entry['answer'] ) ? (string) $entry['answer'] : '' ) . '</p>';
		}
		return $html;
	}

	/**
	 * Removes a FAQ this plugin appended earlier (from its h3 on).
	 *
	 * @param string $html Description.
	 * @return string
	 */
	public static function strip_faq( $html ) {
		$headings = array( __( 'Frequently asked questions', 'llm-pulse' ), 'Frequently asked questions', 'Preguntas frecuentes', 'Perguntas frequentes', 'Häufig gestellte Fragen', 'Questions fréquentes' );
		foreach ( $headings as $h ) {
			$pos = strpos( $html, '<h3>' . esc_html( $h ) . '</h3>' );
			if ( false !== $pos ) {
				return substr( $html, 0, $pos );
			}
		}
		return $html;
	}

	/**
	 * Products for the optimize picker.
	 *
	 * @return \WC_Product[]
	 */
	public static function products() {
		return wc_get_products(
			array(
				'limit'   => 100,
				'status'  => 'publish',
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);
	}

	/**
	 * Language of the product's copy.
	 *
	 * @param int $id Product.
	 * @return string
	 */
	public static function language( $id ) {
		return I18n::post_language( $id );
	}
}
