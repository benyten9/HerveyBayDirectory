<?php

defined( 'ABSPATH' ) || exit;

/**
 * Print an automatic Carousel schema.
 *
 * @since 10.5.0
 *
 * @param array $schema_datas The resolved fields.
 */
function seopress_automatic_rich_snippets_carousel_option( $schema_datas ) {
	$json = \SEOPressPro\Helpers\Schemas\Carousel::normalize( \SEOPressPro\Helpers\Schemas\Carousel::build( $schema_datas ) );

	if ( null === $json ) {
		return;
	}

	$json = apply_filters( 'seopress_schemas_auto_carousel_json', $json );
	$html = '<script type="application/ld+json">' . seopress_pro_json_ld_encode( $json ) . '</script>' . "\n";
	echo apply_filters( 'seopress_schemas_auto_carousel_html', $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD encoded above; HTML filter is for trusted integrations.
}
