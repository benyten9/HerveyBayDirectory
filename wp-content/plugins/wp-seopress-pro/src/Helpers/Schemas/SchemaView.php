<?php

namespace SEOPressPro\Helpers\Schemas;

defined( 'ABSPATH' ) || exit;

/**
 * The "View" rule of automatic schemas: Single or Archive.
 *
 * A rule group without a View rule applies to single posts, as every group did
 * before this rule existed. A group with "View is equal to Archive" applies to
 * archives instead: a post type archive, or a category, tag or custom term
 * archive. On an archive, the other rules of the group read the archive:
 *
 * - "Post type is equal to X": the archive lists posts of type X (the post type
 *   archive of X, or a term archive of a taxonomy registered for X);
 * - "Term taxonomy is equal to T": the archive is the archive of term T;
 * - "Taxonomy is equal to X": the archive is the archive of a term of X
 *   (see SchemaTaxonomyRule);
 * - "Post ID is equal to N" never holds, an archive is not a post.
 *
 * @since 10.5.0
 */
abstract class SchemaView {
	/**
	 * The `filter` of a View rule.
	 */
	const FILTER = 'view';

	/**
	 * The view of a single post.
	 */
	const SINGLE = 'single';

	/**
	 * The view of an archive.
	 */
	const ARCHIVE = 'archive';

	/**
	 * The values of a View rule, with their labels.
	 *
	 * @return array
	 */
	public static function labels() {
		return array(
			self::SINGLE  => __( 'Single', 'wp-seopress-pro' ),
			self::ARCHIVE => __( 'Archive', 'wp-seopress-pro' ),
		);
	}

	/**
	 * The view a View rule asks for, once its condition is applied.
	 *
	 * @param array $rule The rule.
	 *
	 * @return string self::SINGLE or self::ARCHIVE.
	 */
	public static function wantedView( array $rule ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		$view = isset( $rule['view'] ) && self::ARCHIVE === $rule['view'] ? self::ARCHIVE : self::SINGLE;

		if ( isset( $rule['cond'] ) && 'not_equal' === $rule['cond'] ) {
			return self::ARCHIVE === $view ? self::SINGLE : self::ARCHIVE;
		}

		return $view;
	}

	/**
	 * Whether a View rule holds on a single post.
	 *
	 * @param array $rule The rule.
	 *
	 * @return bool
	 */
	public static function matchesSingle( array $rule ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		return self::SINGLE === self::wantedView( $rule );
	}

	/**
	 * Whether a group of rules asks for the archive view.
	 *
	 * @param array $group The rules of one group.
	 *
	 * @return bool
	 */
	public static function groupTargetsArchive( array $group ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		foreach ( $group as $rule ) {
			if ( is_array( $rule ) && isset( $rule['filter'] ) && self::FILTER === $rule['filter'] && self::ARCHIVE === self::wantedView( $rule ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The archive shown by the current request.
	 *
	 * @return array|null `post_types` (the post types the archive lists) and
	 *                    `term` (the term of a term archive, or null). Null when
	 *                    the request is not a post type or term archive.
	 */
	public static function currentArchive() { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		// A search restricted to a post type (`?s=x&post_type=course`) is also
		// a post type archive for WordPress, but lists search results.
		if ( is_search() ) {
			return null;
		}

		if ( is_post_type_archive() ) {
			$post_types = array_filter( (array) get_query_var( 'post_type' ), 'is_string' );

			return array(
				'post_types' => array_values( $post_types ),
				'term'       => null,
			);
		}

		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();

			if ( ! $term instanceof \WP_Term ) {
				return null;
			}

			$taxonomy = get_taxonomy( $term->taxonomy );

			return array(
				'post_types' => $taxonomy ? array_values( (array) $taxonomy->object_type ) : array(),
				'term'       => $term,
			);
		}

		return null;
	}

	/**
	 * Whether a group of rules applies to an archive.
	 *
	 * @param array $group   The rules of one group.
	 * @param array $archive The archive, as returned by currentArchive().
	 *
	 * @return bool
	 */
	public static function groupMatchesArchive( array $group, array $archive ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		if ( ! self::groupTargetsArchive( $group ) ) {
			return false;
		}

		foreach ( $group as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['filter'] ) || ! self::ruleMatchesArchive( $rule, $archive ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a rule holds on an archive.
	 *
	 * @param array $rule    The rule.
	 * @param array $archive The archive, as returned by currentArchive().
	 *
	 * @return bool
	 */
	private static function ruleMatchesArchive( array $rule, array $archive ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		$equal = ! isset( $rule['cond'] ) || 'not_equal' !== $rule['cond'];

		switch ( $rule['filter'] ) {
			case self::FILTER:
				return self::ARCHIVE === self::wantedView( $rule );

			case 'post_type':
				if ( empty( $rule['cpt'] ) || ! post_type_exists( $rule['cpt'] ) ) {
					return false;
				}

				$listed = in_array( $rule['cpt'], $archive['post_types'], true );

				return $equal ? $listed : ! $listed;

			case 'taxonomy':
				$term_id = isset( $rule['taxo'] ) ? (int) $rule['taxo'] : 0;

				if ( $term_id <= 0 || ! term_exists( $term_id ) ) {
					return false;
				}

				$is_term = $archive['term'] instanceof \WP_Term && (int) $archive['term']->term_id === $term_id;

				return $equal ? $is_term : ! $is_term;

			case SchemaTaxonomyRule::FILTER:
				return SchemaTaxonomyRule::matchesArchive( $rule, $archive );

			case 'postId':
				return ! $equal;
		}

		return false;
	}
}
