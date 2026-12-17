<?php
/**
 * Orders of WooCommerce and Easy Digital Downloads, in one shape for the analytics integrations.
 *
 * @package SEOPressPro
 */

namespace SEOPressPro\Helpers\Ecommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the order shown on a purchase confirmation page and describes it the
 * same way for both shops, so each analytics integration only has to format it.
 */
class OrderData {

	/**
	 * WooCommerce.
	 */
	const WOOCOMMERCE = 'woocommerce';

	/**
	 * Easy Digital Downloads.
	 */
	const EDD = 'edd';

	/**
	 * Order meta set once Google Analytics received the purchase.
	 */
	const GA_TRACKED = '_seopress_ga_tracked';

	/**
	 * Order meta set once Matomo received the purchase. Separate from the Google
	 * Analytics one, so enabling both integrations does not block either.
	 */
	const MATOMO_TRACKED = '_seopress_matomo_tracked';

	/**
	 * Order on the confirmation page being rendered, for the visitor who placed it.
	 *
	 * WooCommerce: the order-received endpoint, with the order key of the URL,
	 * as WooCommerce checks it before showing the order. EDD: the success page,
	 * with the order of the visitor's purchase session. EDD fills that session
	 * for both the confirmation block and the [edd_receipt] shortcode.
	 *
	 * @return array|null Array with `source` and `order`, null on any other page.
	 */
	public static function current() {
		if ( function_exists( 'is_order_received_page' ) && function_exists( 'wc_get_order' ) && is_order_received_page() ) {
			global $wp;

			$order_id = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
			$order    = $order_id ? wc_get_order( $order_id ) : false;
			$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, compared with the order key.

			if ( is_object( $order ) && method_exists( $order, 'get_order_key' ) && '' !== $key && hash_equals( (string) $order->get_order_key(), $key ) ) {
				return array(
					'source' => self::WOOCOMMERCE,
					'order'  => $order,
				);
			}

			return null;
		}

		if ( function_exists( 'edd_is_success_page' ) && function_exists( 'edd_get_purchase_session' ) && function_exists( 'edd_get_order_by' ) && edd_is_success_page() ) {
			$session = edd_get_purchase_session();

			if ( empty( $session['purchase_key'] ) ) {
				return null;
			}

			$order = edd_get_order_by( 'payment_key', $session['purchase_key'] );

			if ( is_object( $order ) ) {
				return array(
					'source' => self::EDD,
					'order'  => $order,
				);
			}
		}

		return null;
	}

	/**
	 * Whether the order is paid, so it can be reported as a purchase.
	 *
	 * @param string $source WOOCOMMERCE or EDD.
	 * @param object $order  The order.
	 *
	 * @return bool
	 */
	public static function is_paid( $source, $order ) {
		if ( self::EDD === $source ) {
			// Refunds are orders too in EDD 3, with their own type.
			if ( isset( $order->type ) && 'sale' !== $order->type ) {
				return false;
			}

			$statuses = array( 'complete', 'completed', 'publish' );
			$status   = isset( $order->status ) ? $order->status : '';
		} else {
			$statuses = array( 'completed', 'processing' );
			$status   = method_exists( $order, 'get_status' ) ? $order->get_status() : '';
		}

		/**
		 * Filter the order statuses reported as purchases to Matomo, and for EDD to Google Analytics.
		 *
		 * @since 10.5.0
		 *
		 * @param array  $statuses The statuses.
		 * @param string $source   'woocommerce' or 'edd'.
		 */
		$statuses = (array) apply_filters( 'seopress_ecommerce_paid_statuses', $statuses, $source );

		return in_array( $status, $statuses, true );
	}

	/**
	 * Read a tracked flag.
	 *
	 * @param string $source WOOCOMMERCE or EDD.
	 * @param object $order  The order.
	 * @param string $key    GA_TRACKED or MATOMO_TRACKED.
	 *
	 * @return bool
	 */
	public static function is_tracked( $source, $order, $key ) {
		if ( self::EDD === $source ) {
			return function_exists( 'edd_get_order_meta' ) && '1' === (string) edd_get_order_meta( $order->id, $key, true );
		}

		// Read from the order object, not post meta, so it works with HPOS.
		return '1' === (string) $order->get_meta( $key );
	}

	/**
	 * Set a tracked flag.
	 *
	 * @param string $source WOOCOMMERCE or EDD.
	 * @param object $order  The order.
	 * @param string $key    GA_TRACKED or MATOMO_TRACKED.
	 *
	 * @return void
	 */
	public static function mark_tracked( $source, $order, $key ) {
		if ( self::EDD === $source ) {
			if ( function_exists( 'edd_update_order_meta' ) ) {
				edd_update_order_meta( $order->id, $key, '1' );
			}
			return;
		}

		// Save the meta only: saving the whole order would run every order
		// save hook on the front-end confirmation page.
		$order->update_meta_data( $key, '1' );
		$order->save_meta_data();
	}

	/**
	 * Describe an order.
	 *
	 * Amounts are in the order currency. Item prices are unit prices, discount
	 * included, tax excluded.
	 *
	 * @param string $source WOOCOMMERCE or EDD.
	 * @param object $order  The order.
	 *
	 * @return array {
	 *     @type string $order_id   Order number shown to the customer.
	 *     @type string $currency   ISO 4217 code.
	 *     @type string $type       'new', 'automatic-renewal' or 'manual-renewal'.
	 *     @type float  $revenue    Grand total.
	 *     @type float  $subtotal   Total of the items, discount included, tax and shipping excluded.
	 *     @type float  $tax        Tax.
	 *     @type float  $shipping   Shipping.
	 *     @type float  $discount   Discount.
	 *     @type array  $items      Each with sku, name, categories, price and quantity.
	 * }
	 */
	public static function describe( $source, $order ) {
		return self::EDD === $source ? self::describe_edd( $order ) : self::describe_woocommerce( $order );
	}

	/**
	 * Describe a WooCommerce order.
	 *
	 * @param \WC_Order $order The order.
	 *
	 * @return array See describe().
	 */
	protected static function describe_woocommerce( $order ) {
		$items = array();

		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();

			if ( ! is_object( $product ) ) {
				continue;
			}

			// The variation SKU when there is one, so each variation is its own product in the reports.
			$sku      = $product->get_sku() ? $product->get_sku() : $product->get_id();
			$quantity = max( 1, (int) $item->get_quantity() );

			$items[] = array(
				'sku'        => (string) $sku,
				'name'       => self::plain_text( $item->get_name() ),
				'categories' => self::category_names( $item->get_product_id(), 'product_cat' ),
				'price'      => round( (float) $order->get_item_total( $item, false, false ), 2 ),
				'quantity'   => $quantity,
			);
		}

		$discount = (float) $order->get_total_discount();
		$type     = 'new';

		if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
			$type = 'automatic-renewal';
		}

		return array(
			'order_id' => (string) $order->get_order_number(),
			'currency' => strtoupper( (string) $order->get_currency() ),
			'type'     => $type,
			'revenue'  => round( (float) $order->get_total(), 2 ),
			'subtotal' => round( (float) $order->get_subtotal() - $discount, 2 ),
			'tax'      => round( (float) $order->get_total_tax(), 2 ),
			'shipping' => round( (float) $order->get_shipping_total(), 2 ),
			'discount' => round( $discount, 2 ),
			'items'    => $items,
		);
	}

	/**
	 * Describe an Easy Digital Downloads order.
	 *
	 * @param \EDD\Orders\Order $order The order.
	 *
	 * @return array See describe().
	 */
	protected static function describe_edd( $order ) {
		$items = array();

		foreach ( $order->get_items() as $item ) {
			$sku = function_exists( 'edd_use_skus' ) && edd_use_skus() ? edd_get_download_sku( $item->product_id ) : '';

			if ( empty( $sku ) || '-' === $sku ) {
				$variable = function_exists( 'edd_has_variable_prices' ) && edd_has_variable_prices( $item->product_id );
				$sku      = $item->product_id . ( $variable ? '-' . $item->price_id : '' );
			}

			$quantity = max( 1, (int) $item->quantity );

			$items[] = array(
				'sku'        => (string) $sku,
				'name'       => self::plain_text( $item->product_name ),
				'categories' => self::category_names( $item->product_id, 'download_category' ),
				'price'      => round( ( (float) $item->subtotal - (float) $item->discount ) / $quantity, 2 ),
				'quantity'   => $quantity,
			);
		}

		if ( 'edd_subscription' === $order->status ) {
			$type = 'automatic-renewal';
		} elseif ( function_exists( 'edd_get_order_meta' ) && edd_get_order_meta( $order->id, '_edd_sl_is_renewal', true ) ) {
			$type = 'manual-renewal';
		} else {
			$type = 'new';
		}

		$currency = $order->currency ? $order->currency : ( function_exists( 'edd_get_currency' ) ? edd_get_currency() : '' );

		return array(
			'order_id' => (string) $order->get_number(),
			'currency' => strtoupper( (string) $currency ),
			'type'     => $type,
			'revenue'  => round( (float) $order->total, 2 ),
			'subtotal' => round( (float) $order->subtotal - (float) $order->discount, 2 ),
			'tax'      => round( (float) $order->tax, 2 ),
			'shipping' => 0.0,
			'discount' => round( (float) $order->discount, 2 ),
			'items'    => $items,
		);
	}

	/**
	 * Category names of a product, at most 5 (the Matomo limit, and GA4 has 5 category levels).
	 *
	 * @param int    $product_id The product or download.
	 * @param string $taxonomy   The category taxonomy.
	 *
	 * @return array
	 */
	protected static function category_names( $product_id, $taxonomy ) {
		$names = wp_get_post_terms( (int) $product_id, $taxonomy, array( 'fields' => 'names' ) );

		if ( is_wp_error( $names ) || ! is_array( $names ) ) {
			return array();
		}

		return array_slice( array_map( array( __CLASS__, 'plain_text' ), $names ), 0, 5 );
	}

	/**
	 * Product or category name as shown to people: no tags, no HTML entities.
	 *
	 * WordPress stores titles and term names with entities ("&#8211;", "&amp;"),
	 * and the analytics reports print them as typed.
	 *
	 * @param string $name The name.
	 *
	 * @return string
	 */
	protected static function plain_text( $name ) {
		return html_entity_decode( wp_strip_all_tags( (string) $name ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
