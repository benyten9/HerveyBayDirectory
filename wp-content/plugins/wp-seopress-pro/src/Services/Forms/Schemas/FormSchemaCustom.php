<?php

namespace SEOPressPro\Services\Forms\Schemas;

defined( 'ABSPATH' ) || exit;

use SEOPressPro\Core\FormApi;

class FormSchemaCustom extends FormApi {
	protected function getTypeByField( $field ) {
		switch ( $field ) {
			case '_seopress_pro_rich_snippets_custom':
				return 'textarea';
		}
	}

	protected function getLabelByField( $field ) {
		switch ( $field ) {
			case '_seopress_pro_rich_snippets_custom':
				return __( 'Custom schema', 'wp-seopress-pro' );
		}
	}

	protected function getPlaceholderByField( $field ) {
		switch ( $field ) {
			case '_seopress_pro_rich_snippets_custom':
				// phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- example.com URL inside a JSON-LD sample used as a textarea placeholder, nothing is ever fetched from it.
				return __(
					'e.g. <script type="application/ld+json">{
                    "@context": "https://schema.org/",
                    "@type": "Review",
                    "itemReviewed": {
                    "@type": "Restaurant",
                    "image": "http://www.example.com/seafood-restaurant.jpg",
                    "name": "Legal Seafood",
                    "servesCuisine": "Seafood",
                    "telephone": "1234567",
                    "address" :{
                        "@type": "PostalAddress",
                        "streetAddress": "123 William St",
                        "addressLocality": "New York",
                        "addressRegion": "NY",
                        "postalCode": "10038",
                        "addressCountry": "US"
                    }
                    },
                    "reviewRating": {
                    "@type": "Rating",
                    "ratingValue": "4"
                    },
                    "name": "A good seafood place.",
                    "author": {
                    "@type": "Person",
                    "name": "Bob Smith"
                    },
                    "reviewBody": "The seafood is great.",
                    "publisher": {
                    "@type": "Organization",
                    "name": "Washington Times"
                    }
                }</script>',
					'wp-seopress-pro'
				);
				// phpcs:enable PluginCheck.CodeAnalysis.Offloading.OffloadedContent
		}
	}

	protected function getDescriptionByField( $field ) {
		switch ( $field ) {
			case '_seopress_pro_rich_snippets_custom':
				// Validation message container (hidden by default, shown by JS if validation fails)
				$html  = '<div class="seopress-notice is-error seopress-custom-schema-validation" style="margin-top: 10px; display: none;">';
				$html .= '<p>';
				$html .= wp_kses_post( __( '<strong>Error:</strong> Your custom schema is missing the required <code>&lt;script type="application/ld+json"&gt;</code> and/or <code>&lt;/script&gt;</code> tags. Please add them to prevent the schema from displaying as visible text on your page.', 'wp-seopress-pro' ) );
				$html .= '</p>';
				$html .= '</div>';

				// Only add the dynamic variables link if docs are available
				$docs = function_exists( 'seopress_get_docs_links' ) ? seopress_get_docs_links() : array();
				if ( isset( $docs['schemas']['dynamic'] ) ) {
					// Core's own external link: the text, then the small
					// arrow after it. A 24px icon in front of a full-width
					// underlined line is nothing wp-admin draws.
					$html .= '<p class="description">';
					$html .= '<a class="components-external-link" href="' . esc_url( $docs['schemas']['dynamic'] ) . '" target="_blank" rel="external noreferrer noopener">';
					$html .= esc_html__( 'You can use dynamic variables in your schema.', 'wp-seopress-pro' );
					$html .= '<span class="components-external-link__icon" aria-hidden="true">&#8599;</span>';
					// Hidden the way core's VisuallyHidden hides it, inline:
					// `components-visually-hidden` has no rule in core's
					// stylesheet, and the text showed.
					$html .= '<span style="border:0;clip:rect(1px,1px,1px,1px);clip-path:inset(50%);height:1px;margin:-1px;overflow:hidden;padding:0;position:absolute;width:1px;word-wrap:normal;">' . esc_html__( '(opens in a new tab)', 'wp-seopress-pro' ) . '</span>';
					$html .= '</a>';
					$html .= '</p>';
				}

				return $html;
		}
	}

	protected function getDetails( $postId = null ) {
		return array(
			array(
				'key'   => '_seopress_pro_rich_snippets_custom',
				'class' => 'seopress-textarea-extra-high-size',
			),
		);
	}
}
