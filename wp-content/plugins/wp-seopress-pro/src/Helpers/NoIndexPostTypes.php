<?php // phpcs:ignore

namespace SEOPressPro\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * NoIndexPostTypes
 *
 * The post types set to noindex, whose posts are left out of the news and video
 * sitemaps and of llms.txt unless they are set to `index` themselves.
 *
 * The free plugin tells which ones. One that is too old to do so lists them in
 * its own sitemaps, and nothing is left out here either.
 */
abstract class NoIndexPostTypes {

	/**
	 * The post types left out, among the given ones.
	 *
	 * @param string[] $post_types The post types.
	 *
	 * @return string[]
	 */
	public static function get_excluded( $post_types ) {
		if ( ! class_exists( '\SEOPress\Helpers\NoIndexPostTypes' ) ) {
			return array();
		}

		return array_values( array_filter( (array) $post_types, array( '\SEOPress\Helpers\NoIndexPostTypes', 'is_excluded' ) ) );
	}

	/**
	 * Split a query, since WP_Query cannot relate a meta to a post type: one for
	 * the indexed post types, as it was, and one for the posts set to `index` of
	 * the noindex ones.
	 *
	 * @param array $args The query arguments, with a `post_type`.
	 *
	 * @return array[] One or two sets of arguments, none without any post type.
	 */
	public static function split_query( $args ) {
		$post_types = isset( $args['post_type'] ) ? (array) $args['post_type'] : array( 'post' );
		$excluded   = self::get_excluded( $post_types );

		if ( empty( $excluded ) ) {
			return array( $args );
		}

		$queries = array();
		$indexed = array_values( array_diff( $post_types, $excluded ) );

		if ( ! empty( $indexed ) ) {
			$queries[] = array_merge( $args, array( 'post_type' => $indexed ) );
		}

		$choice = array(
			array(
				'key'   => '_seopress_robots_index',
				'value' => 'index',
			),
		);

		$queries[] = array_merge(
			$args,
			array(
				'post_type'  => $excluded,
				'meta_query' => empty( $args['meta_query'] ) ? $choice : array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The choice of each post is a meta.
					'relation' => 'AND',
					$args['meta_query'],
					$choice,
				),
			)
		);

		return $queries;
	}

	/**
	 * Run get_posts() on a query, with the rule applied.
	 *
	 * When the query is split, each part returns the IDs of its first posts, in
	 * the order the query asks for. The posts the query returns are among them,
	 * since the parts do not share any post. The query itself then runs on those
	 * IDs only, so it sorts and cuts them as it would have without the rule.
	 *
	 * @param array $args The query arguments.
	 *
	 * @return array The posts, or what `fields` asks for.
	 */
	public static function get_posts( $args ) {
		$queries = self::split_query( $args );

		if ( 1 === count( $queries ) ) {
			return get_posts( $queries[0] );
		}

		$limit = self::get_limit( $args );
		$skip  = self::get_skip( $args, $limit );

		$ids = array();
		foreach ( $queries as $query_args ) {
			$query_args = array_merge(
				$query_args,
				array(
					'fields'         => 'ids',
					'posts_per_page' => $limit > 0 ? $skip + $limit : -1,
					'offset'         => 0,
				)
			);

			$ids = array_merge( $ids, get_posts( $query_args ) );
		}

		if ( empty( $ids ) ) {
			return array();
		}

		// `include` sets the number of posts too, so it is kept as such.
		$key = empty( $args['include'] ) ? 'post__in' : 'include';

		// Keep the order of a given list of IDs, for `orderby` => `post__in`.
		if ( ! empty( $args[ $key ] ) ) {
			$ids = array_values( array_intersect( wp_parse_id_list( $args[ $key ] ), $ids ) );
		}

		$args[ $key ] = $ids;

		return get_posts( $args );
	}

	/**
	 * The number of posts per page of a query. Zero or less, the parts return
	 * all their IDs, which is always enough.
	 *
	 * @param array $args The query arguments.
	 *
	 * @return int
	 */
	private static function get_limit( $args ) {
		// The same order as get_posts() itself: the number of posts per page
		// first, then the number of posts, and 5 when neither is given.
		if ( ! empty( $args['posts_per_page'] ) ) {
			return (int) $args['posts_per_page'];
		}

		return isset( $args['numberposts'] ) ? (int) $args['numberposts'] : 5;
	}

	/**
	 * The number of posts a query skips, from `offset` or `paged`.
	 *
	 * @param array $args  The query arguments.
	 * @param int   $limit The number of posts per page.
	 *
	 * @return int
	 */
	private static function get_skip( $args, $limit ) {
		if ( isset( $args['offset'] ) && is_numeric( $args['offset'] ) ) {
			return max( 0, (int) $args['offset'] );
		}

		$paged = isset( $args['paged'] ) ? (int) $args['paged'] : 0;

		return $paged > 1 && $limit > 0 ? ( $paged - 1 ) * $limit : 0;
	}

	/**
	 * The same rule for a query written in SQL, on a `p` posts table.
	 *
	 * The fragment holds one `%s` per post type, to prepare with the rest of the
	 * query, after the placeholders that come before it.
	 *
	 * @param string[] $post_types The post types of the query.
	 *
	 * @return array The SQL fragment, empty when nothing is left out, and its values.
	 */
	public static function get_sql( $post_types ) {
		global $wpdb;

		$excluded = self::get_excluded( $post_types );

		if ( empty( $excluded ) ) {
			return array( '', array() );
		}

		$placeholders = implode( ',', array_fill( 0, count( $excluded ), '%s' ) );

		$sql = " AND ( p.post_type NOT IN ($placeholders) OR EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} pm_index
				WHERE pm_index.post_id = p.ID
				AND pm_index.meta_key = '_seopress_robots_index'
				AND pm_index.meta_value = 'index'
			) )";

		return array( $sql, $excluded );
	}
}
