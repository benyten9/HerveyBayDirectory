<?php

namespace SEOPressPro\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The dashboard feature behind each page White Label can hide.
 *
 * Hiding a page from the SEO menu also adds `__return_false` to the
 * `seopress_remove_feature_*` filter named here, so its card leaves the
 * dashboard with it.
 *
 * @since {VERSION}
 */
class WhiteLabelFeatures {

	/**
	 * Menu slug => end of the `seopress_remove_feature_*` filter name, or a
	 * list of them.
	 *
	 * @var array<string,string|string[]>
	 */
	const MENU_PAGES = array(
		'seopress-titles'                 => 'titles',
		'seopress-xml-sitemap'            => 'xml_sitemap',
		'seopress-social'                 => 'social',
		'seopress-google-analytics'       => 'google_analytics',
		'seopress-advanced'               => 'advanced',
		'seopress-import-export'          => 'tools',
		'seopress-pro-page'               => array(
			'woocommerce',
			'edd',
			'local_business',
			'dublin_core',
			'breadcrumbs',
			'schemas',
			'page_speed',
			'robots',
			'news',
			'rewrite',
			'htaccess',
			'rss',
			'redirects',
		),
		'edit.php?post_type=seopress_404' => 'redirects',
		'edit.php?post_type=seopress_schemas' => 'schemas',
		'seopress-broken-links'           => 'bot',
		'seopress-links-graph'            => 'links_graph',
		'seopress-redirections'           => 'redirects',
		'edit.php?post_type=seopress_bot' => 'bot',
		'seopress-schemas'                => 'schemas',
		'seopress-bot-batch'              => 'bot',
		'seopress-license'                => 'license',
	);
}
