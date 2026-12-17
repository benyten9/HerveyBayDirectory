<?php

namespace SEOPressPro\Helpers\Schemas;

defined( 'ABSPATH' ) || exit;

/**
 * The automatic Course list schema, printed on archives.
 *
 * An archive is the summary page of Google's course list: it links to one detail
 * page per course. The list therefore follows the summary page form of the
 * carousel, an ItemList whose entries hold only a position and the URL of the
 * detail page. Each detail page carries the Course schema of its own course.
 *
 * The all-in-one form, where each entry holds the whole course, requires every
 * URL to be an anchor on the list page itself, which an archive does not have.
 *
 * @see https://developers.google.com/search/docs/appearance/structured-data/course
 * @see https://developers.google.com/search/docs/appearance/structured-data/carousel
 *
 * @since 10.5.0
 */
abstract class CourseList {
	/**
	 * The schema type, as stored in `_seopress_pro_rich_snippets_type`.
	 */
	const TYPE = 'course_list';

	/**
	 * Google requires at least this many courses in a course list.
	 */
	const MIN_ITEMS = 3;

	/**
	 * The post types the Course list schemas let an archive list.
	 *
	 * The post types named by every rule group of a published Course list
	 * that applies to the archive, as returned by groupListedTypes(). A group
	 * that does not name its courses adds none.
	 *
	 * @param array $archive The archive, as returned by SchemaView::currentArchive().
	 *
	 * @return string[]
	 */
	public static function listedTypes( array $archive ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		$query = new \WP_Query(
			array(
				'post_type'      => 'seopress_schemas',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => '_seopress_pro_rich_snippets_type', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Few schema posts, only on archives.
				'meta_value'     => self::TYPE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Few schema posts, only on archives.
			)
		);

		$types = array();

		foreach ( $query->posts as $schema_id ) {
			$rules = get_post_meta( $schema_id, '_seopress_pro_rich_snippets_rules', true );

			// A rule stored as a bare post type predates the View rule: single posts only.
			if ( ! is_array( $rules ) ) {
				continue;
			}

			foreach ( $rules as $group ) {
				if ( ! is_array( $group ) || ! SchemaView::groupMatchesArchive( $group, $archive ) ) {
					continue;
				}

				$types = array_merge( $types, self::groupListedTypes( $group ) );
			}
		}

		return array_values( array_unique( $types ) );
	}

	/**
	 * The post types a rule group says its courses are.
	 *
	 * "View is equal to Archive" alone matches every archive, blog categories
	 * included, so it does not say which posts are courses. A group names them
	 * with "Post Type is equal to": that post type. Without one, with "Term
	 * Taxonomy is equal to" or "Taxonomy is equal to": the post type the
	 * taxonomy of that term, or that taxonomy, is registered for. "Post Type
	 * is NOT equal to" removes a post type.
	 *
	 * A taxonomy registered for several post types, such as a category shared
	 * by blog posts and courses, does not say which of them are the courses:
	 * its term archive lists blog posts only. Such a group names nothing until
	 * a "Post Type" rule does.
	 *
	 * @param array $group The rules of one group.
	 *
	 * @return string[] Empty when the group names no post type, or only a term
	 *                  of a taxonomy shared by several post types.
	 */
	public static function groupListedTypes( array $group ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		$by_type  = null;
		$by_term  = null;
		$excluded = array();

		foreach ( $group as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['filter'] ) ) {
				continue;
			}

			$equal = ! isset( $rule['cond'] ) || 'not_equal' !== $rule['cond'];

			if ( 'post_type' === $rule['filter'] && ! empty( $rule['cpt'] ) && is_string( $rule['cpt'] ) ) {
				if ( ! $equal ) {
					$excluded[] = $rule['cpt'];
					continue;
				}

				$by_type = null === $by_type ? array( $rule['cpt'] ) : array_intersect( $by_type, array( $rule['cpt'] ) );
			} elseif ( 'taxonomy' === $rule['filter'] && $equal && ! empty( $rule['taxo'] ) ) {
				$term     = get_term( (int) $rule['taxo'] );
				$taxonomy = $term instanceof \WP_Term ? get_taxonomy( $term->taxonomy ) : false;
				$objects  = $taxonomy ? array_values( (array) $taxonomy->object_type ) : array();

				$by_term = null === $by_term ? $objects : array_intersect( $by_term, $objects );
			} elseif ( SchemaTaxonomyRule::FILTER === $rule['filter'] && $equal && '' !== SchemaTaxonomyRule::taxonomy( $rule ) ) {
				$taxonomy = get_taxonomy( SchemaTaxonomyRule::taxonomy( $rule ) );
				$objects  = $taxonomy ? array_values( (array) $taxonomy->object_type ) : array();

				$by_term = null === $by_term ? $objects : array_intersect( $by_term, $objects );
			}
		}

		if ( null !== $by_type ) {
			return array_values( array_diff( $by_type, $excluded ) );
		}

		if ( null === $by_term ) {
			return array();
		}

		$types = array_values( array_diff( $by_term, $excluded ) );

		return 1 === count( $types ) ? $types : array();
	}

	/**
	 * The ItemList of an archive, when a Course list schema applies to it.
	 *
	 * Printed only when every post the archive lists is of one post type that
	 * a matching Course list names: Google requires every item of a list to be
	 * of the same type, with valid markup of its own. A category shared by
	 * blog posts and courses lists posts that are not courses.
	 *
	 * The schemas are read last, so an archive showing fewer than three items
	 * costs no query.
	 *
	 * @param array      $archive The archive, as returned by SchemaView::currentArchive().
	 * @param \WP_Post[] $posts   The posts listed, in their order on the page.
	 *
	 * @return array|null
	 */
	public static function forArchive( array $archive, array $posts ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		$listed = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$listed[ $post->post_type ] = true;
			}
		}
		$listed = array_keys( $listed );

		if ( 1 !== count( $listed ) ) {
			return null;
		}

		$list = self::build( $posts );

		if ( null === $list || ! in_array( $listed[0], self::listedTypes( $archive ), true ) ) {
			return null;
		}

		return $list;
	}

	/**
	 * The posts listed by the main query of the request.
	 *
	 * @return \WP_Post[]
	 */
	public static function listedPosts() { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		$query = isset( $GLOBALS['wp_the_query'] ) ? $GLOBALS['wp_the_query'] : null;

		if ( ! $query instanceof \WP_Query || ! is_array( $query->posts ) ) {
			return array();
		}

		return array_values( array_filter( array_map( 'get_post', $query->posts ) ) );
	}

	/**
	 * The ItemList of the courses a page lists.
	 *
	 * @param \WP_Post[] $posts The posts listed, in their order on the page.
	 *
	 * @return array|null Null when fewer than three courses can be listed.
	 */
	public static function build( array $posts ) {
		$urls = array();

		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post || ! is_post_publicly_viewable( $post ) ) {
				continue;
			}

			$url = self::url( $post );

			if ( '' !== $url ) {
				$urls[] = $url;
			}
		}

		$urls = array_values( array_unique( $urls ) );

		if ( count( $urls ) < self::MIN_ITEMS ) {
			return null;
		}

		$items = array();
		foreach ( $urls as $index => $url ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'url'      => $url,
			);
		}

		return array(
			'@context'        => 'https://schema.org',
			'@type'           => 'ItemList',
			'itemListElement' => $items,
		);
	}

	/**
	 * The URL of a course page: its custom canonical URL when one is set in
	 * SEOPress, as the course page itself declares it, else its permalink.
	 *
	 * @param \WP_Post $post The course.
	 *
	 * @return string Empty when the course has no URL.
	 */
	public static function url( \WP_Post $post ) {
		$canonical = get_post_meta( $post->ID, '_seopress_robots_canonical', true );

		if ( is_string( $canonical ) && in_array( wp_parse_url( trim( $canonical ), PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ) {
			return trim( $canonical );
		}

		$permalink = get_permalink( $post );

		return is_string( $permalink ) ? $permalink : '';
	}
}
