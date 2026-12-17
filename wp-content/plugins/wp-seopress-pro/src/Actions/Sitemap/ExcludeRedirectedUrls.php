<?php

namespace SEOPressPro\Actions\Sitemap;

defined( 'ABSPATH' ) || exit;

use SEOPress\Core\Hooks\ExecuteHooksFrontend;

/**
 * Leave out of the XML sitemaps the URLs a redirection answers.
 *
 * Opt-in, from XML Sitemap > General. A post still published behind a 301 or
 * a 410 used to stay in its sitemap. See RedirectedSitemapUrls for the
 * matching rules, and #1862.
 *
 * @since 10.5.0
 */
class ExcludeRedirectedUrls implements ExecuteHooksFrontend {

	/**
	 * @since 10.5.0
	 *
	 * @return void
	 */
	public function hooks() {
		// The query filter runs once per sitemap, right before its loop: the
		// place to drop what an earlier sitemap of the same process loaded.
		add_filter( 'seopress_sitemaps_single_query', array( $this, 'resetLookup' ), 10, 1 );

		// After the free plugin's own exclusions (noindex, canonical, WPML), at
		// 10, which may already have dropped the entry.
		add_filter( 'seopress_sitemaps_single_url', array( $this, 'filterUrl' ), 20, 2 );
	}

	/**
	 * Whether the exclusion applies.
	 *
	 * Redirections only fire with the Redirections / 404 module on, so with it
	 * off nothing is redirected and nothing is left out.
	 *
	 * @return bool
	 */
	protected function isEnabled() {
		if ( '1' !== seopress_pro_get_service( 'SitemapOptionPro' )->getSitemapExcludeRedirected() ) {
			return false;
		}

		return function_exists( 'seopress_get_toggle_option' ) && '1' === seopress_get_toggle_option( '404' );
	}

	/**
	 * @since 10.5.0
	 *
	 * @param array $args WP_Query arguments of the sitemap.
	 *
	 * @return array Unchanged.
	 */
	public function resetLookup( $args ) {
		seopress_pro_get_service( 'RedirectedSitemapUrls' )->reset();

		return $args;
	}

	/**
	 * @since 10.5.0
	 *
	 * @param array|null $url  Sitemap entry: `loc`, `mod`, `images`.
	 * @param \WP_Post   $post The post it stands for.
	 *
	 * @return array|null The entry, or null to leave it out.
	 */
	public function filterUrl( $url, $post ) {
		if ( ! is_array( $url ) || empty( $url['loc'] ) || ! $this->isEnabled() ) {
			return $url;
		}

		$loc = htmlspecialchars_decode( (string) $url['loc'], ENT_QUOTES | ENT_HTML401 );

		if ( seopress_pro_get_service( 'RedirectedSitemapUrls' )->isRedirected( $loc ) ) {
			return null;
		}

		return $url;
	}
}
