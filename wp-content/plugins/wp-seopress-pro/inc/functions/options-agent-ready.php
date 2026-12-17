<?php //phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * SEOPress PRO Agent Readiness.
 *
 * Implements website-level signals and endpoints that help AI agents
 * discover, understand, and access content.
 *
 * Covers the following checks from Cloudflare's agent-readiness framework:
 *  - Discoverability: Link response headers (markdown alternate, sitemap, llms.txt).
 *  - Content Accessibility: Markdown version of a page on ?format=md, and
 *    content negotiation on Accept: text/markdown unless the
 *    seopress_agent_ready_markdown_accept_negotiation filter turns it off.
 *    Kept out of page caches, except ?format=md on a site that opts in
 *    through the seopress_agent_ready_markdown_query_cacheable filter.
 *  - Bot Access Control: Content-Signal directive injected into robots.txt.
 *  - Protocol Discovery: /.well-known/mcp.json, /.well-known/api-catalog,
 *    /.well-known/agent-card.json, /.well-known/agent-skills/index.json.
 *
 * @package SEOPress PRO
 * @subpackage Options
 */

defined( 'ABSPATH' ) || exit( 'Please don&rsquo;t call the plugin directly. Thanks :)' );

/* -----------------------------------------------------------------------------
 * Discoverability: Link response headers
 * ---------------------------------------------------------------------------*/

/**
 * Return the URL agents should hit to fetch the current page as Markdown.
 *
 * @return string
 */
function seopress_agent_ready_current_markdown_url() {
	$request_uri = seopress_agent_ready_request_uri( '/' );
	$path        = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
	$url         = home_url( '' === $path ? '/' : $path );
	$url         = remove_query_arg( array( 'format' ), $url );
	$url         = add_query_arg( 'format', 'md', $url );

	return apply_filters( 'seopress_agent_ready_markdown_url', $url );
}

/**
 * Send Link response headers pointing to discovery resources.
 *
 * Cloudflare's agent-readiness checker only credits "agent-useful" Link
 * relation types. The single most important one is `alternate` with
 * `type="text/markdown"`, which advertises that the same URL can be
 * served as Markdown. We also keep the sitemap/llms hints for clients
 * that understand them.
 *
 * @return void
 */
function seopress_agent_ready_send_link_headers() {
	if ( is_admin() || headers_sent() ) {
		return;
	}

	$links = array();

	if ( function_exists( 'is_singular' ) && ( is_singular( apply_filters( 'seopress_agent_ready_markdown_post_types', array( 'post', 'page' ) ) ) || is_home() || is_front_page() ) ) {
		$markdown_url = seopress_agent_ready_current_markdown_url();
		$links[]      = '<' . esc_url_raw( $markdown_url ) . '>; rel="alternate"; type="text/markdown"';
	}

	if ( function_exists( 'seopress_get_toggle_option' ) && '1' === seopress_get_toggle_option( 'xml-sitemap' ) ) {
		$sitemap_url = apply_filters( 'seopress_agent_ready_sitemap_url', home_url( '/sitemaps.xml' ) );
		$links[]     = '<' . esc_url_raw( $sitemap_url ) . '>; rel="sitemap"; type="application/xml"';
	}

	if ( function_exists( 'seopress_get_toggle_option' ) && '1' === seopress_get_toggle_option( 'llms' ) ) {
		$default_llms_url = function_exists( 'seopress_llms_get_txt_url' ) ? seopress_llms_get_txt_url() : home_url( '/llms.txt' );
		$llms_url         = apply_filters( 'seopress_agent_ready_llms_url', $default_llms_url );
		$links[]          = '<' . esc_url_raw( $llms_url ) . '>; rel="describedby"; type="text/plain"';
	}

	$links = apply_filters( 'seopress_agent_ready_link_headers', $links );

	foreach ( $links as $link ) {
		if ( ! is_string( $link ) || false !== strpbrk( $link, "\r\n\0" ) ) {
			continue;
		}
		header( 'Link: ' . $link, false );
	}
}
add_action( 'send_headers', 'seopress_agent_ready_send_link_headers' );

/* -----------------------------------------------------------------------------
 * Bot Access Control: Content-Signal directive in robots.txt
 * ---------------------------------------------------------------------------*/

/**
 * Return the Content-Signal directives for the current site.
 *
 * Defaults align with Cloudflare's Content-Signal specification:
 *  - search=yes        (allow classic search indexing)
 *  - ai-input=yes      (allow use as grounding input in AI answers)
 *  - ai-train=no       (disallow use for training models)
 *
 * Filterable via 'seopress_agent_ready_content_signal'.
 *
 * @return string
 */
function seopress_agent_ready_get_content_signal() {
	$signals = array(
		'search'   => 'yes',
		'ai-input' => 'yes',
		'ai-train' => 'no',
	);

	$signals = apply_filters( 'seopress_agent_ready_content_signal', $signals );

	$parts = array();
	foreach ( $signals as $key => $value ) {
		$parts[] = sanitize_key( $key ) . '=' . sanitize_key( $value );
	}

	return implode( ', ', $parts );
}

/**
 * Inject a Content-Signal directive into robots.txt.
 *
 * Per Cloudflare's specification, Content-Signal lives in robots.txt as a
 * directive nested under a User-agent group. Cloudflare's checker only
 * inspects robots.txt for it. We append a `User-agent: *` group with the
 * directive at the end of whatever robots.txt content WordPress (or the
 * SEOPress custom robots.txt) just produced.
 *
 * @param string $output The current robots.txt body.
 * @param bool   $public Whether the site is publicly accessible.
 * @return string
 */
function seopress_agent_ready_inject_content_signal_robots( $output, $public ) {
	if ( ! $public ) {
		return $output;
	}

	$value = seopress_agent_ready_get_content_signal();

	if ( '' === $value || false !== strpbrk( $value, "\r\n\0" ) ) {
		return $output;
	}

	if ( false !== stripos( $output, 'Content-Signal:' ) ) {
		return $output;
	}

	// The specification's own site, not the announcement blog post that
	// introduced it. This URL is written into a public file on every site
	// with the feature on, so it has to survive the source reorganising its
	// own content: the first one we shipped now returns a 404.
	$block  = "\n# Content Signals (https://contentsignals.org/)\n";
	$block .= "User-agent: *\n";
	$block .= 'Content-Signal: ' . $value . "\n";

	return rtrim( $output, "\n" ) . "\n" . $block;
}
add_filter( 'robots_txt', 'seopress_agent_ready_inject_content_signal_robots', 99, 2 );

/* -----------------------------------------------------------------------------
 * Content Accessibility: Markdown content negotiation
 * ---------------------------------------------------------------------------*/

/**
 * Replace each element the way a lazy `#<name[^>]*>(.*?)</name>#is` regex would, in linear time.
 *
 * PCRE retries such a pattern at every opening tag, and an opening tag with no
 * closing tag after it scans the rest of the content before failing: a long
 * run of unclosed tags made the conversion quadratic, minutes for a few
 * hundred KB when PCRE JIT is off. This walks the content once and pairs the
 * same tags as the regex: an opening tag ends at the first ">" after it, and
 * is closed by the first closing tag of the same name after that. Once no
 * closing tag of that name is left, no later opening tag can be paired.
 *
 * @since 10.5.0
 *
 * @param string   $html     HTML.
 * @param string   $open     Regex matching the start of the opening tag, its first group being the
 *                           element name: `#<(h1)#i`, or `#<(strong|b)\b#i` to close each one on its
 *                           own name.
 * @param callable $callback Receives the HTML, the offset of the opening tag, of the inner HTML and of
 *                           the closing tag. Returns the replacement of the whole element, or null to
 *                           leave this opening tag alone.
 * @return string
 */
function seopress_agent_ready_replace_elements( $html, $open, $callback ) {
	$out    = '';
	$pos    = 0;       // End of the last element replaced.
	$offset = 0;       // Where to look for the next opening tag.
	$gt     = -1;      // First ">" after the last opening tag looked at.
	$closes = array(); // Element name => offset of its next closing tag, false once there is none left.

	while ( preg_match( $open, $html, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
		$start  = $m[0][1];
		$offset = $start + 1;
		$name   = strtolower( $m[1][0] );

		if ( isset( $closes[ $name ] ) && false === $closes[ $name ] ) {
			continue;
		}

		$from = $start + strlen( $m[0][0] );
		if ( $gt < $from ) {
			$gt = strpos( $html, '>', $from );
			if ( false === $gt ) {
				break;
			}
		}
		$inner = $gt + 1;

		if ( ! isset( $closes[ $name ] ) || $closes[ $name ] < $inner ) {
			$closes[ $name ] = preg_match( '#</' . preg_quote( $name, '#' ) . '>#i', $html, $c, PREG_OFFSET_CAPTURE, $inner ) ? $c[0][1] : false;
			if ( false === $closes[ $name ] ) {
				continue;
			}
		}

		$replacement = call_user_func( $callback, $html, $start, $inner, $closes[ $name ] );
		if ( null === $replacement ) {
			continue;
		}

		$out   .= substr( $html, $pos, $start - $pos ) . $replacement;
		$pos    = $closes[ $name ] + strlen( $name ) + 3;
		$offset = $pos;
	}

	return $out . substr( $html, $pos );
}

/**
 * Wrap the inner HTML of each element in Markdown, in linear time.
 *
 * @since 10.5.0
 *
 * @param string $html   HTML.
 * @param string $open   Regex matching the start of the opening tag, see seopress_agent_ready_replace_elements().
 * @param string $before Markdown that replaces the opening tag.
 * @param string $after  Markdown that replaces the closing tag.
 * @return string
 */
function seopress_agent_ready_wrap_elements( $html, $open, $before, $after ) {
	return seopress_agent_ready_replace_elements(
		$html,
		$open,
		function ( $html, $start, $inner, $end ) use ( $before, $after ) {
			return $before . substr( $html, $inner, $end - $inner ) . $after;
		}
	);
}

/**
 * Same result as wp_strip_all_tags(), in linear time.
 *
 * The regex wp_strip_all_tags() drops script and style elements with is
 * closed on a backreference, and rescans the rest of the content for each
 * unclosed script or style tag. Those elements are dropped here instead, and
 * a NUL byte is inserted after the "<" of the opening tags left, so the regex
 * no longer sees them: strip_tags() skips NUL bytes and still removes the tag.
 *
 * @since 10.5.0
 *
 * @param string $html HTML.
 * @return string
 */
function seopress_agent_ready_strip_all_tags( $html ) {
	$html = seopress_agent_ready_replace_elements( $html, '#<(script|style)#i', '__return_empty_string' );
	$html = preg_replace( '#<(?=script|style)#i', "<\0", $html );

	return wp_strip_all_tags( $html );
}

/**
 * Convert a post's rendered HTML to a reasonable Markdown approximation.
 *
 * Handles headings, paragraphs, lists, links, emphasis, inline code,
 * and code blocks. Anything else is flattened to plain text. Sites
 * that need richer output can replace this via the
 * 'seopress_agent_ready_html_to_markdown' filter.
 *
 * Runs in linear time whatever the content: elements are paired by
 * seopress_agent_ready_replace_elements() rather than with lazy regexes.
 *
 * @param string $html Rendered post HTML.
 * @return string
 */
function seopress_agent_ready_html_to_markdown( $html ) {
	$short = apply_filters( 'seopress_agent_ready_html_to_markdown', null, $html );
	if ( null !== $short ) {
		return $short;
	}

	$html = seopress_agent_ready_replace_elements( (string) $html, '#<(style)\b#i', '__return_empty_string' );
	$html = seopress_agent_ready_replace_elements( $html, '#<(script)\b#i', '__return_empty_string' );

	for ( $level = 1; $level <= 6; $level++ ) {
		$html = seopress_agent_ready_wrap_elements( $html, '#<(h' . $level . ')#i', "\n" . str_repeat( '#', $level ) . ' ', "\n\n" );
	}

	// \b keeps <b> from matching <br> or <blockquote>. Each element closes on
	// its own name, so <b><strong>x</strong></b> gives **x**.
	$html = seopress_agent_ready_wrap_elements( $html, '#<(strong|b)\b#i', '**', '**' );
	$html = seopress_agent_ready_wrap_elements( $html, '#<(em|i)\b#i', '*', '*' );
	$html = seopress_agent_ready_wrap_elements( $html, '#<(code)#i', '`', '`' );
	$html = seopress_agent_ready_wrap_elements( $html, '#<(pre)#i', "\n```\n", "\n```\n" );
	$html = preg_replace( array( '#<hr[^>]*/?>#i', '#<br\s*/?>#i' ), array( "\n---\n", "\n" ), $html );
	$html = seopress_agent_ready_wrap_elements( $html, '#<(li)#i', '- ', "\n" );
	$html = preg_replace( '#</?(ul|ol)[^>]*>#i', "\n", $html );
	$html = seopress_agent_ready_wrap_elements( $html, '#<(p)#i', '', "\n\n" );

	// Links keep the last href="…" of their opening tag. Opening tags found
	// inside the same tag share its end, so the tag is read once.
	$link = array(
		'inner' => -1,
		'href'  => -1,
		'url'   => '',
	);
	$html = seopress_agent_ready_replace_elements(
		$html,
		'#<(a)\b#i',
		function ( $html, $start, $inner, $end ) use ( &$link ) {
			if ( $link['inner'] !== $inner ) {
				$link = array(
					'inner' => $inner,
					'href'  => -1,
					'url'   => '',
				);
				if ( preg_match( '#^.*(href=["\'])([^"\']+)["\']#is', substr( $html, $start, $inner - $start ), $m, PREG_OFFSET_CAPTURE ) ) {
					$link['href'] = $start + $m[1][1];
					$link['url']  = $m[2][0];
				}
			}
			if ( $link['href'] < $start ) {
				return null;
			}

			$text = trim( seopress_agent_ready_strip_all_tags( substr( $html, $inner, $end - $inner ) ) );
			$url  = esc_url_raw( $link['url'], array( 'http', 'https', 'mailto' ) );
			if ( '' === $url ) {
				return $text;
			}
			return '[' . $text . '](' . $url . ')';
		}
	);

	$text = seopress_agent_ready_strip_all_tags( $html );
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = preg_replace( "/\n{3,}/", "\n\n", $text );

	return trim( $text );
}

/**
 * Convert a post's rendered content to Markdown, once per content version.
 *
 * The Markdown view is kept out of page caches by default (only `?format=md`
 * can be cached, and only on a site that opts in through the
 * 'seopress_agent_ready_markdown_query_cacheable' filter), so most requests
 * reach the converter. The result is kept per post and reused while the
 * rendered content and the plugin version are the same. A site that filters
 * 'seopress_agent_ready_html_to_markdown' converts on every request: its
 * filter may depend on the visitor or the language, and a stored result
 * would outlive a change to it.
 *
 * @since 10.5.0
 *
 * @param int    $post_id Post ID.
 * @param string $html    Rendered post HTML.
 * @return string
 */
function seopress_agent_ready_cached_markdown( $post_id, $html ) {
	if ( has_filter( 'seopress_agent_ready_html_to_markdown' ) ) {
		return seopress_agent_ready_html_to_markdown( $html );
	}

	$key    = 'seopress_agent_ready_md_' . (int) $post_id;
	$hash   = md5( ( defined( 'SEOPRESS_PRO_VERSION' ) ? SEOPRESS_PRO_VERSION : '' ) . '|' . (string) $html );
	$cached = get_transient( $key );

	if ( is_array( $cached ) && isset( $cached['hash'], $cached['markdown'] ) && $hash === $cached['hash'] ) {
		return (string) $cached['markdown'];
	}

	$markdown = seopress_agent_ready_html_to_markdown( $html );

	set_transient(
		$key,
		array(
			'hash'     => $hash,
			'markdown' => $markdown,
		),
		DAY_IN_SECONDS
	);

	return $markdown;
}

/**
 * Render a simple Markdown representation of a post.
 *
 * @param WP_Post $post The post to render.
 * @return string
 */
function seopress_agent_ready_render_markdown( $post ) {
	$title       = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$permalink   = get_permalink( $post );
	$modified    = get_post_modified_time( 'c', true, $post );
	$description = has_excerpt( $post )
		? wp_strip_all_tags( get_the_excerpt( $post ) )
		: wp_trim_words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), 40 );
	$description = html_entity_decode( $description, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

	$content_html = apply_filters( 'the_content', $post->post_content );
	$content_md   = seopress_agent_ready_cached_markdown( $post->ID, $content_html );

	$markdown  = '# ' . $title . "\n\n";
	$markdown .= '> ' . $description . "\n";
	$markdown .= '> URL: ' . $permalink . "\n";
	$markdown .= '> Last modified: ' . $modified . "\n\n";
	$markdown .= $content_md . "\n";

	return apply_filters( 'seopress_agent_ready_markdown_body', $markdown, $post );
}

/**
 * Render a Markdown representation of the blog index / homepage.
 *
 * Used when the request hits the home URL but the front page is the
 * blog list (no static page assigned), so there is no single $post to
 * render. Lists the most recent posts with excerpt and permalink.
 *
 * @return string
 */
function seopress_agent_ready_render_home_markdown() {
	$site_name        = html_entity_decode( wp_strip_all_tags( get_bloginfo( 'name' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$site_description = html_entity_decode( wp_strip_all_tags( get_bloginfo( 'description' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$home_url         = home_url( '/' );
	$count            = (int) apply_filters( 'seopress_agent_ready_home_post_count', 10 );

	$markdown  = '# ' . $site_name . "\n\n";
	if ( '' !== $site_description ) {
		$markdown .= '> ' . $site_description . "\n";
	}
	$markdown .= '> URL: ' . $home_url . "\n\n";

	$recent = get_posts(
		array(
			'numberposts'      => $count,
			'post_status'      => 'publish',
			'has_password'     => false,
			'suppress_filters' => false,
		)
	);

	if ( ! empty( $recent ) ) {
		$markdown .= "## Recent Content\n\n";
		foreach ( $recent as $post ) {
			$title   = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$url     = get_permalink( $post );
			$excerpt = has_excerpt( $post )
				? wp_strip_all_tags( get_the_excerpt( $post ) )
				: wp_trim_words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), 30 );
			$excerpt = html_entity_decode( $excerpt, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			$markdown .= '- [' . $title . '](' . $url . ')';
			if ( '' !== $excerpt ) {
				$markdown .= ': ' . $excerpt;
			}
			$markdown .= "\n";
		}
	}

	return apply_filters( 'seopress_agent_ready_home_markdown_body', $markdown );
}

/**
 * Serve a Markdown representation of the current page when the client
 * requests it via the ?format=md query, or via the Accept header unless
 * Accept negotiation is turned off.
 *
 * Covers both single posts/pages and the blog index / homepage so the
 * site exposes a markdown alternate from the same URL agents already
 * crawl.
 *
 * @return void
 */
function seopress_agent_ready_markdown_negotiation() {
	if ( is_admin() ) {
		return;
	}

	$post_types  = apply_filters( 'seopress_agent_ready_markdown_post_types', array( 'post', 'page' ) );
	$is_singular = is_singular( $post_types );
	$is_home     = is_home() || is_front_page();

	if ( ! $is_singular && ! $is_home ) {
		return;
	}

	$trigger = seopress_agent_ready_markdown_trigger();

	if ( '' === $trigger ) {
		return;
	}

	$post = null;

	if ( $is_singular ) {
		$post = get_post();
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}

		if ( post_password_required( $post ) ) {
			return;
		}

		$body = seopress_agent_ready_render_markdown( $post );
	} else {
		$body = seopress_agent_ready_render_home_markdown();
	}

	seopress_agent_ready_send_markdown_headers( seopress_agent_ready_markdown_is_cacheable( $trigger, $post ), $trigger );

	echo $body; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

	exit;
}
add_action( 'template_redirect', 'seopress_agent_ready_markdown_negotiation' );

/**
 * Tell how the current request asked for Markdown.
 *
 * The query wins over the header: a `?format=md` URL is distinct from the
 * HTML page whatever Accept header comes with it.
 *
 * The Accept header counts only while Accept negotiation is on, which is the
 * default. A full-page cache that keys on the URL alone cannot tell an
 * `Accept: text/markdown` request from a browser's, so it answers it with the
 * cached HTML page, and a site whose cache cannot exclude requests by header
 * has no way to fix that from the cache side. Such a site can turn the
 * negotiation off and serve Markdown on `?format=md` only, the URL the
 * `Link: rel="alternate"` header already advertises.
 *
 * @since 10.5.0
 *
 * @return string 'query' for `?format=md` or `?format=markdown`, 'accept' for
 *                an `Accept: text/markdown` header, '' when Markdown was not
 *                requested.
 */
function seopress_agent_ready_markdown_trigger() {
	$format_param = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : ''; //phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( 'md' === $format_param || 'markdown' === $format_param ) {
		return 'query';
	}

	/**
	 * Filter whether `Accept: text/markdown` requests get the Markdown version.
	 *
	 * With false, Markdown is served on `?format=md` only and an Accept-only
	 * request gets the HTML page. Checkers that test Markdown support by
	 * sending `Accept: text/markdown` to the page URL then report that the
	 * site does not serve Markdown.
	 *
	 * @since 10.5.0
	 *
	 * @param bool $enabled True to negotiate on the Accept header, false to
	 *                      serve Markdown only on `?format=md`. Default true.
	 */
	if ( ! apply_filters( 'seopress_agent_ready_markdown_accept_negotiation', true ) ) {
		return '';
	}

	$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '';
	if ( '' !== $accept && false !== stripos( $accept, 'text/markdown' ) ) {
		return 'accept';
	}

	return '';
}

/**
 * Whether a full-page cache may store the Markdown response.
 *
 * Never for the Accept header: that request carries the HTML page's URL, so a
 * cache keyed on the URL would serve the Markdown to every visitor (#1569).
 *
 * Never when the body depends on who asks: a logged-in visitor (membership
 * plugins filter `the_content`, a preview shows the autosave) or a
 * password-protected post the visitor has unlocked. A cache would hand that
 * body to the next anonymous request for the same URL.
 *
 * A `?format=md` URL has its own cache key, so caching it cannot leak into the
 * HTML page, as long as the cache keeps the `format` query string in its key.
 * A cache told to drop it (LiteSpeed Cache's "Drop Query String" list, a CDN
 * set to ignore query strings) would merge the two URLs again. That is why
 * this stays off unless the site opts in through the
 * `seopress_agent_ready_markdown_query_cacheable` filter.
 *
 * @since 10.5.0
 *
 * @param string       $trigger What asked for Markdown, as returned by
 *                              seopress_agent_ready_markdown_trigger().
 * @param WP_Post|null $post    The post being served, null for the home page.
 *
 * @return bool
 */
function seopress_agent_ready_markdown_is_cacheable( $trigger, $post = null ) {
	if ( 'query' !== $trigger ) {
		return false;
	}

	if ( is_user_logged_in() || is_preview() ) {
		return false;
	}

	if ( $post instanceof WP_Post && '' !== (string) $post->post_password ) {
		return false;
	}

	/**
	 * Let page caches store the Markdown served at `?format=md`.
	 *
	 * Only turn this on when every cache in front of the site keeps the
	 * `format` query string in its cache key. Which caches store it at all:
	 * LiteSpeed Cache and server caches that key on the full URL do. WP Rocket
	 * and W3 Total Cache skip URLs with a query string by default. Cloudflare
	 * does not cache it without a Cache Rule, since its default caching goes
	 * by file extension.
	 *
	 * SEOPress does not purge the cached `?format=md` copy. When the post is
	 * edited, unpublished, made private, password-protected or trashed, a
	 * cache that purges by URL (the permalink only) keeps serving the old
	 * Markdown until the entry expires. The home page Markdown lists the
	 * latest posts and goes stale the same way. Only opt in with a cache that
	 * purges every URL of a post (by tag, for example) or keeps a short TTL.
	 *
	 * Requests from logged-in visitors, previews and password-protected posts
	 * stay uncacheable whatever this returns.
	 *
	 * @since 10.5.0
	 *
	 * @param bool         $cacheable Whether `?format=md` responses may be cached. Default false.
	 * @param WP_Post|null $post      The post being served, null for the home page.
	 */
	return (bool) apply_filters( 'seopress_agent_ready_markdown_query_cacheable', false, $post );
}

/**
 * Send the headers of a Markdown response.
 *
 * An uncacheable response is flagged to page caches first. When headers were
 * already sent, the Content-Type cannot be set any more, so the response is
 * kept out of page caches whatever was asked: a cache would otherwise store
 * the Markdown under the `text/html` type already sent.
 *
 * `Vary: Accept` is sent only when the Accept header is what turned the page
 * URL into Markdown. A `?format=md` response is the same whatever Accept the
 * request sends.
 *
 * @since 10.5.0
 *
 * @param bool   $cacheable Whether page caches may store the response.
 * @param string $trigger   What asked for Markdown, as returned by
 *                          seopress_agent_ready_markdown_trigger().
 *
 * @return void
 */
function seopress_agent_ready_send_markdown_headers( $cacheable, $trigger ) {
	$headers_sent = headers_sent();

	if ( ! $cacheable || $headers_sent ) {
		seopress_agent_ready_prevent_page_caching();
		nocache_headers();
	}

	$headers = array( 'Content-Type' => 'text/markdown; charset=utf-8' );

	if ( 'accept' === $trigger ) {
		$headers['Vary'] = 'Accept';
	}

	/**
	 * Filter the headers sent with the Markdown version of a page, besides
	 * the no-cache ones.
	 *
	 * @since 10.5.0
	 *
	 * @param array  $headers Header values, keyed by header name.
	 * @param string $trigger What asked for Markdown: 'query' for `?format=md`,
	 *                        'accept' for an `Accept: text/markdown` header.
	 */
	$headers = (array) apply_filters( 'seopress_agent_ready_markdown_headers', $headers, $trigger );

	if ( $headers_sent ) {
		return;
	}

	foreach ( $headers as $name => $value ) {
		header( $name . ': ' . $value );
	}
}

/**
 * Keep a Markdown response out of every full-page cache.
 *
 * An `Accept: text/markdown` request carries the canonical URL, byte for byte,
 * so a cache that keys on the URL alone stores the Markdown body under the key
 * the HTML belongs to and then serves it to every plain visitor until the cache
 * is purged. Reported on a LiteSpeed site where seven URLs answered
 * `Content-Type: text/markdown` to an ordinary browser.
 *
 * The `Cache-Control` headers sent alongside this do not prevent it: page
 * caches decide what to store through their own layer and do not defer to
 * headers PHP emits, and `Vary: Accept` only matters to caches that key on that
 * header, which these do not. So the request is flagged through the interfaces
 * they actually read.
 *
 * Called for every Markdown response that seopress_agent_ready_markdown_is_cacheable()
 * does not allow: the Accept variant always, `?format=md` unless the site opts
 * in. A request that asked for Markdown but falls back to HTML (an unpublished
 * or password-protected post) is left alone, so its HTML response stays
 * cacheable.
 *
 * @return void
 */
function seopress_agent_ready_prevent_page_caching() {
	// Read by WP Rocket, W3 Total Cache, WP Super Cache, Comet Cache and the
	// LiteSpeed Cache plugin, among others.
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}

	// LiteSpeed Cache's own control layer, which is what decides cacheability
	// when the plugin is active.
	do_action( 'litespeed_control_set_nocache', 'SEOPress: Markdown content negotiation' );

	// Same instruction for a LiteSpeed server running without the plugin, where
	// the action above has nobody listening.
	if ( ! headers_sent() ) {
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
	}
}

/* -----------------------------------------------------------------------------
 * Protocol Discovery: WebMCP tool registration
 * ---------------------------------------------------------------------------*/

/**
 * Build the WebMCP tool definitions registered on the frontend.
 *
 * Two tools wired to capabilities the site already has: site search
 * (REST `wp/v2/search`) and a Markdown fetch (the `?format=md` version of a
 * page).
 *
 * Filterable via `seopress_agent_ready_webmcp_tools`. The default execute
 * callbacks are matched by name on the JS side, so a tool added through
 * the filter must bring its own implementation by also filtering
 * `seopress_agent_ready_webmcp_extra_js`.
 *
 * @since 10.5.0 Split out of seopress_agent_ready_print_webmcp_script().
 *
 * @return array
 */
function seopress_agent_ready_get_webmcp_tools() {
	$tools = array(
		array(
			'name'        => 'search_site',
			'description' => sprintf(
				/* translators: %s: site name. */
				// wp/v2/search defaults to type=post and the call below does not
				// pass a type, so taxonomy terms never come back.
				__( 'Full-text search of %s. Returns a list of matching posts, pages and other public post types, each with its title, URL and post type.', 'wp-seopress-pro' ),
				get_bloginfo( 'name' )
			),
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'query' => array(
						'type'        => 'string',
						'description' => 'The search query.',
					),
				),
				'required'   => array( 'query' ),
			),
			'annotations' => array(
				// Reads the public search endpoint and changes nothing, so an
				// agent may call it without asking the visitor first.
				'readOnlyHint'         => true,
				// What comes back are titles of whatever public post types the
				// site has. On a site with a forum, reviews or any other
				// visitor-submitted post type, those were written by somebody
				// other than the site owner. We ship to sites we cannot inspect,
				// and under-declaring is the dangerous direction: it invites an
				// agent to trust text a stranger wrote.
				'untrustedContentHint' => true,
			),
		),
		array(
			'name'        => 'fetch_as_markdown',
			'description' => __( 'Fetch any public page on this site as Markdown. Returns the page body, converted to Markdown when the URL is a post, a page or the home page, and the raw response otherwise.', 'wp-seopress-pro' ),
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'url' => array(
						'type'        => 'string',
						'description' => 'Absolute URL of a public page on this site. URLs on another origin, and the WordPress admin, are refused.',
					),
				),
				'required'   => array( 'url' ),
			),
			'annotations' => array(
				'readOnlyHint'         => true,
				// Markdown negotiation only covers singular posts, pages and the
				// home page. Every other URL falls through to the rendered HTML,
				// which carries the comment thread.
				'untrustedContentHint' => true,
			),
		),
	);

	/**
	 * Filter the WebMCP tools registered on the frontend.
	 *
	 * @since 10.0.0
	 *
	 * @param array $tools The tool definitions.
	 */
	return apply_filters( 'seopress_agent_ready_webmcp_tools', $tools );
}

/**
 * Print a tiny inline WebMCP bootstrap on the frontend.
 *
 * Registers the tools from seopress_agent_ready_get_webmcp_tools() through
 * `document.modelContext.registerTool()`, the canonical entry point. The
 * `navigator.modelContext` alias is deprecated as of Chromium 150, and
 * `provideContext()` is no longer supported there, so reading only the old
 * surface meant registering nothing at all on a browser that ships WebMCP
 * today. Both are still accepted as a fallback, because the polyfills that
 * agent-readiness probes load are still on the old API.
 *
 * Behavior is a no-op for regular visitors: almost no browser exposes
 * `modelContext`, so the feature detect exits before touching anything.
 *
 * @return void
 */
function seopress_agent_ready_print_webmcp_script() {
	if ( is_admin() ) {
		return;
	}

	$tools = seopress_agent_ready_get_webmcp_tools();

	if ( empty( $tools ) || ! is_array( $tools ) ) {
		return;
	}

	// A tool description is author-controlled and ends up inside an inline
	// script tag. WordPress 6.5 to 6.9 print inline scripts as they are, so
	// JSON_HEX_TAG, which escapes `<` and `>`, is what keeps a `</script>` in
	// the data from closing the tag. Every value printed into the script below
	// goes through it for the same reason.
	$tools_json = wp_json_encode( $tools, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES );

	if ( false === $tools_json ) {
		return;
	}

	$search_url = esc_js( rest_url( 'wp/v2/search' ) );
	$extra_js   = (string) apply_filters( 'seopress_agent_ready_webmcp_extra_js', '' );

	// The two origins fetch_as_markdown is allowed to read, and the admin
	// prefix it is not. The home URL rather than the site URL, because that
	// is where the public pages live when WordPress is installed in a
	// subdirectory; both are compared so either spelling resolves.
	$allowed_origins = array();

	foreach ( array( home_url( '/' ), site_url( '/' ) ) as $candidate ) {
		$origin = wp_parse_url( $candidate );

		if ( empty( $origin['scheme'] ) || empty( $origin['host'] ) ) {
			continue;
		}

		$value = $origin['scheme'] . '://' . $origin['host'];

		if ( ! empty( $origin['port'] ) ) {
			$value .= ':' . $origin['port'];
		}

		$allowed_origins[ $value ] = true;
	}

	$origins_json = wp_json_encode( array_keys( $allowed_origins ), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES );
	// Untrailingslashed, because the JS below matches the directory itself as
	// well as everything under it. `/wp-admin` with no trailing slash reaches
	// the same screens through a redirect, and fetch() follows redirects.
	$admin_path = untrailingslashit( (string) wp_parse_url( admin_url( '/' ), PHP_URL_PATH ) );
	$login_path = (string) wp_parse_url( wp_login_url(), PHP_URL_PATH );

	if ( false === $origins_json ) {
		return;
	}

	$script  = '(function(){';
	// document.modelContext is the canonical entry point. navigator.modelContext
	// is the deprecated alias, kept here only for the polyfills that
	// agent-readiness probes inject.
	$script .= 'var ctx=(typeof document!=="undefined"&&document.modelContext)?document.modelContext:((typeof navigator!=="undefined"&&navigator.modelContext)?navigator.modelContext:null);';
	$script .= 'if(!ctx)return;';
	$script .= 'var tools=' . $tools_json . ';';
	$script .= 'var allowedOrigins=' . $origins_json . ';';
	// Lowercased here and decoded on the JS side, so the comparison matches
	// what the server resolves: `/%77p-admin/` is `/wp-admin/` to the web
	// server, and so is `/WP-ADMIN/` on a case-insensitive filesystem.
	$script .= 'var adminPath=' . wp_json_encode( strtolower( $admin_path ), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';';
	$script .= 'var loginPath=' . wp_json_encode( strtolower( $login_path ), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';';
	// The schema says "a public page on this site"; nothing enforced it, so a
	// tool call could read any same-origin URL in the visitor's own session,
	// wp-admin included when that visitor is signed in, and hand the body to
	// the agent. Resolve the argument and refuse anything outside the public
	// site.
	// An empty argument is a malformed call, not a request for the current
	// page: new URL("", location.href) resolves to whatever page the visitor
	// is on, which would be fetched and returned with nothing to say so.
	$script .= 'function allowed(u){if(!u)return false;try{var p=new URL(u,location.href);';
	// The origin comparison carries the scheme, so it also settles the
	// protocol: a javascript:, data: or file: URL has an opaque origin and
	// never matches. No separate protocol test to keep in step.
	$script .= 'if(allowedOrigins.indexOf(p.origin)===-1)return false;';
	// A malformed escape makes decodeURIComponent() throw, which the catch
	// turns into a refusal.
	$script .= 'var path=decodeURIComponent(p.pathname).toLowerCase();';
	$script .= 'if(adminPath&&(path===adminPath||path.indexOf(adminPath+"/")===0))return false;';
	$script .= 'if(loginPath&&path===loginPath)return false;';
	$script .= 'return p.href;}catch(e){return false;}}';
	$script .= 'tools.forEach(function(t){';
	$script .= 'if(t.name==="search_site"){t.execute=async function(a){var q=(a&&a.query)||"";var r=await fetch("' . $search_url . '?search="+encodeURIComponent(q));if(!r.ok)return{error:"search failed",status:r.status};return{results:await r.json()};};}';
	// The path check above only sees the URL the agent asked for, and fetch()
	// follows redirects: core sends /dashboard and /admin to wp-admin, and on a
	// subdirectory install the root /wp-admin as well. So the request goes out
	// without credentials, which gets the page a signed-out visitor sees and
	// ignores any Set-Cookie on the way (a wp-login.php?reauth=1 hop would
	// otherwise sign the visitor out), and the URL it ended on is checked again
	// before the body is handed over.
	// The tool asks for `?format=md`, which serves Markdown whatever the
	// seopress_agent_ready_markdown_accept_negotiation filter says, and which
	// a page cache keyed on the URL alone does not answer with the HTML page.
	$script .= 'else if(t.name==="fetch_as_markdown"){t.execute=async function(a){var u=allowed((a&&a.url)||"");if(!u)return{error:"refused: not a public URL on this site"};var m=new URL(u);m.searchParams.set("format","md");u=m.href;var r=await fetch(u,{credentials:"omit",headers:{"Accept":"text/markdown"}});if(!allowed(r.url))return{error:"refused: redirected away from the public site"};return{contentType:r.headers.get("content-type")||"",body:await r.text()};};}';
	$script .= '});';

	if ( '' !== $extra_js ) {
		$script .= $extra_js;
	}

	// registerTool() per tool is the current API. provideContext() was removed
	// from the spec, so it is only reached on a polyfill that predates the
	// change.
	$script .= 'if(typeof ctx.registerTool==="function"){tools.forEach(function(t){try{ctx.registerTool(t);}catch(e){}});}';
	$script .= 'else if(typeof ctx.provideContext==="function"){try{ctx.provideContext({tools:tools});}catch(e){}}';
	$script .= '})();';

	// No function_exists() guard: wp_print_inline_script_tag() has shipped
	// since WordPress 5.7 and the plugin requires 6.5, so the raw-echo
	// fallback this used to carry could never run.
	wp_print_inline_script_tag( $script, array( 'id' => 'seopress-webmcp' ) );
}
add_action( 'wp_footer', 'seopress_agent_ready_print_webmcp_script', 99 );

/* -----------------------------------------------------------------------------
 * Protocol Discovery: /.well-known/mcp.json and /.well-known/api-catalog
 * ---------------------------------------------------------------------------*/

/**
 * Build the default MCP Server Card payload.
 *
 * Conforms to the MCP discovery shape expected by validators: a
 * top-level `serverInfo` object with `name` + `version`, a
 * `protocolVersion`, and a `capabilities` map. We expose the WordPress
 * REST API as the "resource" capability so agents have a real endpoint
 * to call, and keep the human-friendly metadata (homepage, description,
 * resources list) alongside.
 *
 * @return array
 */
function seopress_agent_ready_get_mcp_card() {
	$site_name        = (string) get_bloginfo( 'name' );
	$site_description = (string) get_bloginfo( 'description' );

	$card = array(
		'schemaVersion'   => '2025-06-18',
		'protocolVersion' => '2025-06-18',
		'name'            => $site_name,
		'version'         => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '1.0.0',
		'description'     => $site_description,
		'homepage'        => home_url( '/' ),
		'serverInfo'      => array(
			'name'    => $site_name,
			'version' => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '1.0.0',
		),
		'capabilities'    => array(
			'resources' => array(
				'listChanged' => false,
			),
		),
		'resources'       => array(
			array(
				'name' => 'sitemap',
				'uri'  => home_url( '/sitemaps.xml' ),
				'mimeType' => 'application/xml',
			),
			array(
				'name' => 'llms',
				'uri'  => home_url( '/llms.txt' ),
				'mimeType' => 'text/plain',
			),
			array(
				'name' => 'api-catalog',
				'uri'  => home_url( '/.well-known/api-catalog' ),
				'mimeType' => 'application/json',
			),
			array(
				'name' => 'agent-skills',
				'uri'  => home_url( '/.well-known/agent-skills/index.json' ),
				'mimeType' => 'application/json',
			),
			array(
				'name' => 'rest-api',
				'uri'  => rest_url(),
				'mimeType' => 'application/json',
			),
		),
		'servers'         => array(),
	);

	return apply_filters( 'seopress_agent_ready_mcp_card', $card );
}

/**
 * Build the default A2A Agent Card payload (Agent2Agent protocol).
 *
 * Lightweight description of the site as an "agent" peers can talk to.
 * For non-application sites this mostly mirrors the MCP card's
 * identity fields but uses the A2A schema names ('agent', 'skills',
 * 'capabilities') so the A2A discovery probe finds something valid.
 *
 * @return array
 */
function seopress_agent_ready_get_a2a_agent_card() {
	$site_name        = (string) get_bloginfo( 'name' );
	$site_description = (string) get_bloginfo( 'description' );

	$card = array(
		'schemaVersion' => '2025-06-18',
		'name'          => $site_name,
		'description'   => $site_description,
		'url'           => home_url( '/' ),
		'version'       => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '1.0.0',
		'capabilities'  => array(
			'streaming'             => false,
			'pushNotifications'     => false,
			'stateTransitionHistory' => false,
		),
		'supportedInterfaces' => array(
			array(
				'transport' => 'HTTP+JSON',
				'url'       => rest_url(),
			),
			array(
				'transport' => 'text/markdown',
				'url'       => add_query_arg( 'format', 'md', home_url( '/' ) ),
			),
		),
		'defaultInputModes'  => array( 'text/plain' ),
		'defaultOutputModes' => array( 'text/markdown', 'text/html' ),
		'skills'             => array(
			array(
				'id'          => 'search',
				'name'        => 'Site search',
				'description' => 'Full-text search of the site content.',
				'tags'        => array( 'search' ),
				'examples'    => array( '?s=hello' ),
			),
			array(
				'id'          => 'fetch-markdown',
				'name'        => 'Fetch page as Markdown',
				'description' => 'Return any public page as a Markdown document.',
				'tags'        => array( 'content', 'markdown' ),
			),
		),
	);

	return apply_filters( 'seopress_agent_ready_a2a_agent_card', $card );
}

/**
 * Build the default API Catalog payload (RFC 9727-style).
 *
 * Points agents to the WordPress REST API root, where they can
 * auto-discover available endpoints via the standard WP API index.
 *
 * @return array
 */
function seopress_agent_ready_get_api_catalog() {
	$catalog = array(
		'linkset' => array(
			array(
				'anchor' => home_url( '/' ),
				'service-desc' => array(
					array(
						'href' => rest_url(),
						'type' => 'application/json',
					),
				),
			),
		),
	);

	return apply_filters( 'seopress_agent_ready_api_catalog', $catalog );
}

/**
 * Build the default Agent Skills index payload.
 *
 * Conforms to the Agent Skills v0.2.0 index format
 * (https://agentskills.io). The index lists each skill's id and the
 * URI of its individual descriptor. Sites that expose richer
 * capabilities can extend this via the
 * 'seopress_agent_ready_agent_skills' filter.
 *
 * @return array
 */
function seopress_agent_ready_get_agent_skills() {
	$skills_base = home_url( '/.well-known/agent-skills' );

	$index = array(
		'schemaVersion' => '0.2.0',
		'name'          => (string) get_bloginfo( 'name' ),
		'description'   => (string) get_bloginfo( 'description' ),
		'skills'        => array(
			array(
				'id'          => 'search',
				'name'        => 'Site search',
				'description' => 'Full-text search of the site content.',
				'uri'         => $skills_base . '/search.json',
			),
			array(
				'id'          => 'fetch-markdown',
				'name'        => 'Fetch page as Markdown',
				'description' => 'Return any public page as a Markdown document.',
				'uri'         => $skills_base . '/fetch-markdown.json',
			),
		),
	);

	return apply_filters( 'seopress_agent_ready_agent_skills', $index );
}

/**
 * Build the descriptor payload for an individual agent skill.
 *
 * @param string $skill_id Skill identifier (e.g. 'search', 'fetch-markdown').
 * @return array|null Skill descriptor, or null if unknown.
 */
function seopress_agent_ready_get_agent_skill_descriptor( $skill_id ) {
	$descriptors = array(
		'search'         => array(
			'schemaVersion' => '0.2.0',
			'id'            => 'search',
			'name'          => 'Site search',
			'description'   => 'Full-text search of the site content.',
			'invocation'    => array(
				'method' => 'GET',
				'url'    => add_query_arg( 's', '{query}', home_url( '/' ) ),
			),
			'parameters'    => array(
				'query' => array(
					'type'        => 'string',
					'description' => 'The search query.',
					'required'    => true,
				),
			),
		),
		'fetch-markdown' => array(
			'schemaVersion' => '0.2.0',
			'id'            => 'fetch-markdown',
			'name'          => 'Fetch page as Markdown',
			'description'   => 'Return any public page as a Markdown document.',
			'invocation'    => array(
				'method' => 'GET',
				'url'    => '{page_url}?format=md',
				'accept' => 'text/markdown',
			),
			'parameters'    => array(
				'page_url' => array(
					'type'        => 'string',
					'description' => 'Absolute URL of a page on this site.',
					'required'    => true,
				),
			),
		),
	);

	$descriptors = apply_filters( 'seopress_agent_ready_agent_skill_descriptors', $descriptors );

	return isset( $descriptors[ $skill_id ] ) ? $descriptors[ $skill_id ] : null;
}

/**
 * Serve virtual /.well-known/* endpoints for agent discovery.
 *
 * @param bool         $do_parse         Whether to parse the request.
 * @param WP           $wp               Current WordPress environment instance.
 * @param array|string $extra_query_vars Extra passed query variables.
 *
 * @return bool
 */
function seopress_agent_ready_serve_well_known( $do_parse, $wp, $extra_query_vars ) {
	$request_uri = seopress_agent_ready_request_uri();

	if ( '' === $request_uri || false === strpos( $request_uri, '.well-known/' ) ) {
		return $do_parse;
	}

	$home_path = wp_parse_url( home_url(), PHP_URL_PATH );
	$home_path = $home_path ? trim( $home_path, '/' ) : '';

	$request_path = trim( (string) wp_parse_url( $request_uri, PHP_URL_PATH ), '/' );

	if ( '' !== $home_path && 0 === strpos( $request_path, $home_path . '/' ) ) {
		$request_path = substr( $request_path, strlen( $home_path ) + 1 );
	}

	$routes = array(
		'.well-known/mcp.json'                => 'seopress_agent_ready_get_mcp_card',
		'.well-known/api-catalog'             => 'seopress_agent_ready_get_api_catalog',
		'.well-known/agent-card.json'         => 'seopress_agent_ready_get_a2a_agent_card',
		'.well-known/agent-skills/index.json' => 'seopress_agent_ready_get_agent_skills',
		// Back-compat for the v0.1 path that shipped in 9.7.x.
		'.well-known/agent-skills.json'       => 'seopress_agent_ready_get_agent_skills',
	);

	$payload = null;

	if ( isset( $routes[ $request_path ] ) ) {
		$payload = call_user_func( $routes[ $request_path ] );
	} elseif ( preg_match( '#^\.well-known/agent-skills/([a-z0-9_\-]+)\.json$#i', $request_path, $m ) ) {
		$payload = seopress_agent_ready_get_agent_skill_descriptor( $m[1] );
	}

	if ( null === $payload ) {
		return $do_parse;
	}

	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'X-Robots-Tag: noindex' );

	$cors_origin = apply_filters( 'seopress_agent_ready_well_known_cors_origin', '*', $request_path );
	if ( is_string( $cors_origin ) && '' !== $cors_origin && false === strpbrk( $cors_origin, "\r\n\0" ) ) {
		header( 'Access-Control-Allow-Origin: ' . $cors_origin );
	}

	echo wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );

	exit;
}
add_filter( 'do_parse_request', 'seopress_agent_ready_serve_well_known', 0, 3 );

/* -----------------------------------------------------------------------------
 * Discoverability helper: AI bots robots.txt preset
 * ---------------------------------------------------------------------------*/

/**
 * Return a recommended robots.txt block listing common AI crawlers.
 *
 * Split between "training" bots (disallowed by default) and
 * "answer engine" bots used for live citations (allowed by default).
 * Sites can copy/paste this block into SEO > PRO > robots.txt,
 * or retrieve it programmatically via the filter below.
 *
 * @return string
 */
function seopress_agent_ready_get_ai_bots_robots_block() {
	$training_bots = array(
		'GPTBot',
		'Google-Extended',
		'Applebot-Extended',
		'ClaudeBot',
		'CCBot',
		'anthropic-ai',
		'Bytespider',
		'Amazonbot',
		'FacebookBot',
		'Meta-ExternalAgent',
		'cohere-ai',
		'Diffbot',
		'Omgili',
		'PerplexityBot-Train',
	);

	$answer_bots = array(
		'OAI-SearchBot',
		'ChatGPT-User',
		'PerplexityBot',
		'YouBot',
		'Google-CloudVertexBot',
	);

	$lines = array( '# AI bot rules (generated by SEOPress)' );

	foreach ( $training_bots as $bot ) {
		$lines[] = 'User-agent: ' . $bot;
		$lines[] = 'Disallow: /';
		$lines[] = '';
	}

	foreach ( $answer_bots as $bot ) {
		$lines[] = 'User-agent: ' . $bot;
		$lines[] = 'Allow: /';
		$lines[] = '';
	}

	$block = implode( "\n", $lines );

	return apply_filters( 'seopress_agent_ready_ai_bots_robots_block', $block, $training_bots, $answer_bots );
}
