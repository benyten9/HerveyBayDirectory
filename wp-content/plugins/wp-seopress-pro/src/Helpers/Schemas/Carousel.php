<?php

namespace SEOPressPro\Helpers\Schemas;

defined( 'ABSPATH' ) || exit;

/**
 * Shared Carousel fields and output validation for manual and automatic schemas.
 *
 * Builds one of the two forms of Google's carousel:
 *
 * - The summary page form: an ItemList whose entries only carry a position and
 *   the URL of a detail page. Each detail page holds the structured data of its
 *   own item (Course, Movie, Recipe or Restaurant).
 * - The all-in-one page form, for movies: an ItemList whose entries hold the
 *   full Movie, described on the page itself and reached by an anchor.
 *
 * @see https://developers.google.com/search/docs/appearance/structured-data/carousel
 *
 * @since 10.5.0
 */
class Carousel {
	const PREFIX = '_seopress_pro_rich_snippets_carousel_';

	/**
	 * Google ignores a list holding fewer items than this.
	 */
	const MIN_ITEMS = 2;

	/**
	 * The second-level labels registries sell under a country code, as in co.uk
	 * or com.au. WordPress ships no public suffix list, and these cover the usual
	 * ones. Nobody owns such a host, so it cannot be the parent domain of a site.
	 */
	const PUBLIC_SECOND_LEVELS = array( 'ac', 'co', 'com', 'edu', 'gov', 'mil', 'ne', 'net', 'or', 'org' );

	/**
	 * Number of movie rows offered for the all-in-one page form.
	 *
	 * @since 10.5.0
	 */
	const MOVIES = 10;

	/**
	 * The fields of the schema, keyed by their name in the meta key.
	 *
	 * @return array
	 */
	public static function fields() {
		return array(
			'items' => array(
				'label'       => __( 'Carousel items', 'wp-seopress-pro' ),
				'property'    => 'itemListElement',
				'description' => __( 'Post IDs or full URLs of the pages listed here, separated by commas, in the same order as on the page. At least two, all of the same type (Course, Movie, Recipe or Restaurant), each with its own schema. Leave empty when the movies are described on this page, in the movie rows.', 'wp-seopress-pro' ),
			),
		) + self::movie_fields();
	}

	/**
	 * One row per movie described on the page, for the all-in-one page form.
	 *
	 * Each row takes the fields of a Movie schema, with an anchor on this page
	 * in place of a URL. A row without a title or a poster is left out.
	 *
	 * @since 10.5.0
	 *
	 * @return array
	 */
	private static function movie_fields() {
		$movie = Movie::fields();
		unset( $movie['url'] );
		$movie = array_slice( $movie, 0, 1, true ) + array(
			'anchor' => array(
				'label'       => __( 'Anchor', 'wp-seopress-pro' ),
				'description' => __( 'The HTML anchor of the movie on this page, for example a-star-is-born. Defaults to the title, in lower case with dashes.', 'wp-seopress-pro' ),
			),
		) + array_slice( $movie, 1, null, true );

		$fields = array();
		for ( $i = 1; $i <= self::MOVIES; $i++ ) {
			foreach ( $movie as $key => $field ) {
				$fields[ 'movie_' . $i . '_' . $key ] = array(
					/* translators: 1: movie row number, from 1 to 10, 2: field label, such as "Movie title" */
					'label'       => sprintf( __( 'Movie %1$d: %2$s', 'wp-seopress-pro' ), $i, $field['label'] ),
					'property'    => 'movies.' . $i . '.' . $key,
					'description' => $field['description'],
				) + array_intersect_key( $field, array( 'mapping' => true ) );
			}
		}

		return $fields;
	}

	/**
	 * The meta key of each field.
	 *
	 * @return array
	 */
	public static function meta_keys() {
		$keys = array();
		foreach ( array_keys( self::fields() ) as $key ) {
			$keys[ $key ] = self::PREFIX . $key;
		}
		return $keys;
	}

	/**
	 * Build the structure before dynamic tags are resolved.
	 *
	 * @param array $values Field values. `items` is a string, or an array when a
	 *                      custom field stores a list of posts.
	 *
	 * @return array
	 */
	public static function build( $values ) {
		$data = array(
			'@context' => 'https://schema.org',
			'@type'    => 'ItemList',
		);

		if ( ! empty( $values['items'] ) ) {
			$data['itemListElement'] = $values['items'];
		}

		foreach ( self::movie_fields() as $key => $field ) {
			if ( ! isset( $values[ $key ] ) || ! is_scalar( $values[ $key ] ) || '' === (string) $values[ $key ] ) {
				continue;
			}
			list( , $row, $name )              = explode( '.', $field['property'] );
			$data['movies'][ $row ][ $name ] = (string) $values[ $key ];
		}

		return $data;
	}

	/**
	 * Turn the raw items into list entries, once dynamic tags have been resolved.
	 *
	 * @param array $data The structure returned by build().
	 *
	 * @return array|null Null when the list is too short to be published.
	 */
	public static function normalize( $data ) {
		$movies = self::movies( isset( $data['movies'] ) ? $data['movies'] : array() );
		unset( $data['movies'] );

		// Movies described on the page win: the page is then the all-in-one
		// form, which does not link out to detail pages.
		if ( count( $movies ) >= self::MIN_ITEMS ) {
			$data['itemListElement'] = array();
			foreach ( $movies as $index => $movie ) {
				$data['itemListElement'][] = array(
					'@type'    => 'ListItem',
					'position' => $index + 1,
					'item'     => $movie,
				);
			}
			return $data;
		}

		$urls = self::urls( isset( $data['itemListElement'] ) ? $data['itemListElement'] : '' );

		if ( count( $urls ) < self::MIN_ITEMS ) {
			return null;
		}

		$data['itemListElement'] = array();

		foreach ( $urls as $index => $url ) {
			$data['itemListElement'][] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'url'      => $url,
			);
		}

		return $data;
	}

	/**
	 * The Movie nodes of the rows that have a title and a poster, in row order.
	 *
	 * Google requires both on each movie, and a list holding one movie without
	 * them is not eligible at all: such a row is left out, and does not count
	 * toward the two movies a list needs.
	 *
	 * Google wants the URL of each item to be the page holding the list, with
	 * an anchor to the movie. Without a page of its own, the request cannot
	 * give one, so no movie is kept.
	 *
	 * @since 10.5.0
	 *
	 * @param mixed $rows The raw rows, keyed by their number.
	 *
	 * @return array[]
	 */
	private static function movies( $rows ) {
		$page = self::current_page_url();
		if ( ! is_array( $rows ) || '' === $page ) {
			return array();
		}
		ksort( $rows );

		$page   = preg_replace( '/#.*$/', '', $page );
		$movies = array();
		foreach ( $rows as $row ) {
			$name = is_array( $row ) && isset( $row['name'] ) && is_scalar( $row['name'] ) ? trim( (string) $row['name'] ) : '';
			if ( '' === $name ) {
				continue;
			}
			$anchor     = self::anchor( isset( $row['anchor'] ) ? $row['anchor'] : '', $name );
			$row['url'] = '' === $anchor ? $page : $page . '#' . $anchor;
			unset( $row['anchor'] );

			$movie = Movie::normalize( Movie::build( $row ) );
			unset( $movie['@context'] );
			if ( ! empty( $movie['name'] ) && ! empty( $movie['image'] ) ) {
				$movies[] = $movie;
			}
		}

		return $movies;
	}

	/**
	 * The anchor of a movie on the page.
	 *
	 * Takes the part after `#` when one is given, as in `#a-star-is-born` or a
	 * full URL. Without an anchor, the anchor the block editor gives a heading
	 * holding the title, so `Schindler's List` gives `schindler-s-list`.
	 *
	 * @since 10.5.0
	 *
	 * @param mixed  $anchor The raw anchor.
	 * @param string $name   The title of the movie.
	 *
	 * @return string
	 */
	private static function anchor( $anchor, $name ) {
		$anchor = is_scalar( $anchor ) ? trim( (string) $anchor ) : '';

		if ( false !== strpos( $anchor, '#' ) ) {
			$anchor = substr( $anchor, strrpos( $anchor, '#' ) + 1 );
		} elseif ( preg_match( '#^https?://#i', $anchor ) ) {
			$anchor = '';
		}

		$anchor = preg_replace( '/\s+/', '-', trim( $anchor ) );

		return '' === $anchor ? self::slug( $name ) : $anchor;
	}

	/**
	 * A title as the block editor makes it into a heading anchor.
	 *
	 * Mirrors getSlug() of the Heading block (autogenerate-anchors.js):
	 * accents removed, every run of characters other than letters and digits
	 * as a dash, lower case. Letters of any script are kept as they are, so
	 * `Amélie` gives `amelie` and `千と千尋の神隠し` stays as is, where
	 * sanitize_title() would percent-encode them.
	 *
	 * @since 10.5.0
	 *
	 * @param string $name The title.
	 *
	 * @return string
	 */
	private static function slug( $name ) {
		// The classic save stores the title escaped: `&#039;` is an apostrophe.
		$name = html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$slug = preg_replace( '/[^\p{L}\p{N}]+/u', '-', remove_accents( $name ) );
		$slug = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $slug, 'UTF-8' ) : strtolower( (string) $slug );

		return trim( $slug, '-' );
	}

	/**
	 * The unique URLs of the raw items, in the order they were given.
	 *
	 * @param mixed $raw The raw items.
	 *
	 * @return string[]
	 */
	private static function urls( $raw ) {
		$tokens = self::tokens( $raw );

		$ids = array_filter( array_map( 'intval', array_filter( $tokens, 'ctype_digit' ) ) );
		if ( ! empty( $ids ) ) {
			_prime_post_caches( $ids, true, false );
		}

		// A summary page lists detail pages, not itself.
		$current = self::page_key( self::current_page_url() );

		$urls = array();
		foreach ( $tokens as $token ) {
			$url = ctype_digit( $token ) ? self::post_url( (int) $token ) : self::listed_url( $token );
			if ( null !== $url && $current !== self::page_key( $url ) ) {
				$urls[] = $url;
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * The URL of the page being viewed.
	 *
	 * Reads the queried object and not the global post, which on the posts page
	 * and the shop page is the first item of the list.
	 *
	 * @return string The URL, empty when the request has no page of its own.
	 */
	private static function current_page_url() {
		$object = get_queried_object();
		$url    = '';

		if ( $object instanceof \WP_Post ) {
			$url = get_permalink( $object );
		} elseif ( $object instanceof \WP_Post_Type ) {
			$url = get_post_type_archive_link( $object->name );
		}

		return is_string( $url ) ? $url : '';
	}

	/**
	 * What two URLs of the same page share, whatever their scheme, fragment or
	 * trailing slash.
	 *
	 * @param string $url The URL.
	 *
	 * @return string|null Null when the URL has no host.
	 */
	private static function page_key( $url ) {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}

		$path  = isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '';
		$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';

		return strtolower( $parts['host'] ) . $path . $query;
	}

	/**
	 * Split the raw items into one string per item.
	 *
	 * The fields are stored through sanitize_text_field(), which turns line
	 * breaks into spaces, so a pasted list is separated by spaces as much as by
	 * commas. A custom field may hold a list of its own (a relationship field).
	 *
	 * @param mixed $raw The raw items.
	 *
	 * @return string[]
	 */
	private static function tokens( $raw ) {
		if ( is_array( $raw ) ) {
			$tokens = array();
			foreach ( $raw as $item ) {
				$tokens = array_merge( $tokens, self::tokens( $item ) );
			}
			return $tokens;
		}

		if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
			return array();
		}

		return preg_split( '/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
	}

	/**
	 * The permalink of a post anybody can read.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return string|null
	 */
	private static function post_url( $post_id ) {
		// get_post( 0 ) is the current post, not a missing one.
		if ( $post_id <= 0 ) {
			return null;
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post || ! is_post_publicly_viewable( $post ) ) {
			return null;
		}

		$url = get_permalink( $post );

		return is_string( $url ) ? $url : null;
	}

	/**
	 * A URL typed as such, when Google would accept it on this site.
	 *
	 * @param string $url The URL.
	 *
	 * @return string|null
	 */
	private static function listed_url( $url ) {
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return null;
		}

		$url = esc_url_raw( $url, array( 'http', 'https' ) );

		return '' !== $url && self::is_on_this_site( $url ) ? $url : null;
	}

	/**
	 * Whether a URL is on the domain of the site, or on one of its sub or super domains.
	 *
	 * @param string $url The URL.
	 *
	 * @return bool
	 */
	private static function is_on_this_site( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );

		if ( ! is_string( $host ) || ! is_string( $home ) ) {
			return false;
		}

		$host = strtolower( $host );
		$home = strtolower( $home );

		return $host === $home
			|| '.' . $home === substr( $host, -strlen( '.' . $home ) )
			|| ( '.' . $host === substr( $home, -strlen( '.' . $host ) ) && self::can_be_a_parent_domain( $host ) );
	}

	/**
	 * Whether a host can be registered, and so be the parent domain of a site.
	 *
	 * Refuses a bare suffix: com, or co.uk for www.example.co.uk.
	 *
	 * @param string $host The host, in lower case.
	 *
	 * @return bool
	 */
	private static function can_be_a_parent_domain( $host ) {
		$labels = explode( '.', $host );

		if ( count( $labels ) < 2 ) {
			return false;
		}

		return ! ( 2 === count( $labels ) && 2 === strlen( $labels[1] ) && in_array( $labels[0], self::PUBLIC_SECOND_LEVELS, true ) );
	}
}
