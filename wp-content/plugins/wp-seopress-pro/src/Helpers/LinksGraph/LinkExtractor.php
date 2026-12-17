<?php

namespace SEOPressPro\Helpers\LinksGraph;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the internal links out of a piece of content.
 *
 * Everything here works on strings, so the awkward cases (a protocol relative
 * link, a www mismatch, `?p=12`, an anchor that never leaves the page) are
 * pinned down without a database behind them.
 *
 * @since {VERSION}
 */
class LinkExtractor {

	/**
	 * Every `href` of a content, as it was written.
	 *
	 * Quoted and unquoted attributes are both read, and `&amp;` is turned
	 * back into `&`: the editor stores the entity, `get_permalink()` does not.
	 *
	 * @param string $content Post content.
	 *
	 * @return string[]
	 */
	public static function hrefs( $content ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return array();
		}

		if ( ! preg_match_all( '#<a\s[^>]*?href\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]+)#is', $content, $matches ) ) {
			return array();
		}

		$hrefs = array();
		foreach ( $matches[1] as $raw ) {
			$href = trim( $raw );
			$href = trim( $href, '"\'' );
			$href = str_replace( array( '&amp;', '&#038;' ), '&', $href );
			$href = trim( $href );

			if ( '' !== $href ) {
				$hrefs[] = $href;
			}
		}

		return $hrefs;
	}

	/**
	 * What a link points at, reduced to the shape both sides compare in.
	 *
	 * A permalink and a link written by hand rarely match character for
	 * character: one has the scheme the site runs on, the other the one it
	 * ran on three years ago; one carries `www`, a tracking parameter or an
	 * anchor, the other does not. Both go through this, and what comes out
	 * is the path without any of it, or `id:12` for the `?p=12` form.
	 *
	 * @param string $href     The link, or a permalink.
	 * @param string $home_url The site address, as `home_url()` gives it.
	 *
	 * @return string The key, or an empty string when the link leaves the site.
	 */
	public static function key( $href, $home_url ) {
		$href = trim( (string) $href );

		if ( '' === $href || '#' === $href[0] ) {
			return '';
		}

		// A protocol relative link has no scheme to read, but it does have a
		// host, and that host decides whether the link stays on the site.
		if ( 0 === strpos( $href, '//' ) ) {
			$href = 'https:' . $href;
		}

		$scheme = wp_parse_url( $href, PHP_URL_SCHEME );
		if ( null !== $scheme && ! in_array( strtolower( (string) $scheme ), array( 'http', 'https' ), true ) ) {
			return '';
		}

		$host = wp_parse_url( $href, PHP_URL_HOST );
		if ( null !== $host && self::bare_host( $host ) !== self::bare_host( wp_parse_url( (string) $home_url, PHP_URL_HOST ) ) ) {
			return '';
		}

		$query = wp_parse_url( $href, PHP_URL_QUERY );
		if ( is_string( $query ) && '' !== $query ) {
			$args = array();
			parse_str( $query, $args );

			foreach ( array( 'p', 'page_id', 'attachment_id' ) as $name ) {
				if ( isset( $args[ $name ] ) && is_scalar( $args[ $name ] ) && ctype_digit( (string) $args[ $name ] ) ) {
					return 'id:' . (int) $args[ $name ];
				}
			}
		}

		$path = wp_parse_url( $href, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return '/';
		}

		$path = rawurldecode( $path );
		$path = rtrim( '/' . ltrim( $path, '/' ), '/' );

		return '' === $path ? '/' : $path;
	}

	/**
	 * The keys of every internal link of a content, each one once.
	 *
	 * @param string $content  Post content.
	 * @param string $home_url The site address.
	 *
	 * @return string[]
	 */
	public static function keys( $content, $home_url ) {
		$keys = array();

		foreach ( self::hrefs( $content ) as $href ) {
			$key = self::key( $href, $home_url );

			if ( '' !== $key ) {
				$keys[ $key ] = true;
			}
		}

		return array_keys( $keys );
	}

	/**
	 * A host without the `www.` that tells two spellings of one site apart.
	 *
	 * @param string|null $host Host of a URL.
	 *
	 * @return string
	 */
	private static function bare_host( $host ) {
		$host = strtolower( (string) $host );

		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}
}
