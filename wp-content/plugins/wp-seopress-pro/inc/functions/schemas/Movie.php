<?php

defined( 'ABSPATH' ) || exit;

/**
 * Print an automatic Movie schema.
 *
 * @since 10.5.0
 *
 * @param array $schema_datas The resolved fields.
 */
function seopress_automatic_rich_snippets_movie_option( $schema_datas ) {
	$json = \SEOPressPro\Helpers\Schemas\Movie::normalize( \SEOPressPro\Helpers\Schemas\Movie::build( $schema_datas ) );

	// Google needs at least a name to read the node as a movie.
	if ( empty( $json['name'] ) ) {
		return;
	}

	$json = apply_filters( 'seopress_schemas_auto_movie_json', $json );
	$html = '<script type="application/ld+json">' . seopress_pro_json_ld_encode( $json ) . '</script>' . "\n";
	echo apply_filters( 'seopress_schemas_auto_movie_html', $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD encoded above; HTML filter is for trusted integrations.
}
