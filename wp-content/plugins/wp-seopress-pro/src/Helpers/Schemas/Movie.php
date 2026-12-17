<?php

namespace SEOPressPro\Helpers\Schemas;

defined( 'ABSPATH' ) || exit;

/**
 * Shared Movie fields and output checks for manual and automatic schemas.
 *
 * A movie carousel in Google Search is a Carousel (ItemList) on the list page
 * plus a Movie on each page it links to. This is the Movie part, with the
 * properties Google supports.
 *
 * @see https://developers.google.com/search/docs/appearance/structured-data/movie
 *
 * @since 10.5.0
 */
class Movie {
	const PREFIX = '_seopress_pro_rich_snippets_movie_';

	/**
	 * The scale Google reads when a rating gives no worstRating or bestRating.
	 *
	 * @see https://developers.google.com/search/docs/appearance/structured-data/review-snippet#rating
	 */
	const WORST_RATING = 1;
	const BEST_RATING  = 5;

	/**
	 * The fields, keyed by meta key suffix.
	 *
	 * @return array
	 */
	public static function fields() {
		return array(
			'name'          => array(
				'label'       => __( 'Movie title', 'wp-seopress-pro' ),
				'property'    => 'name',
				'description' => __( 'Required by Google.', 'wp-seopress-pro' ),
			),
			'image'         => array(
				'label'       => __( 'Poster image', 'wp-seopress-pro' ),
				'property'    => 'image',
				'description' => __( 'Required by Google. URL or media library ID of a JPG, PNG or GIF image, in high resolution with a 6:9 ratio.', 'wp-seopress-pro' ),
				// Offers the featured image and the media library in the
				// automatic schema editor.
				'mapping'     => 'image',
			),
			'url'           => array(
				'label'       => __( 'Movie URL', 'wp-seopress-pro' ),
				'property'    => 'url',
				'description' => '',
			),
			'date'          => array(
				'label'       => __( 'Release date', 'wp-seopress-pro' ),
				'property'    => 'dateCreated',
				'description' => __( 'YYYY-MM-DD.', 'wp-seopress-pro' ),
			),
			'director'      => array(
				'label'       => __( 'Director', 'wp-seopress-pro' ),
				'property'    => 'director.name',
				'description' => '',
			),
			'review_rating' => array(
				'label'       => __( 'Review rating', 'wp-seopress-pro' ),
				'property'    => 'review.reviewRating.ratingValue',
				'description' => __( 'Your rating of the movie, for example 4 or 4.5, from 1 to the best rating. Printed only with a review author.', 'wp-seopress-pro' ),
			),
			'review_best'   => array(
				'label'       => __( 'Review best rating', 'wp-seopress-pro' ),
				'property'    => 'review.reviewRating.bestRating',
				'description' => __( 'Only required if your scale is different from 1 to 5.', 'wp-seopress-pro' ),
			),
			'review_author' => array(
				'label'       => __( 'Review author', 'wp-seopress-pro' ),
				'property'    => 'review.author.name',
				'description' => __( 'The person who wrote the review.', 'wp-seopress-pro' ),
			),
			'rating_value'  => array(
				'label'       => __( 'Average rating', 'wp-seopress-pro' ),
				'property'    => 'aggregateRating.ratingValue',
				'description' => __( 'The average of all ratings, from 1 to the best rating. Printed only with a number of ratings.', 'wp-seopress-pro' ),
			),
			'rating_best'   => array(
				'label'       => __( 'Average rating: best rating', 'wp-seopress-pro' ),
				'property'    => 'aggregateRating.bestRating',
				'description' => __( 'Only required if your scale is different from 1 to 5.', 'wp-seopress-pro' ),
			),
			'rating_count'  => array(
				'label'       => __( 'Number of ratings', 'wp-seopress-pro' ),
				'property'    => 'aggregateRating.ratingCount',
				'description' => __( 'Positive whole number.', 'wp-seopress-pro' ),
			),
		);
	}

	/**
	 * The meta keys, keyed by field.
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
	 * @param array $values The field values, keyed by field.
	 *
	 * @return array
	 */
	public static function build( $values ) {
		$data = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Movie',
		);

		foreach ( self::fields() as $key => $field ) {
			if ( ! isset( $values[ $key ] ) || ! is_scalar( $values[ $key ] ) || '' === (string) $values[ $key ] ) {
				continue;
			}
			$path   = explode( '.', $field['property'] );
			$last   = array_pop( $path );
			$target = &$data;
			foreach ( $path as $step ) {
				if ( ! isset( $target[ $step ] ) || ! is_array( $target[ $step ] ) ) {
					$target[ $step ] = array();
				}
				$target = &$target[ $step ];
			}
			$target[ $last ] = (string) $values[ $key ];
			unset( $target );
		}

		return $data;
	}

	/**
	 * A rating as a number, or null when it is not one.
	 *
	 * A decimal comma is read as a point, so `4,5` is 4.5.
	 *
	 * @param mixed $value The raw value.
	 *
	 * @return int|float|null
	 */
	private static function number( $value ) {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$value = str_replace( ',', '.', trim( (string) $value ) );
		if ( ! preg_match( '/^\d+(?:\.\d+)?$/D', $value ) ) {
			return null;
		}
		return false === strpos( $value, '.' ) ? (int) $value : (float) $value;
	}

	/**
	 * A Rating or AggregateRating node, or null when its value is outside the
	 * scale: Google reads a scale from 1 (worstRating) to 5 (bestRating)
	 * unless the best rating says otherwise.
	 *
	 * @param string $type   Rating or AggregateRating.
	 * @param mixed  $rating The raw rating, with ratingValue and bestRating.
	 *
	 * @return array|null
	 */
	private static function rating( $type, $rating ) {
		$value = isset( $rating['ratingValue'] ) ? self::number( $rating['ratingValue'] ) : null;
		$best  = isset( $rating['bestRating'] ) ? self::number( $rating['bestRating'] ) : null;
		if ( null !== $best && $best <= 0 ) {
			$best = null;
		}
		if ( null === $value || $value < self::WORST_RATING || $value > ( null === $best ? self::BEST_RATING : $best ) ) {
			return null;
		}

		$node = array(
			'@type'       => $type,
			'ratingValue' => $value,
		);
		if ( null !== $best ) {
			$node['bestRating'] = $best;
		}

		return $node;
	}

	/**
	 * The name held by a node, trimmed, or an empty string.
	 *
	 * @param mixed $node The raw node.
	 *
	 * @return string
	 */
	private static function name_of( $node ) {
		return is_array( $node ) && isset( $node['name'] ) && is_scalar( $node['name'] ) ? trim( (string) $node['name'] ) : '';
	}

	/**
	 * A Review node, or null when Google would refuse it: a review needs
	 * both a rating within its scale and an author.
	 *
	 * @param mixed $review The raw review.
	 *
	 * @return array|null
	 */
	private static function review( $review ) {
		$rating = isset( $review['reviewRating'] ) && is_array( $review['reviewRating'] ) ? self::rating( 'Rating', $review['reviewRating'] ) : null;
		$author = isset( $review['author'] ) ? self::name_of( $review['author'] ) : '';
		if ( null === $rating || '' === $author ) {
			return null;
		}

		return array(
			'@type'        => 'Review',
			'reviewRating' => $rating,
			'author'       => array(
				'@type' => 'Person',
				'name'  => $author,
			),
		);
	}

	/**
	 * An AggregateRating node, or null when Google would refuse it: an average
	 * needs to be within its scale, and the number of ratings it comes from.
	 *
	 * @param mixed $rating The raw aggregate rating.
	 *
	 * @return array|null
	 */
	private static function aggregate_rating( $rating ) {
		$node  = is_array( $rating ) ? self::rating( 'AggregateRating', $rating ) : null;
		$count = isset( $rating['ratingCount'] ) && is_scalar( $rating['ratingCount'] ) ? trim( (string) $rating['ratingCount'] ) : '';
		if ( null === $node || ! preg_match( '/^\d+$/D', $count ) || 0 === (int) $count ) {
			return null;
		}
		$node['ratingCount'] = (int) $count;

		return $node;
	}

	/**
	 * The release day, or null when the value is not a date.
	 *
	 * The `post_date` source hands over a MySQL datetime, and an ISO 8601
	 * datetime is a valid value too: both keep their day.
	 *
	 * @param mixed $value The raw date.
	 *
	 * @return string|null
	 */
	private static function date( $value ) {
		if ( ! is_scalar( $value ) || ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?:[T ]|$)/', trim( (string) $value ), $matches ) ) {
			return null;
		}
		$date = \DateTime::createFromFormat( '!Y-m-d', $matches[1] );

		return false !== $date && $date->format( 'Y-m-d' ) === $matches[1] ? $matches[1] : null;
	}

	/**
	 * Check the values, once custom fields and dynamic tags are resolved.
	 *
	 * @param array $data The schema.
	 *
	 * @return array
	 */
	public static function normalize( $data ) {
		if ( isset( $data['name'] ) && is_string( $data['name'] ) ) {
			$data['name'] = trim( $data['name'] );
		}

		$director = isset( $data['director'] ) ? self::name_of( $data['director'] ) : '';
		if ( '' === $director ) {
			unset( $data['director'] );
		} else {
			$data['director'] = array(
				'@type' => 'Person',
				'name'  => $director,
			);
		}

		foreach ( array(
			'review'          => 'review',
			'aggregateRating' => 'aggregate_rating',
		) as $key => $method ) {
			if ( ! isset( $data[ $key ] ) ) {
				continue;
			}
			$node = self::$method( $data[ $key ] );
			if ( null === $node ) {
				unset( $data[ $key ] );
			} else {
				$data[ $key ] = $node;
			}
		}

		if ( isset( $data['dateCreated'] ) ) {
			$date = self::date( $data['dateCreated'] );
			if ( null === $date ) {
				unset( $data['dateCreated'] );
			} else {
				$data['dateCreated'] = $date;
			}
		}

		// Before escaping, not after: esc_url_raw() would turn an attachment
		// ID into `http://<id>`, which the resolution no longer recognises.
		if ( isset( $data['image'] ) && function_exists( 'seopress_pro_resolve_schema_images' ) ) {
			$data['image'] = seopress_pro_resolve_schema_images( $data['image'], true );
		}

		// An ID that resolved to nothing is still a bare number here.
		if ( isset( $data['image'] ) && is_string( $data['image'] ) && ctype_digit( $data['image'] ) ) {
			unset( $data['image'] );
		}

		foreach ( array( 'url', 'image' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$data[ $key ] = esc_url_raw( $data[ $key ], array( 'http', 'https' ) );
			}
		}

		return array_filter(
			$data,
			static function ( $value ) {
				return '' !== $value && null !== $value;
			}
		);
	}
}
