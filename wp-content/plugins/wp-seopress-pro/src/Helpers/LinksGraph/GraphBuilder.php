<?php

namespace SEOPressPro\Helpers\LinksGraph;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the published content of the site into a graph of its internal links.
 *
 * One node per post, one edge per link from the content of a post to another
 * post. Links drawn by a menu, a widget or a related posts block are not in
 * the content, so they are not here either: what the graph shows is the
 * linking an editor wrote, which is the one a cocoon is made of.
 *
 * @since {VERSION}
 */
class GraphBuilder {

	/**
	 * How many posts are read when the caller does not say.
	 *
	 * @var int
	 */
	const DEFAULT_LIMIT = 500;

	/**
	 * The ceiling on that number. Every post is held in memory with its
	 * content while the map is built, and the canvas stops being readable
	 * long before this.
	 *
	 * @var int
	 */
	const MAX_LIMIT = 2000;

	/**
	 * The post types the graph can be drawn from.
	 *
	 * @return array<string,string> Post type name => plural label.
	 */
	public static function post_types() {
		$types = get_post_types(
			array(
				'public'  => true,
				'show_ui' => true,
			),
			'objects'
		);

		unset( $types['attachment'] );

		$choices = array();
		foreach ( $types as $type ) {
			$choices[ $type->name ] = isset( $type->labels->name ) ? $type->labels->name : $type->name;
		}

		/**
		 * Filters the post types offered on the links graph.
		 *
		 * @since {VERSION}
		 *
		 * @param array<string,string> $choices Post type name => plural label.
		 */
		return apply_filters( 'seopress_links_graph_post_types', $choices );
	}

	/**
	 * Build the graph.
	 *
	 * @param array $args {
	 *     @type string[] $post_types Post types to read. Defaults to all of `post_types()`.
	 *     @type int      $limit      How many posts to read, at most `MAX_LIMIT`.
	 * }
	 *
	 * @return array {
	 *     @type array[] $nodes     One entry per post, with its incoming and outgoing counts.
	 *     @type array[] $edges     One entry per link, `from` and `to` holding post IDs.
	 *     @type array   $stats     Totals the page shows above the canvas.
	 *     @type int     $generated Unix time the graph was built.
	 * }
	 */
	public static function build( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'post_types' => array(),
				'limit'      => self::DEFAULT_LIMIT,
				'category'   => 0,
			)
		);

		$known      = self::post_types();
		$post_types = array_values( array_intersect( (array) $args['post_types'], array_keys( $known ) ) );
		if ( empty( $post_types ) ) {
			$post_types = array_keys( $known );
		}

		$limit = (int) $args['limit'];
		$limit = $limit < 1 ? self::DEFAULT_LIMIT : min( $limit, self::MAX_LIMIT );

		$query_args = array(
			'post_type'              => $post_types,
			'post_status'            => 'publish',
			'posts_per_page'         => $limit,
			// The most recent posts first. Past the limit the oldest ones are
			// left out, which on a site that has been writing for years are
			// the posts least likely to be part of what it is building now.
			'orderby'                => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'ignore_sticky_posts'    => true,
			'suppress_filters'       => false,
			// Only the content and the permalink are read. Priming the meta
			// of two thousand posts loads every page builder blob and product
			// field with them, for nothing.
			'update_post_meta_cache' => false,
		);

		$category = self::category( $args['category'] );
		if ( $category ) {
			$query_args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => 'category',
					'field'    => 'term_id',
					'terms'    => $category,
				),
			);
		}

		$query = new \WP_Query( $query_args );
		$posts = $query->posts;
		$total = (int) $query->found_posts;

		$truncated = $total > count( $posts );

		// A link counts only when the post it is written in was read. Past
		// the limit, under a category or with a post type left out, a post
		// with no link in may still be linked from one of the others.
		$partial = $truncated || $category || count( $post_types ) < count( $known );

		$home  = home_url();
		$nodes = array();
		$map   = array();

		foreach ( $posts as $post ) {
			$permalink = get_permalink( $post );
			$key       = LinkExtractor::key( $permalink, $home );

			if ( '' !== $key ) {
				$map[ $key ] = $post->ID;
			}

			// `?p=12` is a link to the post whatever its permalink is, and
			// stays valid after the slug changes.
			$map[ 'id:' . $post->ID ] = $post->ID;

			$title = trim( wp_strip_all_tags( $post->post_title ) );

			$nodes[ $post->ID ] = array(
				'id'    => (int) $post->ID,
				'title' => '' === $title ? sprintf( '#%d', $post->ID ) : $title,
				'type'  => $post->post_type,
				'url'   => $permalink,
				'edit'  => get_edit_post_link( $post->ID, 'raw' ),
				'in'    => 0,
				'out'   => 0,
			);
		}

		$edges = array();
		foreach ( $posts as $post ) {
			$targets = array();

			foreach ( LinkExtractor::keys( $post->post_content, $home ) as $key ) {
				if ( ! isset( $map[ $key ] ) ) {
					continue;
				}

				$target = $map[ $key ];

				// A post linking to itself says nothing about the structure,
				// and a second link to the same post is the same edge.
				if ( $target === $post->ID || isset( $targets[ $target ] ) ) {
					continue;
				}

				$targets[ $target ] = true;

				$edges[] = array(
					'from' => (int) $post->ID,
					'to'   => (int) $target,
				);

				++$nodes[ $post->ID ]['out'];
				++$nodes[ $target ]['in'];
			}
		}

		return array(
			'nodes'     => array_values( $nodes ),
			'edges'     => $edges,
			'stats'     => self::stats( $nodes, $edges, $truncated, $total, $partial ),
			'scope'     => array(
				'post_types' => $post_types,
				'category'   => $category,
				'limit'      => $limit,
			),
			'generated' => time(),
		);
	}

	/**
	 * The totals shown above the canvas.
	 *
	 * @param array[] $nodes     Nodes keyed by post ID.
	 * @param array[] $edges     Edges.
	 * @param bool    $truncated Whether the limit cut the list of posts short.
	 * @param int     $total     How many published posts matched before the limit.
	 * @param bool    $partial   Whether published posts of the site were left unread.
	 *
	 * @return array
	 */
	private static function stats( $nodes, $edges, $truncated, $total, $partial ) {
		$orphans   = 0;
		$dead_ends = 0;

		foreach ( $nodes as $node ) {
			if ( 0 === $node['in'] ) {
				++$orphans;
			}

			if ( 0 === $node['out'] ) {
				++$dead_ends;
			}
		}

		return array(
			'posts'     => count( $nodes ),
			'links'     => count( $edges ),
			'orphans'   => $orphans,
			'dead_ends' => $dead_ends,
			'truncated' => (bool) $truncated,
			'partial'   => (bool) $partial,
			'total'     => max( (int) $total, count( $nodes ) ),
		);
	}

	/**
	 * The categories the graph can be narrowed to.
	 *
	 * @return array[] One `id`, `name` and `count` per category holding a post.
	 */
	public static function categories() {
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => true,
				'orderby'    => 'name',
				'number'     => 500,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		return array_values(
			array_map(
				function ( $term ) {
					return array(
						'id'    => (int) $term->term_id,
						'name'  => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
						'count' => (int) $term->count,
					);
				},
				$terms
			)
		);
	}

	/**
	 * A category ID the graph can be narrowed to, or 0.
	 *
	 * @param mixed $category What the caller sent.
	 *
	 * @return int
	 */
	private static function category( $category ) {
		$category = absint( $category );

		if ( ! $category || ! term_exists( $category, 'category' ) ) {
			return 0;
		}

		return $category;
	}
}
