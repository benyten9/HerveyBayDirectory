<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Canonical.php';

/**
 * Print the automatic Course list schema of an archive.
 *
 * Printed once, whatever the number of Course list schemas whose rules apply to
 * the archive: they would all list the same courses.
 *
 * The list is identified as `<canonical>#itemlist`, so a Collection page of the
 * same archive can name it as its main entity instead of listing the courses a
 * second time.
 *
 * @since 10.5.0
 *
 * @param array $archive The archive, as returned by SchemaView::currentArchive().
 *
 * @return array|null The ItemList printed, null when nothing was printed.
 */
function seopress_automatic_rich_snippets_course_list_option( $archive ) {
	$json = \SEOPressPro\Helpers\Schemas\CourseList::forArchive( $archive, \SEOPressPro\Helpers\Schemas\CourseList::listedPosts() );

	if ( null === $json ) {
		return null;
	}

	$canonical = seopress_schema_current_canonical();
	if ( is_string( $canonical ) && '' !== $canonical ) {
		// After @context and @type.
		$json = array_slice( $json, 0, 2, true ) + array( '@id' => $canonical . '#itemlist' ) + $json;
	}

	$json = apply_filters( 'seopress_schemas_auto_course_list_json', $json );
	$html = apply_filters( 'seopress_schemas_auto_course_list_html', '<script type="application/ld+json">' . seopress_pro_json_ld_encode( $json ) . '</script>' . "\n" );

	echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD encoded above; HTML filter is for trusted integrations.

	return is_array( $json ) && is_string( $html ) && '' !== trim( $html ) ? $json : null;
}
