<?php
/**
 * WooCommerce prices published in structured data and Open Graph tags.
 *
 * @package SEOPressPro
 */

namespace SEOPressPro\Helpers;

defined( 'ABSPATH' ) || exit;

class WooCommercePrice {

	/**
	 * Sale price of a product, only while the sale runs.
	 *
	 * WooCommerce keeps the stored sale price of a sale scheduled in the
	 * future, or of one that has ended, while the price it charges is the
	 * regular one. `get_sale_price()` returns that stored value either way,
	 * so published as-is it disagrees with the price on the page.
	 *
	 * @param object|null $product WooCommerce product or variation.
	 *
	 * @return string The sale price, empty when the product is not on sale today.
	 */
	public static function active_sale_price( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_sale_price' ) || ! method_exists( $product, 'is_on_sale' ) ) {
			return '';
		}

		if ( ! $product->is_on_sale() ) {
			return '';
		}

		return (string) $product->get_sale_price();
	}

	/**
	 * Price charged today, taxes included.
	 *
	 * `wc_get_price_including_tax()` falls back to the active price when it is
	 * given an empty price, which is the case when no sale runs.
	 *
	 * @param object|null $product WooCommerce product or variation.
	 *
	 * @return string|float The price, empty when it cannot be computed.
	 */
	public static function price_including_tax( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_price' ) || ! function_exists( 'wc_get_price_including_tax' ) ) {
			return '';
		}

		return wc_get_price_including_tax( $product, array( 'price' => self::active_sale_price( $product ) ) );
	}
}
