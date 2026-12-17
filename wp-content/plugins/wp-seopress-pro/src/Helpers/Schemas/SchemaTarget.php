<?php

namespace SEOPressPro\Helpers\Schemas;

defined( 'ABSPATH' ) || exit;

/**
 * The post the automatic schemas describe on the current request.
 *
 * On a singular request it is the requested post. Two pages are also posts but
 * are rendered by WordPress as a list: the WooCommerce shop page and the static
 * page set as the posts page. A schema prints on them only when one of its rule
 * groups targets the page ("Post ID equals"): a broader rule ("post type = page",
 * any "not equal") was written for regular pages and has nothing to describe
 * on a list.
 *
 * A search, sort, filter or page 2 of that list is not the page. Other archives
 * (categories, tags, post type archives without a page) have no post behind
 * them. Those requests get nothing.
 *
 * On those two pages the global post is the first item of the list, and the
 * schema generators read it through `get_the_ID()` and `global $post`. `enter()`
 * points the globals at the page for the time of the rendering and `leave()`
 * puts them back.
 *
 * @since 10.5.0
 */
abstract class SchemaTarget {

	/**
	 * Globals `enter()` writes and `leave()` restores.
	 *
	 * @var string[]
	 */
	const POST_GLOBALS = array( 'post', 'product', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' );

	/**
	 * The post the automatic schemas describe.
	 *
	 * @return \WP_Post|null Null when the request has no such post.
	 */
	public static function getPost() { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		if ( is_singular() ) {
			$post = seopress_pro_get_the_post();

			return $post instanceof \WP_Post ? $post : null;
		}

		$page_id = self::getListingPageId();

		if ( $page_id <= 0 ) {
			return null;
		}

		$page = get_post( $page_id );

		if ( ! $page instanceof \WP_Post || 'publish' !== $page->post_status ) {
			return null;
		}

		return $page;
	}

	/**
	 * The ID of the page WordPress renders as a list on this request.
	 *
	 * @return int 0 when the request is not the shop page or the posts page.
	 */
	public static function getListingPageId() { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		if ( self::isListVariant() ) {
			return 0;
		}

		if ( function_exists( 'is_shop' ) && function_exists( 'wc_get_page_id' ) && is_shop() ) {
			return max( 0, (int) wc_get_page_id( 'shop' ) );
		}

		if ( is_home() && 'page' === get_option( 'show_on_front' ) ) {
			return max( 0, (int) get_option( 'page_for_posts' ) );
		}

		return 0;
	}

	/**
	 * Whether WordPress renders this post as a list on the front end.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return bool
	 */
	public static function isListingPage( $post_id ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		$post_id = (int) $post_id;

		if ( function_exists( 'wc_get_page_id' ) && (int) wc_get_page_id( 'shop' ) === $post_id ) {
			return true;
		}

		return 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $post_id;
	}

	/**
	 * Whether a group of schema rules targets a post with "Post ID equals".
	 *
	 * @param array $rules   The rules of one group.
	 * @param int   $post_id The post ID.
	 *
	 * @return bool
	 */
	public static function rulesNamePost( array $rules, $post_id ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		foreach ( $rules as $rule ) {
			if ( is_array( $rule ) && isset( $rule['filter'], $rule['cond'], $rule['postId'] )
				&& 'postId' === $rule['filter'] && 'equal' === $rule['cond'] && (int) $rule['postId'] === (int) $post_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Point the post globals at a page rendered as a list.
	 *
	 * Does nothing on a singular request, where the globals already hold the
	 * requested post.
	 *
	 * @param \WP_Post $post The post returned by `getPost()`.
	 *
	 * @return array|null The previous globals to hand to `leave()`, null when nothing changed.
	 */
	public static function enter( \WP_Post $post ) {
		if ( is_singular() ) {
			return null;
		}

		$saved = array();

		foreach ( self::POST_GLOBALS as $name ) {
			$saved[ $name ] = array_key_exists( $name, $GLOBALS ) ? array( $GLOBALS[ $name ] ) : null;
		}

		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored by leave().

		// What setup_postdata() writes, without firing `the_post`: view counters
		// and page builders listen to it and must not run again in wp_head.
		foreach ( $GLOBALS['wp_query']->generate_postdata( $post ) as $name => $value ) {
			$GLOBALS[ $name ] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored by leave().
		}

		// WooCommerce does this on `the_post`: a page has no product.
		unset( $GLOBALS['product'] );

		return $saved;
	}

	/**
	 * Put back the globals `enter()` changed.
	 *
	 * @param array|null $saved The value `enter()` returned.
	 *
	 * @return void
	 */
	public static function leave( $saved ) {
		if ( ! is_array( $saved ) ) {
			return;
		}

		foreach ( $saved as $name => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $name ] );
				continue;
			}

			$GLOBALS[ $name ] = $value[0]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the value enter() saved.
		}
	}

	/**
	 * Whether the request shows another list than the page itself. `is_shop()`
	 * and `is_home()` stay true on some of these.
	 *
	 * @return bool
	 */
	private static function isListVariant() { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		if ( is_search() || is_paged() || is_tax() ) {
			return true;
		}

		// From the URL: WooCommerce sets these query vars on every shop request.
		if ( isset( $_GET['orderby'] ) || isset( $_GET['order'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only.
			return true;
		}

		return function_exists( 'is_filtered' ) && is_filtered();
	}
}
