<?php

namespace SEOPressPro\Services;

defined( 'ABSPATH' ) || exit;


class Redirection {
	protected $cachePageByTitle = array();

	public function getPageByTitle( $title, $output, $post_type ) {
		// An empty title is not a lookup key. Both queries below compare
		// `post_title` to it directly, so they answer with whatever row happens
		// to carry an empty title — and rows like that exist: `processCreate()`
		// stores one whenever `normalize_origin()` reduces the input to nothing,
		// which `/`, a bare domain and any non-Latin path all do.
		//
		// The front-end matcher reaches here with an empty key on the homepage:
		// a request carrying only query parameters has no path, and the pass
		// that ignores the parameters then has nothing left to match on. The
		// visitor was redirected to that unrelated row's destination, so
		// `/?utm_source=…` and `/?fbclid=…` left the homepage while `/` itself
		// stayed put.
		//
		// Trimmed, because `WP_Query` trims `title` before testing it and a
		// whitespace-only key degrades exactly the same way.
		$title = (string) $title;

		if ( '' === trim( $title ) ) {
			return false;
		}

		if ( isset( $this->cachePageByTitle[ $title ] ) ) {
			return $this->cachePageByTitle[ $title ];
		}

		global $wpdb;

		$post_type = isset( $post_type ) ? $post_type : 'seopress_404';
		$output    = isset( $output ) ? $output : OBJECT;

		$metaValueByLoggedIn = \is_user_logged_in() ? 'only_logged_in' : 'only_not_logged_in';

		$sql = $wpdb->prepare(
			"
			SELECT ID
			FROM $wpdb->posts
			INNER JOIN $wpdb->postmeta
			ON ( $wpdb->posts.ID = $wpdb->postmeta.post_id )
            INNER JOIN $wpdb->postmeta AS mt1
            ON ( $wpdb->posts.ID = mt1.post_id )
			WHERE 1=1
			AND ( ( $wpdb->postmeta.meta_key = '_seopress_redirections_enabled'
			AND $wpdb->postmeta.meta_value = 'yes' ) )
			AND post_title = %s
			AND post_type = %s
			AND post_status = 'publish'
            AND ( ( mt1.meta_key = '_seopress_redirections_logged_status'
            AND mt1.meta_value = %s )
            OR ( mt1.meta_key = '_seopress_redirections_logged_status'
            AND mt1.meta_value = 'both' ) )
		",
			$title,
			$post_type,
			$metaValueByLoggedIn
		);

		$page = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql is the prepared statement built above.
		if ( isset( $page ) ) {
			$this->cachePageByTitle[ $title ] = get_post( $page, $output );
			return $this->cachePageByTitle[ $title ];
		}

		$sql = $wpdb->prepare(
			"
				SELECT ID
				FROM $wpdb->posts
				WHERE 1=1
				AND post_title = %s
				AND post_type = %s
			",
			$title,
			$post_type
		);

		$page = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql is the prepared statement built above.

		if ( isset( $page ) ) {
			$this->cachePageByTitle[ $title ] = get_post( $page, $output );
		} else {
			$this->cachePageByTitle[ $title ] = false;
		}

		return $this->cachePageByTitle[ $title ];
	}

	/**
	 * What getPageByTitle() finds for the first of several titles that has a
	 * redirection, in one or two queries instead of two per title.
	 *
	 * On a site with `/index.php/%postname%/` permalinks every request goes
	 * through `index.php`, and its forms were looked up one by one: nearly
	 * twenty more queries on each page view that matches no redirection.
	 * See #1986.
	 *
	 * @since 10.5.0
	 *
	 * @param string[] $titles    Titles, in the order getPageByTitle() would try them.
	 * @param string   $post_type Post type.
	 *
	 * @return \WP_Post|false
	 */
	public function get_first_page_by_titles( $titles, $post_type = 'seopress_404' ) {
		$pending = array();
		foreach ( (array) $titles as $title ) {
			$title = (string) $title;
			if ( '' === trim( $title ) || in_array( $title, $pending, true ) ) {
				continue;
			}

			// Answered earlier in this request, and no title before it was.
			if ( empty( $pending ) && isset( $this->cachePageByTitle[ $title ] ) ) {
				if ( $this->cachePageByTitle[ $title ] ) {
					return $this->cachePageByTitle[ $title ];
				}
				continue;
			}

			$pending[] = $title;
		}

		if ( empty( $pending ) ) {
			return false;
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $pending ), '%s' ) );
		$logged_in    = \is_user_logged_in() ? 'only_logged_in' : 'only_not_logged_in';

		// The first query of getPageByTitle(): an enabled redirection for the
		// visitor. FIELD() gives the position of the title in the list.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $placeholders only holds %s, and the front end has to read the current rows.
		$enabled = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT p.ID, FIELD( p.post_title, {$placeholders} ) AS position
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} m ON p.ID = m.post_id
				INNER JOIN {$wpdb->postmeta} mt1 ON p.ID = mt1.post_id
				WHERE m.meta_key = '_seopress_redirections_enabled'
				AND m.meta_value = 'yes'
				AND p.post_title IN ( {$placeholders} )
				AND p.post_type = %s
				AND p.post_status = 'publish'
				AND mt1.meta_key = '_seopress_redirections_logged_status'
				AND mt1.meta_value IN ( %s, 'both' )
				ORDER BY position ASC, p.ID ASC
				LIMIT 1",
				array_merge( $pending, $pending, array( $post_type, $logged_in ) )
			)
		);

		// Its second query, any post with the title, answers for a title only
		// when the first one found nothing for it, so it only needs to look at
		// the titles before the one found above.
		$position = $enabled ? (int) $enabled->position : 0;
		$before   = $position > 0 ? array_slice( $pending, 0, $position - 1 ) : $pending;
		$any    = null;
		if ( ! empty( $before ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $before ), '%s' ) );
			$any          = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT ID, FIELD( post_title, {$placeholders} ) AS position
					FROM {$wpdb->posts}
					WHERE post_title IN ( {$placeholders} )
					AND post_type = %s
					ORDER BY position ASC, ID ASC
					LIMIT 1",
					array_merge( $before, $before, array( $post_type ) )
				)
			);
		}
		// phpcs:enable

		$found = $any ? $any : $enabled;

		return $found ? get_post( (int) $found->ID ) : false;
	}

	public function update404CounterById( $id ) {
		$counter = (int) get_post_meta( $id, 'seopress_404_count', true );

		$stop_counter = apply_filters( 'seopress_stop_counter_redirects', false );

		if ( $stop_counter === false ) {
			update_post_meta( $id, 'seopress_404_count', ++$counter );
		}

		// Update last time requested
		$stop_date = apply_filters( 'seopress_stop_last_date_request_redirects', false );

		if ( $stop_date === false ) {
			update_post_meta( $id, '_seopress_404_redirect_date_request', time() );
		}
	}

	/**
	 * The candidates already computed, with their trailing slash flipped.
	 *
	 * Only the path is touched: the query string keeps its place, and the root is
	 * left alone rather than turned into a double slash. Anything already tried is
	 * dropped, so a pattern is never tested twice against the same string.
	 *
	 * @param array $candidate_groups Groups of candidates already built.
	 *
	 * @return array The extra candidates, possibly empty.
	 */
	private function get_trailing_slash_candidates( $candidate_groups ) {
		$seen    = array();
		$flipped = array();

		foreach ( $candidate_groups as $group ) {
			foreach ( (array) $group as $candidate ) {
				if ( ! is_string( $candidate ) || '' === $candidate ) {
					continue;
				}

				$seen[ $candidate ] = true;

				$separator = strpos( $candidate, '?' );
				$path      = false === $separator ? $candidate : substr( $candidate, 0, $separator );
				$query     = false === $separator ? '' : substr( $candidate, $separator );

				// The root is already a single slash in both shapes.
				if ( '' === $path || '/' === $path ) {
					continue;
				}

				$variant = '/' === substr( $path, -1 )
					? rtrim( $path, '/' )
					: $path . '/';

				// Trimming can empty the path, which is the root again.
				if ( '' === $variant ) {
					continue;
				}

				$flipped[] = $variant . $query;
			}
		}

		return array_values( array_diff( array_unique( $flipped ), array_keys( $seen ) ) );
	}

	/**
	 * Additional URL forms already supported by the literal matcher.
	 *
	 * Keep these in separate fallback groups so existing regex matches retain
	 * priority. Parse before decoding to preserve non-Latin paths and encoded
	 * question marks, and keep the installation path supplied by each plugin.
	 *
	 * @return array[] Candidates with a query, followed by queryless paths.
	 */
	private function get_multilingual_regex_candidates() {
		$urls = array();
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$original_home = static function ( $localized_url, $original_url ) {
				return $original_url;
			};
			add_filter( 'wpml_get_home_url', $original_home, 20, 2 );
			try {
				$urls[] = add_query_arg( wp_unslash( $_SERVER['QUERY_STRING'] ?? '' ), '', home_url( seopress_pro_requested_path() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() strips percent-encoded sequences, which would corrupt the query string this URL is rebuilt from and matched against.
			} finally {
				remove_filter( 'wpml_get_home_url', $original_home, 20 );
			}
		}
		if ( function_exists( 'weglot_get_current_full_url' ) ) {
			// Built from REQUEST_URI, which WordPress slashes.
			$urls[] = wp_unslash( weglot_get_current_full_url() );
		}

		$with_query = array();
		$paths      = array();
		foreach ( $urls as $url ) {
			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}
			$parts = seopress_pro_parse_url_decoded( $url );
			if ( ! is_array( $parts ) ) {
				continue;
			}
			$path = ! empty( $parts['path'] ) ? $parts['path'] : '/';
			$with_query[] = apply_filters( 'redirection_get_current_url', $path . ( ! empty( $parts['query'] ) ? '?' . $parts['query'] : '' ) );
			$paths[]      = apply_filters( 'redirection_get_current_url', $path );
		}
		return array( array_unique( $with_query ), array_unique( $paths ) );
	}

	/**
	 *
	 * @param array $options ["only_uri", "keep_home_path"]
	 * @return string
	 */
	public function getCurrentUrl( $options = array() ) {
		$currentUrl = home_url( seopress_pro_requested_path() );
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$currentUrl = untrailingslashit( $currentUrl );
		}

		$currentUrl = add_query_arg( wp_unslash( $_SERVER['QUERY_STRING'] ?? '' ), '', $currentUrl ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() strips percent-encoded sequences, which would corrupt the query string this URL is rebuilt from and matched against.

		// Parsed before being decoded: parse_url() replaces every C1 byte with
		// an underscore, so decoding first turned `остров` into `о_ _ ов` and
		// no non-Latin pattern could ever match. See
		// seopress_pro_parse_url_decoded().
		$currentUrlParse = seopress_pro_parse_url_decoded( $currentUrl );

		if ( isset( $options['only_uri'] ) && $options['only_uri'] ) {
			if ( isset( $currentUrlParse['path'] ) ) {
				// Without the path the site is served from: home_url() adds it
				// back, and both the stored origins and the URL tester work
				// without it. See seopress_pro_strip_home_path().
				//
				// `keep_home_path` asks for it left on, which is the shape a
				// pattern anchored on a subsite (`^/fr/support/`) was written
				// against. checkRegexRedirect() tries both.
				$currentUrl = empty( $options['keep_home_path'] )
					? seopress_pro_strip_home_path( $currentUrlParse['path'] )
					: $currentUrlParse['path'];
				if ( '' === $currentUrl ) {
					$currentUrl = '/';
				}
			} else {
				$currentUrl = '/';
			}

			if ( empty( $options['without_query'] ) && isset( $currentUrlParse['query'] ) && ! empty( $currentUrlParse['query'] ) ) {
				$currentUrl .= '?' . $currentUrlParse['query'];
			}
		} else {
			// The full URL keeps its previous shape: decoded, and escaped the
			// same way, so callers that log or redirect on it are unchanged.
			$currentUrl = htmlspecialchars( rawurldecode( $currentUrl ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );
		}

		if ( isset( $options['with_query_params'] ) && $options['with_query_params'] && isset( $_SERVER['QUERY_STRING'] ) ) {
			$currentUrl = add_query_arg( wp_unslash( $_SERVER['QUERY_STRING'] ), '', $currentUrl ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() strips percent-encoded sequences, which would corrupt the query string this URL is rebuilt from and matched against.
		}

		return apply_filters( 'redirection_get_current_url', $currentUrl );
	}

	/**
	 * Turn a stored redirection pattern into a usable PCRE expression.
	 *
	 * The delimiter is `#`, not `/`, so a pattern full of slashes needs no
	 * mangling before it can be compiled. We used to wrap patterns in `/…/`
	 * and escape every `/` on the way in, which broke the moment a user
	 * escaped one themselves: `\/it` became `\\/it`, a literal backslash
	 * followed by a slash, and the redirection quietly stopped matching
	 * anything. Both `/it` and `\/it` now compile to the same thing.
	 *
	 * A `#` inside the pattern is escaped, unless the user already escaped it.
	 *
	 * Matching stays case-insensitive, as it has always been.
	 *
	 * @param string $pattern Pattern as stored on the redirection.
	 *
	 * @return string A delimited, case-insensitive PCRE pattern.
	 */
	public function buildRegexPattern( $pattern ) {
		$escaped = preg_replace_callback(
			'~(?<!\\\\)#~',
			static function () {
				return '\\#';
			},
			(string) $pattern
		);

		return '#' . $escaped . '#i';
	}

	/**
	 * The regex redirections this request is allowed to be matched against.
	 *
	 * Whether a redirection is enabled belongs in this query, not after the
	 * match. The scan stops at the first pattern that answers, and
	 * handleRedirectionWithId() then returns without redirecting when that
	 * redirection turns out to be disabled - so a disabled rule did not merely
	 * fail to fire, it consumed the request. Two things followed from that:
	 *
	 * - a matched-but-disabled rule left the visitor on a bare 404, with no
	 *   header and nothing in the logs to explain it;
	 * - when two patterns overlapped, a disabled rule earlier in the scan order
	 *   won the match and the enabled rule after it never ran. A site could
	 *   have a correct, enabled redirection that simply never fired.
	 *
	 * A CSV import is the usual way to end up with one, since an empty
	 * `Enabled` column is imported faithfully as off. See #1696.
	 *
	 * This is the clause the REST "Test a URL" endpoint has always filtered on,
	 * which is what made the tester report "no match" on a URL the site was
	 * 404ing with no explanation.
	 *
	 * Neither the term cache nor the meta of every candidate is primed: this
	 * runs on every 404 the front-end serves, only the matched redirection's
	 * meta is ever read, and the categories are an admin-screen concern.
	 *
	 * @return \WP_Post[] Enabled regex redirections, in scan order.
	 */
	public function getRegexRedirections() {
		return get_posts(
			array(
				'post_type'              => 'seopress_404',
				'post_status'            => 'publish',
				'meta_query'             => array(
					array(
						'key'   => '_seopress_redirections_enabled_regex',
						'value' => 'yes',
					),
					array(
						'key'   => '_seopress_redirections_enabled',
						'value' => 'yes',
					),
					array(
						'relation' => 'OR',
						array(
							'key'   => '_seopress_redirections_logged_status',
							'value' => \is_user_logged_in() ? 'only_logged_in' : 'only_not_logged_in',
						),
						array(
							'key'   => '_seopress_redirections_logged_status',
							'value' => 'both',
						),
					),
				),
				'posts_per_page'         => -1,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
	}

	public function checkRegexRedirect() {
		$redirectionsWithRegex = $this->getRegexRedirections();

		if ( empty( $redirectionsWithRegex ) ) {
			return;
		}

		// Both shapes of the request, for the same reason the exact matcher
		// looks an origin up twice: a pattern written against a subsite or a
		// subdirectory install carries that path (`^/fr/support/`), and one
		// written from the 404 log does not. The canonical shape is tried
		// first, so a pattern that already matched keeps winning.
		$currentUrls = array( $this->getCurrentUrl( array( 'only_uri' => true ) ) );

		$currentUrlWithHomePath = $this->getCurrentUrl(
			array(
				'only_uri'       => true,
				'keep_home_path' => true,
			)
		);

		if ( ! in_array( $currentUrlWithHomePath, $currentUrls, true ) ) {
			$currentUrls[] = $currentUrlWithHomePath;
		}

		$candidate_groups = array( $currentUrls );
		if ( ! empty( $_SERVER['QUERY_STRING'] ) ) {
			$paths = array();
			foreach ( array( false, true ) as $keep_home_path ) {
				$paths[] = $this->getCurrentUrl( array(
					'only_uri'       => true,
					'keep_home_path' => $keep_home_path,
					'without_query'  => true,
				) );
			}
			$candidate_groups[] = array_unique( $paths );
		}

		// WP::parse_request() removed `index.php` from the request, so a
		// pattern written against the URL as visitors type it
		// (`^/index\.php\?route=`) needs it put back. Last, so that nothing
		// already matching is diverted. See #1986.
		$index_php_groups = seopress_pro_request_is_through_index_php()
			? $this->get_index_php_candidate_groups( $candidate_groups )
			: array();

		$candidate_groups = array_merge( $candidate_groups, $this->get_multilingual_regex_candidates(), $index_php_groups );

		$result = $this->match_regex_candidates( $candidate_groups, $redirectionsWithRegex );
		if ( null === $result ) {
			return;
		}
		$redirectionMatch = $result['redirection'];
		$matches          = $result['matches'];

		$query_param = get_post_meta( $redirectionMatch->ID, '_seopress_redirections_param', true );

		$this->handleRedirectionWithId(
			$redirectionMatch->ID,
			array(
				'init_url'    => $this->getCurrentUrl(
					array(
						'with_query_params' => $query_param === 'with_ignored_param',
					)
				),
				'query_param' => 'regex',
				'matches'     => $matches,
			)
		);
	}

	/**
	 * The same request forms with `index.php` put back in front.
	 *
	 * @since 10.5.0
	 *
	 * @param array[] $candidate_groups Ordered groups of request forms.
	 *
	 * @return array[] One group per input group, in the same order.
	 */
	public function get_index_php_candidate_groups( $candidate_groups ) {
		$home_path = seopress_pro_home_path_segment();

		$groups = array();
		foreach ( $candidate_groups as $candidates ) {
			$forms = array();
			foreach ( (array) $candidates as $candidate ) {
				$candidate = (string) $candidate;
				$separator = strpos( $candidate, '?' );
				$path      = false === $separator ? $candidate : substr( $candidate, 0, $separator );
				$query     = false === $separator ? '' : substr( $candidate, $separator );
				$stripped  = seopress_pro_strip_home_path( $path );

				// `index.php` sits after the install path: `/blog/index.php?a=1`.
				$forms[] = ( '' !== $home_path && $stripped !== $path )
					? '/' . $home_path . seopress_pro_add_index_php( '/' . ltrim( $stripped, '/' ) . $query )
					: seopress_pro_add_index_php( $candidate );
			}
			$groups[] = array_values( array_unique( $forms ) );
		}

		return $groups;
	}

	/**
	 * Select a regex rule without redirecting or updating its hit counter.
	 *
	 * Candidate groups are tried before rule order: existing query and path
	 * matches retain priority over the trailing-slash fallback.
	 *
	 * Each candidate is tried with its HTML entities decoded first. The query
	 * reaches here escaped by seopress_pro_parse_url_decoded(), so a pattern
	 * containing `&` was run against `a=1&amp;b=2` and never matched, while the
	 * inline tester of the editor, which works on the raw URL, said it did. The
	 * escaped form is still tried after it, for patterns written against it:
	 * the `&(amp;)?` workaround, or an origin saved by a user without
	 * `unfiltered_html`, whose `&` kses stored as `&amp;`. See #1986.
	 *
	 * @param array      $candidate_groups Ordered groups of request forms.
	 * @param \WP_Post[] $redirections     Eligible rules in scan order.
	 * @return array|null The matching post and capture groups, or no match.
	 */
	public function match_regex_candidates( $candidate_groups, $redirections ) {
		$slash_variants = $this->get_trailing_slash_candidates( $candidate_groups );
		if ( ! empty( $slash_variants ) ) {
			$candidate_groups[] = $slash_variants;
		}

		foreach ( $candidate_groups as $candidates ) {
			$forms = array();
			foreach ( $candidates as $candidate ) {
				$forms[] = htmlspecialchars_decode( (string) $candidate, ENT_QUOTES | ENT_HTML401 );
				$forms[] = (string) $candidate;
			}
			$forms = array_values( array_unique( $forms ) );

			foreach ( $redirections as $redirection ) {
				$regex = $this->buildRegexPattern( $redirection->post_title );
				foreach ( $forms as $candidate ) {
					$matches = array();
					// Invalid user patterns are ignored by both the frontend and tester.
					if ( 1 === @preg_match( $regex, $candidate, $matches ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						return array(
							'redirection' => $redirection,
							'matches'     => $matches,
						);
					}
				}
			}
		}
		return null;
	}

	/**
	 * The destination of a regex redirection, with its captures resolved.
	 *
	 * A destination starting with `$` is left as it is stored.
	 *
	 * @since 10.5.0
	 *
	 * @param string $destination Stored destination.
	 * @param array  $matches     Captures of the matched pattern.
	 *
	 * @return string
	 */
	public function resolve_regex_destination( $destination, $matches ) {
		if ( 0 === \strpos( (string) $destination, '$' ) ) {
			return $destination;
		}

		return $this->replaceRegexPatternMatches( $destination, $matches );
	}

	protected function replaceRegexPatternMatches( $url, $matches ) {
		// A named group is in $matches twice, under its name and its number.
		$maxI = count( array_filter( array_keys( $matches ), 'is_int' ) ) - 1;
		for ( $i = 1; $i <= $maxI; $i++ ) {
			if ( strpos( $url, \sprintf( '$%d', $i ) ) === false ) {
				continue;
			}

			$url = str_replace( '$' . $i, $matches[ $i ], $url );
		}

		return $url;
	}

	/**
	 * Whether the front end sends a regex redirection to its resolved destination.
	 *
	 * A destination starting with `$` is sent as it is stored, like
	 * resolve_regex_destination() leaves it. Otherwise the captures must not
	 * move the redirect to another host than the rule's destination.
	 *
	 * @since 10.5.0
	 *
	 * @param string $destination Stored destination, with its $n placeholders.
	 * @param string $location    Destination about to be sent.
	 *
	 * @return bool
	 */
	public function regex_destination_keeps_authority( $destination, $location ) {
		if ( 0 === \strpos( (string) $destination, '$' ) ) {
			return true;
		}

		return $this->regex_location_keeps_authority( $destination, $location );
	}

	/**
	 * Whether a regex destination, once the request's capture groups are in,
	 * still points where its rule does.
	 *
	 * Captures come from the decoded request path, so with a rule such as
	 * ^/blog/(.*)$ -> /$1 a request for /blog//evil.test produced "//evil.test",
	 * a host of its own. The check runs on the value wp_redirect() will send,
	 * after wp_sanitize_redirect(), which drops characters such as "^" and '"'
	 * and can itself leave a leading "//" behind.
	 *
	 * @param string $template Destination as stored, with its $n placeholders.
	 * @param string $location Destination about to be sent.
	 *
	 * @return bool
	 */
	protected function regex_location_keeps_authority( $template, $location ) {
		$location = wp_sanitize_redirect( (string) $location );
		if ( '' === $location ) {
			return false;
		}

		$template      = html_entity_decode( (string) $template, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );
		$template_host = wp_parse_url( $template, PHP_URL_HOST );
		$parts         = wp_parse_url( $location );

		if ( false === $parts ) {
			return false;
		}

		if ( empty( $template_host ) ) {
			// A relative destination stays a path on this site.
			return ! isset( $parts['scheme'] ) && ! isset( $parts['host'] ) && 1 !== preg_match( '#^\s*[/\\\\]{2}#', $location );
		}

		if ( ! isset( $parts['host'] ) ) {
			return false;
		}

		return 1 === preg_match( $this->regex_template_host_pattern( $template_host ), $parts['host'] );
	}

	/**
	 * Pattern the host of a regex destination must match once its captures are in.
	 *
	 * A placeholder in a subdomain label (https://$1.example.test/$2) stands
	 * for one DNS label: letters, digits and hyphens, never a dot, so it
	 * cannot move the redirect under another parent domain.
	 *
	 * The last label never takes a capture. A placeholder there is a path
	 * glued to the host (https://mysite.com$1, rule ^/old(.*)$), and letting it
	 * add letters turns mysite.com into mysite.company. A host left entirely
	 * to the captures (https://$1, https://$1.$2) has no label of its own and
	 * matches nothing, numeric IPv4 forms such as https://3627734734 included.
	 *
	 * @param string $template_host Host of the stored destination, with its $n placeholders.
	 *
	 * @return string
	 */
	protected function regex_template_host_pattern( $template_host ) {
		$labels     = explode( '.', (string) $template_host );
		$last_label = (string) preg_replace( '/\$\d+/', '', (string) array_pop( $labels ) );

		if ( '' === $last_label ) {
			return '/(?!)/';
		}

		$quote = static function ( $part ) {
			return preg_quote( $part, '/' );
		};

		$pattern = array();
		foreach ( $labels as $label ) {
			$pattern[] = implode( '[a-z0-9-]*', array_map( $quote, preg_split( '/\$\d+/', $label ) ) );
		}
		$pattern[] = preg_quote( $last_label, '/' );

		return '/^' . implode( '\.', $pattern ) . '\z/i';
	}

	public function handleRedirectionWithId( $id, $options = array() ) {
		$redirectionsEnabled = get_post_meta( $id, '_seopress_redirections_enabled', true );

		if ( ! $redirectionsEnabled ) {
			return;
		}

		$initUrl        = isset( $options['init_url'] ) ? $options['init_url'] : $this->getCurrentUrl();
		$if_exact_match = isset( $options['if_exact_match'] ) ? $options['if_exact_match'] : false;

		// Query parameters
		$query_param = $query_param_value_safe = get_post_meta( $id, '_seopress_redirections_param', true );

		if ( ! $query_param ) {
			$query_param = 'exact_match';
		}

		if ( isset( $options['query_param'] ) ) {
			$query_param = $options['query_param'];
		}

		$loggedStatus = get_post_meta( $id, '_seopress_redirections_logged_status', true );

		if ( $loggedStatus === 'only_logged_in' && ! is_user_logged_in() ) {
			return;
		}

		if ( $loggedStatus === 'only_not_logged_in' && is_user_logged_in() ) {
			return;
		}

		$redirectionType  = get_post_meta( $id, '_seopress_redirections_type', true );
		$redirectionValue = get_post_meta( $id, '_seopress_redirections_value', true );
		$regex_template   = null;
		if ( isset( $options['matches'] ) && \is_array( $options['matches'] ) ) {
			$regex_template   = $redirectionValue;
			$redirectionValue = $this->resolve_regex_destination( $redirectionValue, $options['matches'] );
		}

		// 451 / 410 are error responses, not redirects to another URL.
		if ( '410' === $redirectionType || '451' === $redirectionType ) {
			if ( true == $if_exact_match || 'exact_match' !== $query_param ) {
				$this->update404CounterById( $id );
				$this->render_error_response( (int) $redirectionType, $id );
				exit();
			}
		}
		// 301 / 302 / 307
		elseif ( $redirectionValue ) {
			// URL redirection
			$seopress_redirections_value = html_entity_decode( $redirectionValue, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );

			// Query parameters
			if ( 'with_ignored_param' === $query_param_value_safe && isset( $_SERVER['QUERY_STRING'] ) ) {
				$seopress_redirections_value = add_query_arg( wp_unslash( $_SERVER['QUERY_STRING'] ), '', $seopress_redirections_value ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() strips percent-encoded sequences, which would corrupt the query string this URL is rebuilt from and matched against.
			}

			// Capture groups come from the visitor's URL: they must not move
			// the redirect to another host than the rule's destination.
			if ( null !== $regex_template && ! $this->regex_destination_keeps_authority( $regex_template, $seopress_redirections_value ) ) {
				return;
			}

			// Update counter
			$this->update404CounterById( $id );

			// Do redirect
			if ( true == $if_exact_match ) {
				wp_redirect( $seopress_redirections_value, $redirectionType ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- A redirection target is whatever the site owner saved, external hosts included, which is what wp_safe_redirect() would refuse.
				exit();
			} elseif ( false == $if_exact_match && 'exact_match' != $query_param ) {
				wp_redirect( $seopress_redirections_value, $redirectionType ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- A redirection target is whatever the site owner saved, external hosts included, which is what wp_safe_redirect() would refuse.
				exit();
			} elseif ( 'regex' === $query_param ) {
				wp_redirect( $seopress_redirections_value, $redirectionType ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- A redirection target is whatever the site owner saved, external hosts included, which is what wp_safe_redirect() would refuse.
				exit();
			}
		}
	}

	/**
	 * Render a theme error page while preserving the configured HTTP status.
	 *
	 * @param int $status HTTP status (410 or 451).
	 * @param int $id     Redirection post ID.
	 * @return void
	 */
	protected function render_error_response( $status, $id ) {
		global $wp_query;

		$wp_query->set_404();
		status_header( $status );
		nocache_headers();

		/**
		 * Whether to render a theme template for a 410 or 451 response.
		 *
		 * Return false to keep an empty response body.
		 *
		 * @param bool $render Whether to render the template.
		 * @param int  $status HTTP status.
		 * @param int  $id     Redirection post ID.
		 */
		if ( ! apply_filters( 'seopress_pro_redirections_render_error_template', true, $status, $id ) ) {
			return;
		}

		$template = get_query_template( (string) $status );
		if ( ! $template ) {
			$template = get_404_template();
		}
		if ( $template ) {
			load_template( $template, false );
		}
	}

}
