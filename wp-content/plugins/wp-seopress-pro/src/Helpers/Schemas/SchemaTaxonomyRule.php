<?php

namespace SEOPressPro\Helpers\Schemas;

defined( 'ABSPATH' ) || exit;

/**
 * The "Taxonomy" rule of automatic schemas: a whole taxonomy, not one term.
 *
 * "Term Taxonomy is equal to T" names one term. "Taxonomy is equal to X" names
 * every term of the taxonomy X:
 *
 * - on a single post, it holds when the post has at least one term of X;
 * - in a group set to the Archive view, it holds on the archive of any term
 *   of X, and never on a post type archive.
 *
 * "is NOT equal to" inverts each of these. A rule naming a taxonomy that is
 * not registered never holds, like a Term Taxonomy rule naming a deleted term.
 *
 * @since 10.5.0
 */
abstract class SchemaTaxonomyRule {
	/**
	 * The `filter` of a Taxonomy rule. The taxonomy is stored under the same key.
	 */
	const FILTER = 'tax';

	/**
	 * The public taxonomies a rule can name, with their labels.
	 *
	 * @return array<string,string>
	 */
	public static function labels() {
		$labels = array();

		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$labels[ $taxonomy->name ] = self::label( $taxonomy->name );
		}

		return $labels;
	}

	/**
	 * The label of a taxonomy in the rules: its name and its slug, since two
	 * taxonomies can share a name, such as the "Categories" of posts and of a
	 * custom post type.
	 *
	 * @param string $taxonomy The taxonomy.
	 *
	 * @return string The slug alone for a taxonomy that is not registered.
	 */
	public static function label( $taxonomy ) {
		$object = get_taxonomy( $taxonomy );

		if ( ! $object instanceof \WP_Taxonomy ) {
			return (string) $taxonomy;
		}

		/* translators: 1: taxonomy name, such as "Categories", 2: taxonomy slug, such as "category" */
		return sprintf( __( '%1$s (%2$s)', 'wp-seopress-pro' ), $object->label, $object->name );
	}

	/**
	 * The taxonomy a rule names.
	 *
	 * @param array $rule The rule.
	 *
	 * @return string Empty when it names none, or one that is not registered.
	 */
	public static function taxonomy( array $rule ) {
		$taxonomy = isset( $rule[ self::FILTER ] ) && is_string( $rule[ self::FILTER ] ) ? $rule[ self::FILTER ] : '';

		return '' !== $taxonomy && taxonomy_exists( $taxonomy ) ? $taxonomy : '';
	}

	/**
	 * Whether a Taxonomy rule holds on a single post.
	 *
	 * @param array $rule    The rule.
	 * @param int   $post_id The post ID.
	 *
	 * @return bool
	 */
	public static function matchesPost( array $rule, $post_id ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		$taxonomy = self::taxonomy( $rule );

		if ( '' === $taxonomy ) {
			return false;
		}

		$has_term = true === is_object_in_term( (int) $post_id, $taxonomy );

		return self::isEqual( $rule ) ? $has_term : ! $has_term;
	}

	/**
	 * Whether a Taxonomy rule holds on an archive.
	 *
	 * @param array $rule    The rule.
	 * @param array $archive The archive, as returned by SchemaView::currentArchive().
	 *
	 * @return bool
	 */
	public static function matchesArchive( array $rule, array $archive ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		$taxonomy = self::taxonomy( $rule );

		if ( '' === $taxonomy ) {
			return false;
		}

		$is_term_of = isset( $archive['term'] ) && $archive['term'] instanceof \WP_Term && $taxonomy === $archive['term']->taxonomy;

		return self::isEqual( $rule ) ? $is_term_of : ! $is_term_of;
	}

	/**
	 * Whether a rule uses "is equal to".
	 *
	 * @param array $rule The rule.
	 *
	 * @return bool
	 */
	private static function isEqual( array $rule ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		return ! isset( $rule['cond'] ) || 'not_equal' !== $rule['cond'];
	}
}
