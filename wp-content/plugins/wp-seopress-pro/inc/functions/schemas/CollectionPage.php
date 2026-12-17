<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Canonical.php';

/**
 * Print the automatic Collection page schema of a term archive.
 *
 * Printed once, whatever the number of Collection page schemas whose rules
 * apply to the archive: they would all describe the same page.
 *
 * @since 10.5.0
 *
 * @param array      $archive     The archive, as returned by SchemaView::currentArchive().
 * @param array|null $course_list The Course list printed on the archive, if any.
 */
function seopress_automatic_rich_snippets_collection_page_option( $archive, $course_list = null ) {
	if ( ! \SEOPressPro\Helpers\Schemas\CollectionPage::appliesTo( $archive ) ) {
		return;
	}

	$term = $archive['term'];

	/**
	 * The posts the ItemList of a term archive lists.
	 *
	 * The posts of the main query by default. A page builder that renders the
	 * archive with a query loop of its own can hand its posts here.
	 *
	 * @since 10.5.0
	 *
	 * @param WP_Post[] $posts The posts listed on the current page, in their order.
	 * @param WP_Term   $term  The term of the archive.
	 */
	$posts = apply_filters( 'seopress_schemas_auto_collection_page_posts', \SEOPressPro\Helpers\Schemas\CourseList::listedPosts(), $term );

	/**
	 * How many items the pages before the current one list, the first position
	 * of the ItemList minus one.
	 *
	 * @since 10.5.0
	 *
	 * @param int     $offset The offset, from the pagination of the main query.
	 * @param WP_Term $term   The term of the archive.
	 */
	$offset = (int) apply_filters( 'seopress_schemas_auto_collection_page_offset', \SEOPressPro\Helpers\Schemas\CollectionPage::offset(), $term );

	$canonical = seopress_schema_current_canonical();
	$canonical = is_string( $canonical ) ? $canonical : '';

	// The BreadcrumbList is printed only with the Breadcrumbs module on and its
	// JSON-LD option checked, and carries `<canonical>#breadcrumb` only in its
	// current markup. The toggle is read as the loader in options.php reads it:
	// older settings store it as the integer 1.
	$breadcrumb = '1' === (string) seopress_get_toggle_option( 'breadcrumbs' )
		&& '1' === seopress_pro_get_service( 'OptionPro' )->getBreadcrumbsJsonEnable()
		&& false === apply_filters( 'seopress_breadcrumbs_old_markup', false );

	// A Course list printed on the same archive already lists these items:
	// the page names it as its main entity rather than listing them twice.
	$posts     = is_array( $posts ) ? $posts : array();
	$main_list = '';
	if ( is_array( $course_list ) && isset( $course_list['@id'] ) && is_string( $course_list['@id'] ) && wp_list_pluck( $posts, 'ID' ) === wp_list_pluck( \SEOPressPro\Helpers\Schemas\CourseList::listedPosts(), 'ID' ) ) {
		$main_list = $course_list['@id'];
	}

	$json = \SEOPressPro\Helpers\Schemas\CollectionPage::build(
		$term,
		$posts,
		$offset,
		$canonical,
		\SEOPressPro\Helpers\Schemas\CollectionPage::description( $term ),
		$breadcrumb,
		$main_list
	);

	/**
	 * The JSON-LD of a term archive.
	 *
	 * Return an `@graph` here to print other nodes of your own in the same
	 * block. Do not add the BreadcrumbList or the Course list: SEOPress prints
	 * them in their own blocks, and the CollectionPage references them by their
	 * `@id`, so a copy here would print the same node twice.
	 *
	 * @since 10.5.0
	 *
	 * @param array   $json The CollectionPage.
	 * @param WP_Term $term The term of the archive.
	 */
	$json = apply_filters( 'seopress_schemas_auto_collection_page_json', $json, $term );

	if ( empty( $json ) ) {
		return;
	}

	$html = '<script type="application/ld+json">' . seopress_pro_json_ld_encode( $json ) . '</script>' . "\n";

	/**
	 * The HTML printed for the CollectionPage of a term archive.
	 *
	 * @since 10.5.0
	 *
	 * @param string  $html The script tag holding the JSON-LD.
	 * @param WP_Term $term The term of the archive.
	 */
	echo apply_filters( 'seopress_schemas_auto_collection_page_html', $html, $term ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD encoded above; HTML filter is for trusted integrations.
}
