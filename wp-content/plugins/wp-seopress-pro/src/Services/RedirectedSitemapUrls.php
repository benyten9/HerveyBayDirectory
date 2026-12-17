<?php

namespace SEOPressPro\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Which sitemap URLs a visitor would never see, because a redirection answers
 * them first.
 *
 * A redirection and the content it redirects away from do not know about each
 * other: the redirection is a `seopress_404` entry whose title carries the old
 * path, and the XML sitemap lists published posts. A post still published
 * behind a 301 or a 410 therefore stayed in the sitemap, and search engines
 * were handed URLs the site itself tells them not to use. See #1862.
 *
 * The answer has to agree with the front-end matcher,
 * `seopress_301_do_redirect()`, on every URL, so the rules below are that
 * matcher's rules:
 *
 * - an exact origin is compared with the request path with and without its
 *   trailing slash, both with and without the install path
 *   (`seopress_pro_origin_path_variants()`), case-insensitively like the
 *   `post_title = %s` comparison the matcher runs in MySQL;
 * - regex redirections are tried after that, through
 *   `Redirection::match_regex_candidates()`, in the matcher's scan order, and
 *   only the first one that matches counts, as on the front end;
 * - the redirection must be enabled and apply to logged-out visitors, since
 *   that is how a crawler requests the page, whoever is viewing the sitemap;
 * - a 410 or a 451 always answers, a 301, 302 or 307 only when it has a
 *   destination: without one the matcher lets the page through.
 *
 * Cost: a sitemap holds up to a thousand entries and a site can hold tens of
 * thousands of redirections, so one query per entry is not an option. All the
 * enabled redirections are read in one query, the exact ones go into a hash
 * keyed by path, and only the regex ones, usually a handful, are evaluated per
 * entry. The query count does not depend on the number of entries.
 *
 * Not covered: the language variants the matcher builds for WPML and Weglot
 * (an origin stored without the language directory of a translated URL), a
 * redirection on the homepage, and URLs carrying a query string (plain
 * permalinks). Those URLs are left in the sitemap, as before.
 *
 * @since 10.5.0
 */
class RedirectedSitemapUrls {

	/**
	 * Exact origins that answer, keyed by lowercased origin.
	 *
	 * @var array<string, true>|null Null until loaded.
	 */
	protected $exact = null;

	/**
	 * Regex redirections a logged-out visitor is matched against, in scan
	 * order. Each item carries `post_title` (the pattern) and `answers`.
	 *
	 * @var object[]
	 */
	protected $regex = array();

	/**
	 * Forget what was loaded, so the next lookup reads the redirections again.
	 *
	 * Called before each sitemap is rendered. The service lives as long as the
	 * process, which is one request on a normal site but not under WP-CLI or a
	 * test run.
	 *
	 * @return void
	 */
	public function reset() {
		$this->exact = null;
		$this->regex = array();
	}

	/**
	 * Whether a request for this URL is answered by a redirection.
	 *
	 * @param string $url Absolute URL, decoded, as a sitemap `<loc>` carries it
	 *                    once its HTML entities are decoded.
	 *
	 * @return bool
	 */
	public function isRedirected( $url ) {
		$path = $this->requestPath( $url );

		if ( null === $path ) {
			return false;
		}

		$this->load();

		$variants = seopress_pro_origin_path_variants( $path );

		foreach ( $variants as $variant ) {
			foreach ( array( untrailingslashit( $variant ), trailingslashit( $variant ) ) as $key ) {
				if ( isset( $this->exact[ $this->key( $key ) ] ) ) {
					return true;
				}
			}
		}

		if ( empty( $this->regex ) ) {
			return false;
		}

		// The shapes getCurrentUrl() hands the regex matcher: a leading slash
		// and no trailing one, since `$wp->request` never ends with a slash.
		// match_regex_candidates() adds the flipped slash itself.
		$candidates = array();
		foreach ( $variants as $variant ) {
			$candidates[] = '/' . untrailingslashit( $variant );
		}

		$match = seopress_pro_get_service( 'Redirection' )->match_regex_candidates(
			array( array_values( array_unique( $candidates ) ) ),
			$this->regex
		);

		return null !== $match && ! empty( $match['redirection']->answers );
	}

	/**
	 * The path a visitor requests for this URL, without its leading slash.
	 *
	 * Taken apart as text, not with parse_url(): the URL is already decoded,
	 * and parse_url() turns every C1 byte into an underscore, which destroys
	 * every non-Latin path. See seopress_pro_redirection_origin_path().
	 *
	 * @param string $url Absolute URL, decoded.
	 *
	 * @return string|null Null for a URL this class does not judge.
	 */
	protected function requestPath( $url ) {
		$url = (string) $url;

		if ( '' === $url || false !== strpos( $url, '?' ) ) {
			return null;
		}

		$path = trim( seopress_pro_redirection_origin_path( $url ), '/' );

		if ( '' === $path ) {
			return null;
		}

		// The path the matcher compares, `$wp->request`, has the install path
		// stripped. seopress_pro_origin_path_variants() puts it back as the
		// second shape.
		$path = trim( seopress_pro_strip_home_path( $path ), '/' );

		return '' === $path ? null : $path;
	}

	/**
	 * Lookup key for an origin: MySQL compares `post_title` case-insensitively.
	 *
	 * @param string $origin Origin or candidate.
	 *
	 * @return string
	 */
	protected function key( $origin ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $origin, 'UTF-8' ) : strtolower( $origin );
	}

	/**
	 * Read every enabled redirection once.
	 *
	 * @return void
	 */
	protected function load() {
		if ( null !== $this->exact ) {
			return;
		}

		$this->exact = array();
		$this->regex = array();

		global $wpdb;

		// One row per redirection. The meta are joined rather than primed
		// with update_meta_cache(): on a site with tens of thousands of
		// redirections that would load every meta of every one of them, when
		// four values are needed. Ordered like get_posts() orders
		// Redirection::getRegexRedirections(), so the first regex to match is
		// the one the front end picks.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once per sitemap, see reset().
			"SELECT p.ID, p.post_title,
				ls.meta_value AS logged_status,
				ty.meta_value AS type,
				va.meta_value AS destination,
				rx.meta_value AS is_regex
			FROM {$wpdb->posts} AS p
			INNER JOIN {$wpdb->postmeta} AS en
				ON ( en.post_id = p.ID AND en.meta_key = '_seopress_redirections_enabled' AND en.meta_value = 'yes' )
			LEFT JOIN {$wpdb->postmeta} AS ls
				ON ( ls.post_id = p.ID AND ls.meta_key = '_seopress_redirections_logged_status' )
			LEFT JOIN {$wpdb->postmeta} AS ty
				ON ( ty.post_id = p.ID AND ty.meta_key = '_seopress_redirections_type' )
			LEFT JOIN {$wpdb->postmeta} AS va
				ON ( va.post_id = p.ID AND va.meta_key = '_seopress_redirections_value' )
			LEFT JOIN {$wpdb->postmeta} AS rx
				ON ( rx.post_id = p.ID AND rx.meta_key = '_seopress_redirections_enabled_regex' )
			WHERE p.post_type = 'seopress_404'
			AND p.post_status = 'publish'
			ORDER BY p.post_date DESC, p.ID DESC"
		);

		if ( empty( $rows ) ) {
			return;
		}

		$seen = array();

		foreach ( $rows as $row ) {
			// A meta stored twice multiplies the joined rows.
			if ( isset( $seen[ $row->ID ] ) ) {
				continue;
			}
			$seen[ $row->ID ] = true;

			$logged_status = (string) $row->logged_status;
			$answers       = in_array( (string) $row->type, array( '410', '451' ), true ) || '' !== (string) $row->destination;

			// handleRedirectionWithId() lets a missing status through, but the
			// regex query requires one. Only logged-in rules are out of both.
			if ( 'only_logged_in' === $logged_status ) {
				continue;
			}

			if ( $answers && '' !== trim( (string) $row->post_title ) ) {
				$this->exact[ $this->key( (string) $row->post_title ) ] = true;
			}

			if ( 'yes' === $row->is_regex && in_array( $logged_status, array( 'both', 'only_not_logged_in' ), true ) ) {
				$this->regex[] = (object) array(
					'ID'         => (int) $row->ID,
					'post_title' => (string) $row->post_title,
					'answers'    => $answers,
				);
			}
		}
	}
}
