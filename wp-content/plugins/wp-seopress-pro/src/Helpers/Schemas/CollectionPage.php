<?php

namespace SEOPressPro\Helpers\Schemas;

defined( 'ABSPATH' ) || exit;

/**
 * The automatic Collection page schema, printed on term archives.
 *
 * A category, tag or custom taxonomy term archive is a page listing items. It
 * is described as a CollectionPage: the name, description and URL of the
 * archive, the BreadcrumbList SEOPress prints on the same page, and, as its
 * main entity, an ItemList of the items shown on the current page of the
 * archive. On page 2 and later, the positions follow on from the previous
 * pages.
 *
 * The page is identified by its canonical URL, as the Article schema and the
 * last breadcrumb identify a page. The breadcrumb is referenced by the `@id`
 * the BreadcrumbList carries, `<canonical>#breadcrumb`, so both nodes describe
 * the same page without being printed in one block.
 *
 * Post type archives and the other archives are not term archives: nothing is
 * printed there.
 *
 * @see https://schema.org/CollectionPage
 *
 * @since 10.5.0
 */
abstract class CollectionPage {
	/**
	 * The schema type, as stored in `_seopress_pro_rich_snippets_type`.
	 */
	const TYPE = 'collection_page';

	/**
	 * Whether a published Collection page schema applies to an archive.
	 *
	 * @param array $archive The archive, as returned by SchemaView::currentArchive().
	 *
	 * @return bool False on an archive that is not a term archive.
	 */
	public static function appliesTo( array $archive ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		if ( ! isset( $archive['term'] ) || ! $archive['term'] instanceof \WP_Term ) {
			return false;
		}

		$query = new \WP_Query(
			array(
				'post_type'      => 'seopress_schemas',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => '_seopress_pro_rich_snippets_type', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Few schema posts, only on term archives.
				'meta_value'     => self::TYPE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Few schema posts, only on term archives.
			)
		);

		// The IDs query does not load the meta: read the rules of every schema
		// in one query rather than one per schema.
		update_meta_cache( 'post', $query->posts );

		foreach ( $query->posts as $schema_id ) {
			$rules = get_post_meta( $schema_id, '_seopress_pro_rich_snippets_rules', true );

			// A rule stored as a bare post type predates the View rule: single posts only.
			if ( ! is_array( $rules ) ) {
				continue;
			}

			foreach ( $rules as $group ) {
				if ( is_array( $group ) && SchemaView::groupMatchesArchive( $group, $archive ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The CollectionPage of a term archive.
	 *
	 * @param \WP_Term   $term        The term of the archive.
	 * @param \WP_Post[] $posts       The posts listed on the current page, in their order.
	 * @param int        $offset      How many items the previous pages of the archive list.
	 * @param string     $canonical   The canonical URL of the current page.
	 * @param string     $description The description of the archive, empty for none.
	 * @param bool       $breadcrumb  Whether the page carries the SEOPress BreadcrumbList.
	 * @param string     $main_list   The `@id` of an ItemList of the same items
	 *                                printed on the page, such as the Course list.
	 *                                Empty to list the items here.
	 *
	 * @return array
	 */
	public static function build( \WP_Term $term, array $posts, $offset, $canonical, $description, $breadcrumb, $main_list = '' ) {
		$json = array(
			'@context' => 'https://schema.org',
			'@type'    => 'CollectionPage',
		);

		if ( '' !== $canonical ) {
			$json['@id'] = $canonical;
			$json['url'] = $canonical;
		}

		$json['name'] = wp_strip_all_tags( $term->name, true );

		$description = wp_strip_all_tags( (string) $description, true );
		if ( '' !== $description ) {
			$json['description'] = $description;
		}

		if ( $breadcrumb && '' !== $canonical ) {
			$json['breadcrumb'] = array( '@id' => $canonical . '#breadcrumb' );
		}

		if ( '' !== (string) $main_list ) {
			$json['mainEntity'] = array( '@id' => (string) $main_list );

			return $json;
		}

		$items = self::items( $posts, $offset );
		if ( ! empty( $items ) ) {
			$json['mainEntity'] = array(
				'@type'           => 'ItemList',
				'itemListElement' => $items,
			);
		}

		return $json;
	}

	/**
	 * The ListItem entries of the posts a page lists.
	 *
	 * @param \WP_Post[] $posts  The posts listed, in their order on the page.
	 * @param int        $offset How many items the previous pages list.
	 *
	 * @return array[]
	 */
	public static function items( array $posts, $offset ) {
		$items    = array();
		$position = max( 0, (int) $offset );
		$seen     = array();

		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post || isset( $seen[ $post->ID ] ) || ! is_post_publicly_viewable( $post ) ) {
				continue;
			}

			$url = CourseList::url( $post );

			if ( '' === $url ) {
				continue;
			}

			$seen[ $post->ID ] = true;

			$items[] = array(
				'@type'    => 'ListItem',
				'position' => ++$position,
				'name'     => wp_strip_all_tags( get_the_title( $post ), true ),
				'url'      => $url,
			);
		}

		return $items;
	}

	/**
	 * How many items the pages before the current one list, in the main query.
	 *
	 * @return int 0 on the first page, or when the archive lists everything on one page.
	 */
	public static function offset() {
		$query = isset( $GLOBALS['wp_the_query'] ) ? $GLOBALS['wp_the_query'] : null;

		if ( ! $query instanceof \WP_Query ) {
			return 0;
		}

		// An explicit offset replaces the pagination in WP_Query.
		if ( '' !== $query->get( 'offset' ) && null !== $query->get( 'offset' ) ) {
			return max( 0, (int) $query->get( 'offset' ) );
		}

		$per_page = (int) $query->get( 'posts_per_page' );
		$paged    = max( 1, (int) $query->get( 'paged' ) );

		if ( $per_page <= 0 ) {
			return 0;
		}

		return ( $paged - 1 ) * $per_page;
	}

	/**
	 * The description of the current term archive: the meta description
	 * SEOPress prints on the page, else the description of the term.
	 *
	 * @param \WP_Term $term The term of the archive.
	 *
	 * @return string
	 */
	public static function description( \WP_Term $term ) {
		// Defined by the free plugin when its Titles & Metas module is on.
		if ( function_exists( 'seopress_titles_the_description_content' ) ) {
			$description = trim( (string) seopress_titles_the_description_content() );

			if ( '' !== $description ) {
				return $description;
			}
		}

		return trim( (string) $term->description );
	}
}
