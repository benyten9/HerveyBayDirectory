<?php // phpcs:ignore
/**
 * SEOPress PRO Redirections functions.
 *
 * @package SEOPress PRO
 * @subpackage Redirections
 */
defined( 'ABSPATH' ) || exit( 'Please don&rsquo;t call the plugin directly. Thanks :)' );

/**
 * Reduce a hostname, typed in the settings or sent by a browser, to a form two
 * of them can be compared in.
 *
 * Lowercased, without port and without the trailing dot of a fully qualified
 * name. A line pasted as a URL (`https://old.example.com/`) keeps its host only,
 * and an internationalized name is converted to the ASCII form browsers send in
 * the Host header when the intl extension is there to do it.
 *
 * @since 10.5.0
 *
 * @param string $host Hostname, `host:port`, or a URL.
 *
 * @return string Normalized hostname, empty when nothing usable is left.
 */
function seopress_pro_normalize_host( $host ) {
	// Not strtolower(): before PHP 8.2 it follows LC_CTYPE, and can change single
	// bytes of a UTF-8 character. idn_to_ascii() lowercases the rest.
	$host = strtr( trim( (string) $host ), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );

	if ( '' === $host ) {
		return '';
	}

	if ( false !== strpos( $host, '/' ) ) {
		$url    = ( false === strpos( $host, '//' ) ) ? 'http://' . $host : $host;
		$parsed = wp_parse_url( $url, PHP_URL_HOST );
		$host   = is_string( $parsed ) ? $parsed : '';
	}

	if ( '' !== $host && '[' !== $host[0] && substr_count( $host, ':' ) > 1 ) {
		// A bare IPv6 address has no port. The Host header puts it in brackets.
		return filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '[' . $host . ']' : '';
	}

	if ( '' !== $host && '[' === $host[0] ) {
		// IPv6 literal: the port, if any, comes after the closing bracket.
		$end  = strpos( $host, ']' );
		$host = ( false === $end ) ? '' : substr( $host, 0, $end + 1 );
	} else {
		$colon = strrpos( $host, ':' );
		if ( false !== $colon ) {
			$host = substr( $host, 0, $colon );
		}
	}

	$host = rtrim( $host, '.' );

	if ( '' !== $host && preg_match( '/[^\x20-\x7e]/', $host ) && function_exists( 'idn_to_ascii' ) ) {
		$ascii = defined( 'INTL_IDNA_VARIANT_UTS46' ) ? idn_to_ascii( $host, 0, INTL_IDNA_VARIANT_UTS46 ) : idn_to_ascii( $host );
		if ( is_string( $ascii ) && '' !== $ascii ) {
			$host = strtolower( $ascii );
		}
	}

	return $host;
}

/**
 * The host one line of Site aliases stands for, if it can match a Host header.
 *
 * A line is a hostname, `host:port`, an IP address, or a URL pasted from the
 * address bar. A wildcard, a character no hostname has, or a URL with a path or
 * a query gives nothing: `old.com/shop` must not redirect the whole of
 * `old.com`.
 *
 * @since 10.5.0
 *
 * @param string $entry One line of the setting.
 *
 * @return string Normalized host, empty when the line can never match.
 */
function seopress_pro_site_alias_host( $entry ) {
	$entry = trim( (string) $entry );

	if ( '' === $entry || false !== strpos( $entry, '*' ) ) {
		return '';
	}

	if ( false !== strpos( $entry, '/' ) ) {
		$parts = wp_parse_url( false === strpos( $entry, '//' ) ? 'http://' . $entry : $entry );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}

		if ( isset( $parts['path'] ) && '' !== trim( $parts['path'], '/' ) ) {
			return '';
		}
	}

	$host = seopress_pro_normalize_host( $entry );

	if ( '' !== $host && '[' === $host[0] ) {
		return filter_var( substr( $host, 1, -1 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? $host : '';
	}

	return preg_match( '/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $host ) ? $host : '';
}

/**
 * The hostnames listed in Redirections > Site aliases.
 *
 * @since 10.5.0
 *
 * @return string[] Normalized hostnames, without duplicates.
 */
function seopress_pro_site_aliases() {
	$raw = seopress_pro_get_service( 'OptionPro' )->get404SiteAliases();

	if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
		return array();
	}

	$hosts = array_map( 'seopress_pro_site_alias_host', preg_split( '/[\s,]+/', $raw ) );

	return array_values( array_unique( array_filter( $hosts, 'strlen' ) ) );
}

/**
 * Hosts of the per-language domains set in WPML or Polylang.
 *
 * With one domain per language, each of them serves this site in its own
 * language. They are never treated as aliases, or a whole language would be
 * sent to the default domain.
 *
 * @since 10.5.0
 *
 * @return string[] Normalized hostnames.
 */
function seopress_pro_language_domain_hosts() {
	$urls = array();

	// WPML: negotiation type 2 is "a different domain per language".
	if ( 2 === (int) apply_filters( 'wpml_setting', 0, 'language_negotiation_type' ) ) {
		$domains = apply_filters( 'wpml_setting', array(), 'language_domains' );
		if ( is_array( $domains ) ) {
			$urls = array_merge( $urls, array_values( $domains ) );
		}
	}

	// Polylang: force_lang 3 is "a different domain per language".
	$polylang = get_option( 'polylang' );
	if ( is_array( $polylang ) && isset( $polylang['force_lang'] ) && 3 === (int) $polylang['force_lang'] && ! empty( $polylang['domains'] ) && is_array( $polylang['domains'] ) ) {
		$urls = array_merge( $urls, array_values( $polylang['domains'] ) );
	}

	$hosts = array();

	foreach ( $urls as $url ) {
		// WPML stores bare domains, Polylang full URLs.
		$host = is_string( $url ) ? seopress_pro_normalize_host( $url ) : '';
		if ( '' !== $host ) {
			$hosts[] = $host;
		}
	}

	return array_values( array_unique( $hosts ) );
}

/**
 * Headers sent with the redirect of a site alias.
 *
 * The redirect depends on the Host header, which a shared cache does not
 * always key on: behind a proxy that copies `X-Forwarded-Host` into the Host
 * the site sees, a cached redirect could reach the home host itself and loop.
 *
 * @since 10.5.0
 *
 * @return array<string, string> Header names and values.
 */
function seopress_pro_site_alias_redirect_headers() {
	return array(
		'Cache-Control' => 'no-store, private',
		'Vary'          => 'Host',
	);
}

/**
 * Where a request made on a site alias has to go, if anywhere.
 *
 * A site that moved to a new domain often keeps the old hostname pointing at
 * the same install. Every page then answers on both hosts with a 200, and
 * Search Console's Change of Address waits for path-preserving 301s that never
 * come. Redirections cannot produce them: the matcher rebuilds the current URL
 * from the home URL and never looks at the host the request came in on, so a
 * catch-all regex also fires on the new domain and loops.
 *
 * The answer is the same path and query on the home URL, for a request whose
 * Host header is one of the listed aliases. A request on the home host itself,
 * or on the domain of a language, never redirects, even when that host was
 * listed by mistake, so this cannot send a site to itself. Only GET and HEAD
 * requests are redirected: a browser resends a redirected POST as a GET and
 * the body is lost.
 *
 * The target is built from the `home` option, not from `home_url()`: a
 * multilingual plugin filters the latter per request (`/de/` on a German
 * page), and the language directory is already in the request path. The path
 * the site is installed under is taken off the request before joining, so a
 * site in `/blog` sends `/blog/about/` to `/blog/about/`, not
 * `/blog/blog/about/`.
 *
 * @since 10.5.0
 *
 * @return string|null Absolute URL on the home host, or null to carry on.
 */
function seopress_pro_site_alias_redirect_url() {
	if ( empty( $_SERVER['HTTP_HOST'] ) ) {
		return null;
	}

	if ( isset( $_SERVER['REQUEST_METHOD'] ) && ! in_array( strtoupper( (string) $_SERVER['REQUEST_METHOD'] ), array( 'GET', 'HEAD' ), true ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared with two fixed methods.
		return null;
	}

	$aliases = seopress_pro_site_aliases();

	if ( empty( $aliases ) ) {
		return null;
	}

	$request_host = seopress_pro_normalize_host( wp_unslash( $_SERVER['HTTP_HOST'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared, as a whole, against the hostnames the site owner saved.

	$home      = (string) get_option( 'home' );
	$home_host = seopress_pro_normalize_host( (string) wp_parse_url( $home, PHP_URL_HOST ) );

	if ( '' === $request_host || '' === $home_host || $request_host === $home_host ) {
		return null;
	}

	if ( ! in_array( $request_host, $aliases, true ) || in_array( $request_host, seopress_pro_language_domain_hosts(), true ) ) {
		return null;
	}

	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Kept raw so the path and query reach the new host exactly as requested; wp_redirect() sanitizes the Location.

	// Split by hand: parse_url() reads a request for `//evil.test/x` as a host.
	$parts = explode( '?', $request_uri, 2 );
	$path  = $parts[0];
	$query = isset( $parts[1] ) ? $parts[1] : '';

	// An absolute-form request target (`GET http://old.example.com/about/`).
	if ( preg_match( '#^[a-z][a-z0-9+.-]*://[^/]*(/.*)?$#i', $path, $matches ) ) {
		$path = isset( $matches[1] ) ? $matches[1] : '/';
	}

	$path = ltrim( seopress_pro_strip_home_path( '/' . ltrim( $path, '/' ) ), '/' );

	$target = untrailingslashit( $home ) . '/' . $path;

	if ( '' !== $query ) {
		$target .= '?' . $query;
	}

	/**
	 * Filter the URL a request made on a site alias is sent to.
	 *
	 * @since 10.5.0
	 *
	 * @param string|null $target       Absolute URL on the home host. Return null to serve the request as is.
	 * @param string      $request_host The alias the request came in on.
	 */
	return apply_filters( 'seopress_redirections_site_alias_url', $target, $request_host );
}

/**
 * Send a request made on a site alias to the same path on the home URL.
 *
 * @since 10.5.0
 *
 * @return void
 */
function seopress_pro_redirect_site_alias() {
	$target = seopress_pro_site_alias_redirect_url();

	if ( empty( $target ) ) {
		return;
	}

	if ( ! headers_sent() ) {
		foreach ( seopress_pro_site_alias_redirect_headers() as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}

	wp_redirect( $target, 301, 'SEOPress' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The host comes from the home option. wp_safe_redirect() checks against home_url(), which multilingual plugins filter per domain.
	exit;
}
// Before the free plugin's per-post, per-term and category redirects
// (priority 1): a relative target would otherwise send a visitor of the old
// domain through it once more.
add_action( 'template_redirect', 'seopress_pro_redirect_site_alias', 0 );

/**
 * Do redirect
 */
function seopress_301_do_redirect() {
	if ( is_admin() ) {
		return;
	}

	global $post;

	$home_url = home_url( seopress_pro_requested_path() );

	// WPML.
	if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
		$home_url = untrailingslashit( home_url( seopress_pro_requested_path() ) );
	}

	if ( ! isset( $_SERVER['QUERY_STRING'] ) ) {
		$_SERVER['QUERY_STRING'] = '';
	}

	// Parsed before being decoded: parse_url() turns every C1 byte into an
	// underscore, so decoding first destroyed the non-Latin characters this
	// path is then compared against. See seopress_pro_parse_url_decoded().
	$raw_current_url = add_query_arg( wp_unslash( $_SERVER['QUERY_STRING'] ), '', $home_url ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() strips percent-encoded sequences, which would corrupt the query string this URL is rebuilt from and matched against.
	$get_current_url = seopress_pro_parse_url_decoded( $raw_current_url );

	// Kept decoded and escaped exactly as before: this one is not compared
	// against anything, it is handed to handleRedirectionWithId() as `init_url`
	// and ends up in the Location header of a 410/451. Reordering the parse
	// must not change what those visitors receive.
	$get_init_current_url = htmlspecialchars( rawurldecode( $raw_current_url ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );

	// home_url() puts back the path the site is served from, which
	// WP::parse_request() had just stripped out of $wp->request. Origins are
	// stored without it, so on an install in a subdirectory the comparison was
	// `blog/tag/promo/` against `tag/promo/` and nothing ever matched.
	$home_path     = seopress_pro_home_path_segment();
	$has_home_path = false;

	if ( isset( $get_current_url['path'] ) ) {
		$path_as_requested       = $get_current_url['path'];
		$get_current_url['path'] = seopress_pro_strip_home_path( $path_as_requested );

		// An origin created by pasting a full URL keeps that prefix, so the
		// request has to be looked up under both shapes. See
		// seopress_pro_origin_path_variants().
		$has_home_path = ( $get_current_url['path'] !== $path_as_requested );
	}

	// WPML.
	if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
		add_filter( 'wpml_get_home_url', 'seopress_remove_wpml_home_url_filter', 20, 5 );
		$home_url2        = home_url( seopress_pro_requested_path() );
		$get_current_url2 = seopress_pro_parse_url_decoded( add_query_arg( wp_unslash( $_SERVER['QUERY_STRING'] ), '', $home_url2 ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() strips percent-encoded sequences, which would corrupt the query string this URL is rebuilt from and matched against.
		remove_filter( 'wpml_get_home_url', 'seopress_remove_wpml_home_url_filter', 20 );
	}

	// Weglot. Decoded like the others: the origin is stored decoded, so an
	// encoded path here could never match it either. Unslashed too: Weglot
	// builds its URL from REQUEST_URI as it is.
	if ( function_exists( 'weglot_get_current_full_url' ) ) {
		$get_current_url_weglot = seopress_pro_parse_url_decoded( wp_unslash( weglot_get_current_full_url() ) );
	}

	$uri               = '';
	$uri2              = '';
	$uri3              = '';
	$uri4              = '';
	$uri5              = '';
	$uri6              = '';
	$seopress_get_page = '';
	$if_exact_match    = true;

	// Path and Query.
	if ( isset( $get_current_url['path'] ) && ! empty( $get_current_url['path'] ) && isset( $get_current_url['query'] ) && ! empty( $get_current_url['query'] ) ) {
		$uri  = trailingslashit( $get_current_url['path'] ) . '?' . $get_current_url['query'];
		$uri2 = $get_current_url['path'] . '?' . $get_current_url['query'];

		$uri  = ltrim( $uri, '/' );
		$uri2 = ltrim( $uri2, '/' );

		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			if ( isset( $get_current_url2['path'] ) && ! empty( $get_current_url2['path'] ) && isset( $get_current_url2['query'] ) && ! empty( $get_current_url2['query'] ) ) {
				$uri3 = $get_current_url2['path'] . '?' . $get_current_url2['query'];
				$uri3 = ltrim( $uri3, '/' );
			}
		}

		if ( function_exists( 'weglot_get_current_full_url' ) ) {
			if ( isset( $get_current_url_weglot['path'] ) && ! empty( $get_current_url_weglot['path'] ) && isset( $get_current_url_weglot['query'] ) && ! empty( $get_current_url_weglot['query'] ) ) {
				$uri4 = $get_current_url_weglot['path'] . '?' . $get_current_url_weglot['query'];
				$uri4 = ltrim( $uri4, '/' );
			}
		}
	} elseif ( isset( $get_current_url['path'] ) && ! empty( $get_current_url['path'] ) && ! isset( $get_current_url['query'] ) ) { // Path only.
		$uri = $get_current_url['path'];
		$uri = ltrim( $uri, '/' );

		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			if ( isset( $get_current_url2['path'] ) && ! empty( $get_current_url2['path'] ) && ! isset( $get_current_url2['query'] ) ) {
				$uri3 = $get_current_url2['path'];
				$uri3 = ltrim( $uri3, '/' );
			}
		}

		if ( function_exists( 'weglot_get_current_full_url' ) ) {
			if ( isset( $get_current_url_weglot['path'] ) && ! empty( $get_current_url_weglot['path'] ) && ! isset( $get_current_url_weglot['query'] ) ) {
				$uri4 = $get_current_url_weglot['path'];
				$uri4 = ltrim( $uri4, '/' );
			}
		}
	} elseif ( isset( $get_current_url['query'] ) && ! empty( $get_current_url['query'] ) && ! isset( $get_current_url['path'] ) ) { // Query only.
		$uri = '?' . $get_current_url['query'];
		$uri = ltrim( $uri, '/' );

		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			if ( isset( $get_current_url2['query'] ) && ! empty( $get_current_url2['query'] ) && ! isset( $get_current_url2['path'] ) ) {
				$uri3 = '?' . $get_current_url2['query'];
				$uri3 = ltrim( $uri3, '/' );
			}
		}

		if ( function_exists( 'weglot_get_current_full_url' ) ) {
			if ( isset( $get_current_url_weglot['query'] ) && ! empty( $get_current_url_weglot['query'] ) && ! isset( $get_current_url_weglot['path'] ) ) {
				$uri4 = '?' . $get_current_url_weglot['query'];
				$uri4 = ltrim( $uri4, '/' );
			}
		}
	} elseif ( isset( $get_current_url['host'] ) ) { // Default - home.
		$uri = $get_current_url['host'];
	}

	// Necessary to allowed "&" in query.
	$uri  = htmlspecialchars_decode( $uri, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );
	$uri2 = htmlspecialchars_decode( $uri2, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );
	$uri3 = htmlspecialchars_decode( $uri3, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );
	$uri4 = htmlspecialchars_decode( $uri4, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );

	// The same request with the install path still on it. The prefix is put back
	// on the finished keys rather than rebuilt from the URL: the install path is
	// a prefix of the path, so it is a prefix of the key, query string included.
	if ( $has_home_path && '' !== $home_path ) {
		if ( '' !== $uri ) {
			$uri5 = $home_path . '/' . ltrim( $uri, '/' );
		}

		if ( '' !== $uri2 ) {
			$uri6 = $home_path . '/' . ltrim( $uri2, '/' );
		}
	}

	$page_uri = seopress_pro_get_service( 'Redirection' )->getPageByTitle( trailingslashit( $uri ), '', 'seopress_404' );

	$page_uri2 = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri2, '', 'seopress_404' );

	if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
		$page_uri4 = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri3, '', 'seopress_404' );
	}

	if ( function_exists( 'weglot_get_current_full_url' ) ) {
		$page_uri5 = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri4, '', 'seopress_404' );
	}

	$page_uri3 = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri, '', 'seopress_404' );

	$page_uri6 = '' !== $uri5 ? seopress_pro_get_service( 'Redirection' )->getPageByTitle( trailingslashit( $uri5 ), '', 'seopress_404' ) : false;
	$page_uri7 = '' !== $uri6 ? seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri6, '', 'seopress_404' ) : false;
	$page_uri8 = '' !== $uri5 ? seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri5, '', 'seopress_404' ) : false;

	// Find URL in Redirections post type --- EXACT MATCH.
	//
	// Both shapes of the requested path are tried before either fallback: those
	// two drop the language directory, and an origin stored with it therefore
	// lost to an unprefixed twin. A German `de/page` was answered by the French
	// rule `page` while its own rule sat right there. See #1756.
	//
	// The three branches at the end are the request with the install path still
	// on it, which is the shape a pasted or imported origin is stored under.
	// They come last so that nothing already matching can be diverted: they only
	// ever turn a 404 into a redirection the site owner did configure.
	// With trailing slash.
	if ( isset( $uri ) && '' != $uri && $page_uri ) {
		$seopress_get_page = $page_uri;
	} elseif ( isset( $uri2 ) && '' != $uri2 && $page_uri2 ) { // Without trailing slash.
		$seopress_get_page = $page_uri2;
	} elseif ( isset( $uri ) && '' != $uri && $page_uri3 ) { // Exactly as requested.
		$seopress_get_page = $page_uri3;
	} elseif ( defined( 'ICL_SITEPRESS_VERSION' ) && isset( $uri3 ) && '' != $uri3 && $page_uri4 ) { // Without language prefix (WPML).
		$seopress_get_page = $page_uri4;
	} elseif ( function_exists( 'weglot_get_current_full_url' ) && isset( $uri4 ) && '' != $uri4 && $page_uri5 ) { // Without language prefix (Weglot).
		$seopress_get_page = $page_uri5;
	} elseif ( '' !== $uri5 && $page_uri6 ) { // With the install path, trailing slash.
		$seopress_get_page = $page_uri6;
	} elseif ( '' !== $uri6 && $page_uri7 ) { // With the install path, no trailing slash.
		$seopress_get_page = $page_uri7;
	} elseif ( '' !== $uri5 && $page_uri8 ) { // With the install path, exactly as requested.
		$seopress_get_page = $page_uri8;
	} else { // Default.
		$seopress_get_page = $page_uri3;
	}

	// The request went through `index.php`, which WP::parse_request() removed
	// from `$wp->request`. An origin stored with it (`index.php?route=x`, the
	// shape of most legacy shop URLs) is looked up after the request as it
	// came, with its parameters, and without them only once every other origin
	// has been tried. See #1986.
	//
	// Each time, only when what was found before it would not redirect:
	// getPageByTitle() also returns a disabled rule or a 404 log entry, and the
	// 404 of `/index.php/foo` is logged as `foo`. That entry hid the
	// `index.php/foo` rule for good.
	//
	// Decoded like $uri above: seopress_pro_parse_url_decoded() escapes the
	// path too, and `l'ete` was looked up as `l&#039;ete`.
	$index_php_path  = '';
	$index_php_query = '';
	$through_index   = seopress_pro_request_is_through_index_php();
	if ( $through_index ) {
		$index_php_path  = isset( $get_current_url['path'] ) ? htmlspecialchars_decode( $get_current_url['path'], ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) : '';
		$index_php_query = ! empty( $get_current_url['query'] ) ? htmlspecialchars_decode( $get_current_url['query'], ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) : '';
	}

	if ( $through_index && ! seopress_pro_redirection_takes_request( $seopress_get_page, true ) ) {
		$index_php_page = seopress_pro_get_index_php_redirection( $index_php_path, $index_php_query, $has_home_path ? $home_path : '' );
		if ( seopress_pro_redirection_takes_request( $index_php_page, true ) ) {
			$seopress_get_page = $index_php_page;
		}
	}

	// Find URL in Redirections post type --- IGNORE ALL PARAMETERS.
	if ( empty( $seopress_get_page ) ) {
		$if_exact_match = false;

		// Not wp_parse_url(): these strings have already been decoded above, and
		// parse_url() is the exact call that turns every C1 byte into an
		// underscore. Feeding it a decoded URI here mangled `остров` back into
		// `о_ _ _ов` and this branch never matched a non-Latin origin, which is
		// the same defect seopress_pro_parse_url_decoded() fixes upstream.
		// Ignoring the parameters only means dropping the query string.
		$uri  = seopress_pro_strip_query_string( $uri );
		$uri2 = seopress_pro_strip_query_string( $uri2 );
		$uri3 = seopress_pro_strip_query_string( $uri3 );
		$uri4 = seopress_pro_strip_query_string( $uri4 );
		$uri5 = seopress_pro_strip_query_string( $uri5 );
		$uri6 = seopress_pro_strip_query_string( $uri6 );

		$uri  = ltrim( $uri, '/' );
		$uri2 = ltrim( $uri2, '/' );
		$uri3 = ltrim( $uri3, '/' );
		$uri4 = ltrim( $uri4, '/' );
		$uri5 = ltrim( $uri5, '/' );
		$uri6 = ltrim( $uri6, '/' );

		$page_uri  = seopress_pro_get_service( 'Redirection' )->getPageByTitle( trailingslashit( $uri ), '', 'seopress_404' );
		$page_uri2 = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri2, '', 'seopress_404' );

		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$page_uri4 = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri3, '', 'seopress_404' );
		}

		if ( function_exists( 'weglot_get_current_full_url' ) ) {
			$page_uri5 = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri4, '', 'seopress_404' );
		}

		$page_uri3 = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri, '', 'seopress_404' );

		$page_uri  = seopress_pro_get_service( 'Redirection' )->getPageByTitle( trailingslashit( $uri ), '', 'seopress_404' );
		$page_uri2 = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri2, '', 'seopress_404' );
		$page_uri3 = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri, '', 'seopress_404' );

		$page_uri6 = '' !== $uri5 ? seopress_pro_get_service( 'Redirection' )->getPageByTitle( trailingslashit( $uri5 ), '', 'seopress_404' ) : false;
		$page_uri7 = '' !== $uri6 ? seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri6, '', 'seopress_404' ) : false;
		$page_uri8 = '' !== $uri5 ? seopress_pro_get_service( 'Redirection' )->getPageByTitle( $uri5, '', 'seopress_404' ) : false;

		// With trailing slash.
		if ( isset( $uri ) && '' != $uri && $page_uri ) {
			$seopress_get_page = $page_uri;
		} elseif ( isset( $uri2 ) && '' != $uri2 && $page_uri2 ) { // Without trailing slash.
			$seopress_get_page = $page_uri2;
		} elseif ( isset( $uri ) && '' != $uri && $page_uri3 ) { // Exactly as requested.
			$seopress_get_page = $page_uri3;
		} elseif ( defined( 'ICL_SITEPRESS_VERSION' ) && isset( $uri3 ) && '' != $uri3 && $page_uri4 ) { // Without language prefix (WPML).
			$seopress_get_page = $page_uri4;
		} elseif ( function_exists( 'weglot_get_current_full_url' ) && isset( $uri4 ) && '' != $uri4 && $page_uri5 ) { // Without language prefix (Weglot).
			$seopress_get_page = $page_uri5;
		} elseif ( '' !== $uri5 && $page_uri6 ) { // With the install path, trailing slash.
			$seopress_get_page = $page_uri6;
		} elseif ( '' !== $uri6 && $page_uri7 ) { // With the install path, no trailing slash.
			$seopress_get_page = $page_uri7;
		} elseif ( '' !== $uri5 && $page_uri8 ) { // With the install path, exactly as requested.
			$seopress_get_page = $page_uri8;
		} else { // Default.
			$seopress_get_page = $page_uri3;
		}
	}

	// A slash is an explicit homepage origin. Keep existing matches (including
	// query-specific rules) first, and never fall back to empty stored titles.
	$is_homepage_path = ! isset( $get_current_url['path'] ) || '' === trim( $get_current_url['path'], '/' );
	if ( empty( $seopress_get_page ) && $is_homepage_path ) {
		$host         = isset( $get_current_url['host'] ) ? $get_current_url['host'] : '';
		$root_origins = '' !== $host ? array( $host . '/', $host, '/' ) : array( '/' );
		foreach ( $root_origins as $root_origin ) {
			$seopress_get_page = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $root_origin, '', 'seopress_404' );
			if ( $seopress_get_page ) {
				break;
			}
		}
		$if_exact_match = empty( $get_current_url['query'] );
	}

	// With `index.php`, without the parameters. Only when what was found so
	// far is nothing, or a redirection that handleRedirectionWithId() will
	// refuse because of the parameters: `/index.php?utm=1` was answered by a
	// `/` rule before #1986, and an `index.php` rule must not take it.
	if ( $through_index && '' !== $index_php_query && ! seopress_pro_redirection_takes_request( $seopress_get_page, $if_exact_match ) ) {
		$index_php_page = seopress_pro_get_index_php_redirection( $index_php_path, '', $has_home_path ? $home_path : '' );
		if ( $index_php_page ) {
			$seopress_get_page = $index_php_page;
			$if_exact_match    = false;
		}
	}

	do_action( 'seopress_before_redirect', $seopress_get_page );

	if ( ! isset( $seopress_get_page->ID ) ) {
		seopress_pro_get_service( 'Redirection' )->checkRegexRedirect();
		return;
	}

	if ( 'publish' !== get_post_status( $seopress_get_page->ID ) ) {
		seopress_pro_get_service( 'Redirection' )->checkRegexRedirect();
		return;
	}

	seopress_pro_get_service( 'Redirection' )->handleRedirectionWithId(
		$seopress_get_page->ID,
		array(
			'init_url'       => $get_init_current_url,
			'if_exact_match' => $if_exact_match,
		)
	);

	// If handleRedirectionWithId() returned without redirecting (e.g. the
	// matched post is a 404 log, or the redirection is disabled / does not
	// apply to the current logged-in status), fall through to regex check.
	seopress_pro_get_service( 'Redirection' )->checkRegexRedirect();
}
add_action( 'template_redirect', 'seopress_301_do_redirect', 1 );

/**
 * Find a redirection stored under the `index.php` form of the request.
 *
 * Tried in the forms the default matcher tries a request in, the same ones
 * the URL tester looks up, then again with the install path in front.
 *
 * @since 10.5.0
 *
 * @param string $path      Request path, without the install path.
 * @param string $query     Query string, decoded, or an empty string.
 * @param string $home_path Install path when the request carried it, else ''.
 *
 * @return WP_Post|false
 */
function seopress_pro_get_index_php_redirection( $path, $query, $home_path = '' ) {
	$base = seopress_pro_add_index_php( trim( (string) $path, '/' ) );

	if ( '' === $query ) {
		$candidates = array( $base . '/', $base );
	} else {
		$candidates = array( $base . '/?' . $query . '/', $base . '?' . $query, $base . '/?' . $query );
	}

	if ( '' !== $home_path ) {
		$prefixed = array();
		foreach ( $candidates as $candidate ) {
			$prefixed[] = $home_path . '/' . $candidate;
		}
		$candidates = array_merge( $candidates, $prefixed );
	}

	// In one go: on a site with `/index.php/%postname%/` permalinks, every
	// page view comes through here.
	return seopress_pro_get_service( 'Redirection' )->get_first_page_by_titles( $candidates );
}

/**
 * Whether handleRedirectionWithId() redirects the request with this post.
 *
 * getPageByTitle() also returns a post that never redirects: a 404 log entry,
 * a disabled or unpublished redirection, one restricted to the other logged-in
 * status, or one without a destination. A redirection found once the
 * parameters were dropped answers only when it does not require an exact
 * match of them.
 *
 * @since 10.5.0
 *
 * @param WP_Post|false|string $page           Post found, if any.
 * @param bool                 $if_exact_match Whether it was found with the parameters.
 *
 * @return bool
 */
function seopress_pro_redirection_takes_request( $page, $if_exact_match ) {
	if ( ! isset( $page->ID ) || 'publish' !== get_post_status( $page->ID ) ) {
		return false;
	}

	if ( ! get_post_meta( $page->ID, '_seopress_redirections_enabled', true ) ) {
		return false;
	}

	$logged_status = get_post_meta( $page->ID, '_seopress_redirections_logged_status', true );
	if ( ( 'only_logged_in' === $logged_status && ! is_user_logged_in() ) || ( 'only_not_logged_in' === $logged_status && is_user_logged_in() ) ) {
		return false;
	}

	$type = (string) get_post_meta( $page->ID, '_seopress_redirections_type', true );
	if ( '410' !== $type && '451' !== $type && '' === (string) get_post_meta( $page->ID, '_seopress_redirections_value', true ) ) {
		return false;
	}

	if ( $if_exact_match ) {
		return true;
	}

	$mode = (string) get_post_meta( $page->ID, '_seopress_redirections_param', true );

	return '' !== $mode && 'exact_match' !== $mode;
}

// Disable guess redirect URL for 404.
if ( seopress_pro_get_service( 'OptionPro' )->get404DisableGuessAutomaticRedirects() === '1' ) {
	add_filter( 'do_redirect_guess_404_permalink', '__return_false' );
}

/**
 * Create Redirection in Post Type.
 */
function seopress_404_create_redirect() {
	global $post;

	$raw_current_url = rawurldecode( add_query_arg( array(), seopress_pro_requested_path() ) );
	$get_current_url = htmlspecialchars( $raw_current_url, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );

	// A request the site makes to itself is not a visitor hitting a missing
	// page. Guarding here rather than at each caller means no call site can
	// reintroduce the loop by forgetting the check.
	if ( seopress_404_is_loopback_request() ) {
		return;
	}

	// Exclude URLs from cache and user-defined patterns.
	$match                = false;
	// `^purge/` covers the cache-purge endpoints that fed the loop above. The
	// anchor is what keeps it from swallowing an ordinary page: matching the
	// word anywhere in the request would also drop `blog/how-to-purge/`,
	// `tag/purge/` or `cache-purge/`, silently and for good. The purge
	// endpoint sits at the root of the install, so the start of the request
	// is where it belongs. A site serving it under a prefix, from a language
	// directory for instance, can add `^fr/purge/` to the exclusion list.
	$seopress_404_exclude = array( 'wp-content/cache', '^purge/' );
	$seopress_404_exclude = apply_filters( 'seopress_404_exclude', $seopress_404_exclude );

	foreach ( $seopress_404_exclude as $kw ) {
		$kw = trim( $kw );
		if ( empty( $kw ) ) {
			continue;
		}

		// Matched against the request as sent: the escaped copy turns `&` and
		// `'` into entities, which an expression would never match.
		$regex_match = seopress_404_exclude_regex_matches( $kw, $raw_current_url );

		if ( null !== $regex_match ) {
			// A line starting with `regex:`, read as a regular expression.
			if ( $regex_match ) {
				$match = true;
				break;
			}
		} elseif ( 0 === strpos( $kw, '.' ) ) {
			// Check if pattern starts with a dot (file extension like .js, .css).
			// Match file extension at end of URL.
			if ( substr( strtolower( $get_current_url ), -strlen( $kw ) ) === strtolower( $kw ) ) {
				$match = true;
				break;
			}
		} elseif ( 0 === strpos( $kw, '^' ) ) {
			// Match at the start of the request only. A leading slash is
			// tolerated, since `$wp->request` carries none and writing
			// `^/purge/` is the natural thing to type.
			$prefix = ltrim( substr( $kw, 1 ), '/' );

			// `strpos()` accepts an empty needle and answers 0, so a bare `^`
			// would exclude every request. It is not a pattern, skip it.
			if ( '' !== $prefix && 0 === strpos( $get_current_url, $prefix ) ) {
				$match = true;
				break;
			}
		} elseif ( false !== strpos( $get_current_url, $kw ) ) {
			// Match if URL contains the pattern anywhere.
			$match = true;
			break;
		}
	}

	// Get Current Time.
	$seopress_get_current_time = time();

	// Creating 404 error in seopress_404.
	if ( false === $match ) {
		$seopress_get_page = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $get_current_url, '', 'seopress_404' );

		// A redirection on this URL stores the unescaped path, which the
		// matcher compares. Without this lookup, a redirection that does not
		// answer got a second, escaped row next to it.
		if ( ! $seopress_get_page && $raw_current_url !== $get_current_url ) {
			$redirection = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $raw_current_url, '', 'seopress_404' );

			// Same casing only: below, any other title is inserted as a new row,
			// and that row must be the escaped path.
			if ( $redirection && $redirection->post_title === $raw_current_url ) {
				$seopress_get_page = $redirection;
				$get_current_url   = $raw_current_url;
			}
		}

		// Get Title.
		if ( '' != $seopress_get_page ) {
			$seopress_get_post_title = $seopress_get_page->post_title;
		} else {
			$seopress_get_post_title = '';
		}

		// Get User Agent.
		$seopress_get_ua = '';
		if ( ! empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			$seopress_get_ua = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) );
		}

		// Get Full Origin.
		$seopress_get_referer = '';
		$seopress_get_referer = htmlspecialchars( rawurldecode( home_url( seopress_pro_requested_path() ) ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );

		if ( $get_current_url && $seopress_get_post_title != $get_current_url ) {
			// Security: Enforce maximum 404 entries limit to prevent DDOS attacks.
			seopress_404_enforce_entry_limit();

			$id = wp_insert_post(
				array(
					// wp_insert_post() unslashes it: the backslash of a `%5C` was lost,
					// and the next visit did not find the row.
					'post_title'  => wp_slash( $get_current_url ),
					'meta_input'  => array(
						'seopress_404_count'            => 1,
						'seopress_redirections_ua'      => sanitize_text_field( $seopress_get_ua ),
						'seopress_redirections_referer' => sanitize_url( $seopress_get_referer ),
						'_seopress_404_redirect_date_request' => $seopress_get_current_time,
					),
					'post_type'   => 'seopress_404',
					'post_status' => 'publish',
				)
			);

			do_action( 'seopress_after_create_404', $id );
		} elseif ( $get_current_url && $seopress_get_page->post_title == $get_current_url ) {
			$seopress_404_count = (int) get_post_meta( $seopress_get_page->ID, 'seopress_404_count', true );
			update_post_meta( $seopress_get_page->ID, 'seopress_404_count', ++$seopress_404_count );
			update_post_meta( $seopress_get_page->ID, '_seopress_404_redirect_date_request', $seopress_get_current_time );
			update_post_meta( $seopress_get_page->ID, 'seopress_redirections_ua', sanitize_text_field( $seopress_get_ua ) );
			update_post_meta( $seopress_get_page->ID, 'seopress_redirections_referer', sanitize_url( $seopress_get_referer ) );
		}
	}
}

/**
 * Enforce 404 entry limit to prevent DDOS attacks.
 *
 * Limits the number of 404 error entries to prevent database overflow from malicious attacks.
 * When the limit is reached, automatically deletes the oldest entries (FIFO).
 * Only deletes actual 404 errors, not configured redirects (301, 302, 307, 410, 451).
 *
 * IMPORTANT: This works in conjunction with the daily cleanup cron (seopress_404_cron_cleaning)
 * but serves different purposes:
 * - Daily cleanup (optional): Deletes 404s older than 30 days (time-based)
 * - This function (always-on): Limits total count to 1000 max (count-based)
 *
 * Both can run simultaneously without conflict. This provides defense-in-depth:
 * - If daily cleanup is enabled: Time-based + Count-based protection
 * - If daily cleanup is disabled: Count-based protection prevents unlimited growth
 *
 * @since 9.4.0
 * @return void
 */
function seopress_404_enforce_entry_limit() {
	global $wpdb;

	// Allow customization of the limit via filter. Default: 1000 entries.
	$max_entries = apply_filters( 'seopress_404_max_entries', 1000 );

	// Batch size to prevent timeouts. Default: 500 entries per execution.
	$batch_size = apply_filters( 'seopress_404_cleanup_batch_size', 500 );

	// Count only 404 errors (posts without redirect type meta).
	$count = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for real-time count.
		$wpdb->prepare(
			"SELECT COUNT(p.ID)
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			WHERE p.post_type = %s
			AND p.post_status = %s
			AND pm.meta_id IS NULL",
			'_seopress_redirections_type',
			'seopress_404',
			'publish'
		)
	);

	// If we're at or over the limit, delete oldest entries.
	if ( $count >= $max_entries ) {
		// Calculate how many to delete (keep it at max_entries - 1 to make room for new entry).
		$to_delete = $count - $max_entries + 1;

		// Limit deletion to batch size to prevent timeouts.
		$immediate_delete = min( $to_delete, $batch_size );

		// Get IDs of oldest 404 entries (without redirect type).
		$old_entries = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for cleanup operation.
			$wpdb->prepare(
				"SELECT p.ID
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
				WHERE p.post_type = %s
				AND p.post_status = %s
				AND pm.meta_id IS NULL
				ORDER BY p.post_date ASC
				LIMIT %d",
				'_seopress_redirections_type',
				'seopress_404',
				'publish',
				$immediate_delete
			)
		);

		// Delete old entries.
		if ( ! empty( $old_entries ) ) {
			foreach ( $old_entries as $post_id ) {
				wp_delete_post( $post_id, true ); // Force delete (bypass trash).
			}
		}

		// If more deletions needed, schedule background cleanup.
		if ( $to_delete > $batch_size ) {
			seopress_404_schedule_cleanup();
		}
	}
}

/**
 * Schedule background cleanup for 404 entries.
 *
 * Schedules a cron job to gradually clean up excess 404 entries in the background.
 * This prevents timeouts when dealing with large numbers of 404 entries.
 *
 * @since 9.4.0
 * @return void
 */
function seopress_404_schedule_cleanup() {
	// Check if cleanup is already scheduled.
	if ( ! wp_next_scheduled( 'seopress_404_background_cleanup' ) ) {
		// Schedule cleanup to run in 1 minute, then every 5 minutes until complete.
		wp_schedule_event( time() + 60, 'seopress_404_cleanup_interval', 'seopress_404_background_cleanup' );
	}
}

/**
 * Execute background cleanup of excess 404 entries.
 *
 * Runs via cron to delete oldest 404 entries in batches until the limit is reached.
 * Automatically unschedules itself when cleanup is complete.
 *
 * This is crucial for sites updating to this version with millions of existing 404 entries.
 * Example: A site with 5 million 404s would take approximately 10,000 cron runs
 * (at 500 per batch) over ~35 days at 5-minute intervals to clean up.
 *
 * For faster cleanup of extreme cases, admins can:
 * 1. Increase batch size: add_filter('seopress_404_cleanup_batch_size', function() { return 5000; });
 * 2. Use the SQL query from SEOPress documentation
 *
 * @since 9.4.0
 * @return void
 */
function seopress_404_background_cleanup() {
	global $wpdb;

	$max_entries = apply_filters( 'seopress_404_max_entries', 1000 );
	$batch_size  = apply_filters( 'seopress_404_cleanup_batch_size', 500 );

	// Count current 404 errors.
	$count = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for real-time count.
		$wpdb->prepare(
			"SELECT COUNT(p.ID)
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			WHERE p.post_type = %s
			AND p.post_status = %s
			AND pm.meta_id IS NULL",
			'_seopress_redirections_type',
			'seopress_404',
			'publish'
		)
	);

	// If we're within the limit, unschedule and exit.
	if ( $count <= $max_entries ) {
		wp_clear_scheduled_hook( 'seopress_404_background_cleanup' );
		return;
	}

	// Calculate how many to delete in this batch.
	$to_delete = min( $count - $max_entries, $batch_size );

	// Get oldest entries.
	$old_entries = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for cleanup operation.
		$wpdb->prepare(
			"SELECT p.ID
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			WHERE p.post_type = %s
			AND p.post_status = %s
			AND pm.meta_id IS NULL
			ORDER BY p.post_date ASC
			LIMIT %d",
			'_seopress_redirections_type',
			'seopress_404',
			'publish',
			$to_delete
		)
	);

	// Delete entries.
	if ( ! empty( $old_entries ) ) {
		foreach ( $old_entries as $post_id ) {
			wp_delete_post( $post_id, true );
		}
	}
}
add_action( 'seopress_404_background_cleanup', 'seopress_404_background_cleanup' );

/**
 * Add custom cron schedule for 404 cleanup.
 *
 * Runs every 5 minutes to process 404 cleanup in the background.
 *
 * Note: While WordPress Coding Standards recommend a minimum of 15 minutes for cron intervals,
 * we use 5 minutes here for a critical reason: cleanup for sites with millions of 404 entries
 * would take too long with a 15-minute interval. The cron auto-unschedules when cleanup is complete,
 * so it only runs temporarily during migration periods, not indefinitely.
 *
 * Suppressing PHPCS warning: phpcs:disable WordPress.WP.CronInterval.CronSchedulesInterval
 *
 * @since 9.4.0
 * @param array $schedules Existing cron schedules.
 * @return array Modified schedules.
 */
function seopress_404_cleanup_cron_schedule( $schedules ) {
	$schedules['seopress_404_cleanup_interval'] = array(
		// phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval, WordPress.WP.CronInterval.ChangeDetected -- Justified: Temporary 5-min cron for migration cleanup. Auto-unschedules when complete. Filter allows customization.
		'interval' => apply_filters( 'seopress_404_cleanup_interval', 300 ),
		'display'  => esc_html__( 'Every 5 minutes (SEOPress 404 Cleanup)', 'wp-seopress-pro' ),
	);
	return $schedules;
}
add_filter( 'cron_schedules', 'seopress_404_cleanup_cron_schedule' ); // phpcs:ignore -- https://github.com/WordPress/WordPress-Coding-Standards/issues/1865

/**
 * One-time migration to enforce 404 limit on plugin activation/update.
 *
 * Checks if the site has more than the allowed 404 entries and schedules
 * background cleanup if needed. Only runs once per version.
 *
 * This is critical for sites with millions of 404 entries.
 * The migration schedules background cleanup which runs every 5 minutes in batches of 500.
 * Sites can speed up cleanup by increasing batch size via filter or using manual tools.
 *
 * @since 9.4.0
 * @return void
 */
function seopress_404_one_time_migration() {
	global $wpdb;

	// Check if migration already ran for this version.
	$migration_version = get_option( 'seopress_404_limit_migration_version' );
	if ( SEOPRESS_PRO_VERSION === $migration_version ) {
		return; // Already migrated for this version.
	}

	$max_entries = apply_filters( 'seopress_404_max_entries', 1000 );

	// Count current 404 errors.
	$count = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for migration check.
		$wpdb->prepare(
			"SELECT COUNT(p.ID)
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			WHERE p.post_type = %s
			AND p.post_status = %s
			AND pm.meta_id IS NULL",
			'_seopress_redirections_type',
			'seopress_404',
			'publish'
		)
	);

	// If over limit, schedule background cleanup.
	if ( $count > $max_entries ) {
		seopress_404_schedule_cleanup();
	}

	// Mark migration as complete for this version.
	update_option( 'seopress_404_limit_migration_version', SEOPRESS_PRO_VERSION, false );
}
add_action( 'seopress_pro_activation', 'seopress_404_one_time_migration' );

/**
 * Whether the current request is the site calling itself.
 *
 * WordPress sends `WordPress/<version>; <home_url>` on every `wp_remote_*`
 * call, so a loopback carries our own address in its user agent. Such a
 * request is not a visitor hitting a missing page, and logging it is what
 * turns any cache layer that purges on post save into a self-feeding loop:
 * the purge URL 404s, the 404 log creates a post, creating the post triggers
 * another purge, one path segment longer each turn. A production site was
 * taken down repeatedly that way, with the slug recording eight levels of
 * `purge-seopress_404-purge-seopress_404-…`.
 *
 * `seopress_is_bot()` never caught it: the regex knows plenty of crawlers and
 * nothing about WordPress itself.
 *
 * @since 10.2.0
 *
 * @return bool
 */
function seopress_404_is_loopback_request() {
	$user_agent = empty( $_SERVER['HTTP_USER_AGENT'] ) ? '' : sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) );

	if ( '' === $user_agent || 0 !== strpos( $user_agent, 'WordPress/' ) ) {
		return (bool) apply_filters( 'seopress_404_is_loopback_request', false, $user_agent );
	}

	// The version alone is not enough: another WordPress site may crawl us, and
	// that is an ordinary visitor as far as the log is concerned. Only our own
	// address makes it a loopback.
	$host       = wp_parse_url( home_url(), PHP_URL_HOST );
	$agent_host = wp_parse_url( trim( substr( $user_agent, strpos( $user_agent, ';' ) + 1 ) ), PHP_URL_HOST );

	$is_loopback = ! empty( $host ) && ! empty( $agent_host ) && strtolower( $host ) === strtolower( $agent_host );

	return (bool) apply_filters( 'seopress_404_is_loopback_request', $is_loopback, $user_agent );
}

/**
 * Check if the user is a bot.
 *
 * `ai` and `indexing` used to sit in the alternation bare, with no word
 * boundary, so `ai` matched any user agent carrying those two letters in
 * sequence. `Mozilla/5.0 Mail/16.0` was treated as a bot, which silently
 * dropped the 404s of every visitor on Apple Mail. That is the opposite
 * failure to the loopback one, quieter and probably older: it made the log
 * incomplete without anyone noticing.
 */
function seopress_is_bot() {
	$bot_regex = '/bot|crawler|spider|curl|slurp|bingbot|DuckDuckBot|YandexBot|Baiduspider|Sogou|Exabot|facebot|ia_archiver|MJ12bot|AhrefsBot|SemrushBot|DotBot|Googlebot|AppEngine-Google|AdsBot-Google|Google-Structured-Data-Testing-Tool|mediapartners-google|Twitterbot|Pinterest|LinkedInBot|PetalBot|OpenGraphRobot|TelegramBot|Discordbot|WhatsApp|facebookexternalhit|python-requests|Wget|HTTPClient|libwww-perl|okhttp|Slackbot-LinkExpanding|Tumblr|Apache-HttpClient|Postman|Zapier|Cloudflare-AMP|axios|PageSpeed|phantomjs|Nutch|SeznamBot|CCBot|serpstatbot|Upptime|statuscake|Datadog|kube-probe|Go-http-client|screenshot|HeadlessChrome|Headless|GTmetrix|Bytespider|nextcrawl|\bai\b|\bindexing\b|crawler$/i';

	$bot_regex = apply_filters( 'seopress_404_bots', $bot_regex );

	$user_agent = empty( $_SERVER['HTTP_USER_AGENT'] ) ? false : wp_unslash( $_SERVER['HTTP_USER_AGENT'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Matched against the bot regex only, and sanitize_text_field() strips percent-encoded sequences, which would change which agents match.

	if ( ! empty( $bot_regex ) && ! empty( $user_agent ) ) {
		return preg_match( $bot_regex, $user_agent );
	}

	return false;
}

/**
 * Log the 404 error.
 */
function seopress_404_log() {
	if ( is_404() && ! is_admin() && '' != seopress_pro_get_service( 'OptionPro' )->get404RedirectHome() ) {
		if ( 'home' === seopress_pro_get_service( 'OptionPro' )->get404RedirectHome() ) {
			if ( '' != seopress_pro_get_service( 'OptionPro' )->get404RedirectStatusCode() ) {
				if ( '1' != seopress_is_bot() && seopress_pro_get_service( 'OptionPro' )->get404Enable() ) {
					seopress_404_create_redirect();
				}
				wp_safe_redirect( get_home_url(), seopress_pro_get_service( 'OptionPro' )->get404RedirectStatusCode() );
				exit;
			} else {
				if ( '1' != seopress_is_bot() && seopress_pro_get_service( 'OptionPro' )->get404Enable() ) {
					seopress_404_create_redirect();
				}
				wp_safe_redirect( get_home_url(), '301' );
				exit;
			}
		} elseif ( 'custom' === seopress_pro_get_service( 'OptionPro' )->get404RedirectHome() && '' !== seopress_pro_get_service( 'OptionPro' )->get404RedirectUrl() ) {
			if ( '' != seopress_pro_get_service( 'OptionPro' )->get404RedirectStatusCode() ) {
				if ( '1' != seopress_is_bot() && seopress_pro_get_service( 'OptionPro' )->get404Enable() ) {
					seopress_404_create_redirect();
				}
				wp_redirect( seopress_pro_get_service( 'OptionPro' )->get404RedirectUrl(), seopress_pro_get_service( 'OptionPro' )->get404RedirectStatusCode() ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- A redirection target is whatever the site owner saved, external hosts included, which is what wp_safe_redirect() would refuse.
				exit;
			} else {
				if ( '1' != seopress_is_bot() && seopress_pro_get_service( 'OptionPro' )->get404Enable() ) {
					seopress_404_create_redirect();
				}
				wp_redirect( seopress_pro_get_service( 'OptionPro' )->get404RedirectUrl(), '301' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- A redirection target is whatever the site owner saved, external hosts included, which is what wp_safe_redirect() would refuse.
				exit;
			}
		} elseif ( '1' != seopress_is_bot() && seopress_pro_get_service( 'OptionPro' )->get404Enable() ) {
				seopress_404_create_redirect();
		}
	} elseif ( is_404() && ! is_admin() && seopress_pro_get_service( 'OptionPro' )->get404Enable() ) {
		if ( '1' != seopress_is_bot() && seopress_pro_get_service( 'OptionPro' )->get404Enable() ) {
			seopress_404_create_redirect();
		}
	}
}
add_action( 'template_redirect', 'seopress_404_log' );

/**
 * Match a 404 exclusion line written as a regular expression.
 *
 * Only a line starting with `regex:` is one: `regex:^feed$`, or
 * `regex:(?i)^feed$` to ignore case. The marker cannot be mistaken for a path,
 * so every line written before it existed, `/fr/` included, keeps its meaning,
 * and so do the entries other code adds through the `seopress_404_exclude`
 * filter. Slashes and `#` in the expression need no escaping, since it is
 * rebuilt with its own delimiter. The request carries no leading slash, so
 * both `regex:^tag/.+` and `regex:^/tag/.+` are tried against it.
 *
 * @param string $line    One exclusion line, trimmed.
 * @param string $request The request, decoded and not HTML-escaped, without
 *                        its leading slash.
 *
 * @return bool|null Whether the request matches, or null when the line is not
 *                   a regular expression. An invalid one matches nothing.
 */
function seopress_404_exclude_regex_matches( $line, $request ) {
	if ( 0 !== stripos( $line, 'regex:' ) ) {
		return null;
	}

	$body = trim( substr( $line, strlen( 'regex:' ) ) );

	if ( '' === $body ) {
		return false;
	}

	// Escape every `#` that is not already escaped, so `#` and `\#` both mean
	// a literal `#` once it is the delimiter.
	$pattern = '#' . preg_replace( '/\\\\.(*SKIP)(*FAIL)|#/s', '\\#', $body ) . '#';

	// An invalid expression makes preg_match() raise a warning. `@` would hide
	// it from the log but not from a custom error handler (Query Monitor, an
	// error tracker), which would then report it on every 404.
	set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		static function () {
			return true;
		}
	);

	$matches = false;

	foreach ( array( $request, '/' . $request ) as $subject ) {
		$result = preg_match( $pattern, $subject );

		if ( 1 === $result ) {
			$matches = true;
		}

		if ( 1 === $result || false === $result ) {
			break;
		}
	}

	restore_error_handler();

	return $matches;
}

/**
 * Add user-defined paths to 404 exclude list.
 *
 * A pattern takes one of four forms, matched against the request without its
 * leading slash:
 *
 * - `.css`      a file extension, matched at the end of the request
 * - `^purge/`   anchored, matched at the start of the request only
 * - `regex:^feed$` a regular expression, see seopress_404_exclude_regex_matches()
 * - `wp-content/cache` anywhere in the request
 *
 * @param array $exclude The default exclude paths.
 * @return array The modified exclude paths.
 */
function seopress_404_add_user_exclude_paths( $exclude ) {
	$options = get_option( 'seopress_pro_option_name' );

	if ( empty( $options['seopress_404_exclude_paths'] ) ) {
		return $exclude;
	}

	// Parse the textarea content - one path per line.
	$user_paths = explode( "\n", $options['seopress_404_exclude_paths'] );
	$user_paths = array_map( 'trim', $user_paths );
	$user_paths = array_filter( $user_paths ); // Remove empty lines.

	return array_merge( $exclude, $user_paths );
}
add_filter( 'seopress_404_exclude', 'seopress_404_add_user_exclude_paths' );

/**
 * Prevent title redirection already exists.
 *
 * @param WP_Post $post The post object.
 * @return void
 */
function seopress_prevent_title_redirection_already_exist( $post ) {
	if ( 'seopress_404' !== $post->post_type ) {
		return;
	}

	if ( wp_is_post_revision( $post ) ) {
		return;
	}

	global $wpdb;

	$sql = $wpdb->prepare(
		"SELECT *
		FROM $wpdb->posts
		WHERE 1=1
		AND post_title = %s
		AND post_type = %s
		AND post_status = 'publish'",
		$post->post_title,
		'seopress_404'
	);

	$wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql is the prepared statement built above.

	$count_post_title_exist = $wpdb->num_rows;

	if ( $count_post_title_exist > 1 ) { // Already exist.
		wp_delete_post( $post->ID );
		$exist_redirect_post = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $post->post_title, '', 'seopress_404' );

		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : admin_url( 'edit.php?post_type=seopress_404' );
		$url     = remove_query_arg( 'wp-post-new-reload', $referer );
		set_transient(
			'seopress_prevent_title_redirection_already_exist',
			array(
				'insert_post'                 => $post,
				'post_exist'                  => $exist_redirect_post,
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the post save this hangs off already verified its own nonce.
				'seopress_redirections_value' => isset( $_POST['seopress_redirections_value'] ) ? sanitize_text_field( wp_unslash( $_POST['seopress_redirections_value'] ) ) : null,
			),
			3600
		);

		wp_safe_redirect( $url );
		exit;
	}

	// Remove notice watcher if needed.
	$notices = seopress_get_option_post_need_redirects();

	if ( $notices ) {
		foreach ( $notices as $key => $notice ) {
			if ( false !== strpos( $notice['before_url'], $post->post_title ) ) {
				seopress_remove_notification_for_redirect( $notice['id'] );
			}
		}
	}
}
add_filter( 'auto-draft_to_publish', 'seopress_prevent_title_redirection_already_exist' );
add_filter( 'draft_to_publish', 'seopress_prevent_title_redirection_already_exist' );


/**
 * Notice prevent create title redirection.
 *
 * @return void
 */
function seopress_notice_prevent_create_title_redirection() {
	$transient = get_transient( 'seopress_prevent_title_redirection_already_exist' );
	if ( ! $transient ) {
		return;
	}

	// Remove notice watcher if needed.
	$notices = seopress_get_option_post_need_redirects();
	if ( $notices ) {
		foreach ( $notices as $key => $notice ) {
			if ( false !== strpos( $notice['before_url'], $transient['insert_post']->post_name ) ) {
				seopress_remove_notification_for_redirect( $notice['id'] );
			}
		}
	}

	delete_transient( 'seopress_prevent_title_redirection_already_exist' );

	$edit_post_link = get_edit_post_link( $transient['post_exist']->ID );

	// The redirection value comes straight from the submitted form and the
	// transient is site-wide, so the notice can render for a different user
	// than the one who triggered it: everything interpolated here is escaped.
	$message  = '<p>';
	$message .= sprintf(
		/* translators: %1$s: post name (slug) %2$s: url redirect */
		__( 'We were unable to create the redirection you requested (<code>%1$s</code> to <code>%2$s</code>).', 'wp-seopress-pro' ),
		esc_html( $transient['insert_post']->post_name ),
		esc_html( (string) $transient['seopress_redirections_value'] )
	);
	$message .= '</p>';

	$message .= '<p>';
	$message .= sprintf(
		/* translators: %1$s: get_edit_post_link() %2$s: post name (slug) */
		__( 'This URL is already listed as a redirection or a 404 error. Click this link to edit it: <a href="%1$s">%2$s</a>.', 'wp-seopress-pro' ),
		esc_url( $edit_post_link ),
		esc_html( $transient['post_exist']->post_name )
	);
	$message .= '</p>';
	?>
<div class="error notice is-dismissable">
	<?php echo wp_kses_post( $message ); ?>
</div>
	<?php
}
add_action( 'seopress_admin_notices', 'seopress_notice_prevent_create_title_redirection' );

/**
 * Need add term auto redirect.
 *
 * @param int     $post_id The post ID.
 * @param WP_Post $post The post object.
 * @return void
 */
function seopress_need_add_term_auto_redirect( $post_id, $post ) {
	if ( 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
		return;
	}

	$referer = wp_get_referer();
	if ( ! $referer ) {
		return;
	}

	$parse_referer = wp_parse_url( $referer );
	if ( array_key_exists( 'query', $parse_referer ) && false === strpos( $parse_referer['query'], 'prepare_redirect=1' ) ) {
		return;
	}

	$name_term         = 'Auto Redirect';
	$slug_term         = 'autoredirect_by_seopress';
	$term_autoredirect = get_term_by( 'slug', $slug_term, 'seopress_404_cat', ARRAY_A );
	if ( ! $term_autoredirect ) {
		$term_autoredirect = wp_insert_term(
			$name_term,
			'seopress_404_cat',
			array(
				'slug' => $slug_term,
			)
		);
	}

	$terms_id = array();

	if ( $term_autoredirect && ! is_wp_error( $term_autoredirect ) ) {
		$term_id = $term_autoredirect['term_id'];

		$terms    = get_the_terms( $post_id, 'seopress_404_cat' );
		$terms_id = array( $term_id );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$terms_id[] = $term->term_id;
			}
		}
	}

	if ( empty( $terms_id ) ) {
		return;
	}

	wp_set_post_terms( $post_id, $terms_id, 'seopress_404_cat' );
}
add_action( 'save_post_seopress_404', 'seopress_need_add_term_auto_redirect', 10, 2 );
