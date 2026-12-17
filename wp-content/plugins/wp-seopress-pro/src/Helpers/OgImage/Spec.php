<?php
/**
 * The description of a generated social image.
 *
 * @package SEOPressPro\Helpers\OgImage
 */

namespace SEOPressPro\Helpers\OgImage;

defined( 'ABSPATH' ) || exit;

/**
 * What a card looks like, as plain data.
 *
 * The builder edits one of these, the renderer draws it, and the preview
 * endpoint draws it with the same code the front end runs. Nothing here
 * touches GD or WordPress, so the rules can be tested on their own.
 *
 * @since 10.5.0
 */
class Spec {

	/**
	 * Accent colour until the site picks one: the WordPress admin blue.
	 */
	const DEFAULT_ACCENT = '#2271b1';

	/**
	 * Layouts a card can be drawn in.
	 *
	 * @return string[]
	 */
	public static function layouts() {
		return array(
			'photo-full',
			'photo-split',
			'photo-band',
			'photo-inset',
			'logo-centered',
			'dark-panel',
		);
	}

	/**
	 * Layouts that draw the featured image.
	 *
	 * @return string[]
	 */
	public static function photo_layouts() {
		return array( 'photo-full', 'photo-split', 'photo-band', 'photo-inset', 'dark-panel' );
	}

	/**
	 * Title font families, by key.
	 *
	 * @return string[]
	 */
	public static function fonts() {
		return array( 'sans', 'display', 'mono' );
	}

	/**
	 * What the card does with a post's featured image.
	 *
	 * @return string[]
	 */
	public static function featured_rules() {
		return array( 'never', 'when_cropped', 'always' );
	}

	/**
	 * Ratios a social image is served at without being noticeably recropped.
	 *
	 * Facebook, LinkedIn and X all present a shared link at about 1.91:1 and
	 * crop from the centre to get there. An image already in this band loses
	 * nothing worth a generated card.
	 */
	const RATIO_MIN = 1.8;

	const RATIO_MAX = 2.0;

	/**
	 * Colour schemes.
	 *
	 * @return string[]
	 */
	public static function schemes() {
		return array( 'light', 'dark' );
	}

	/**
	 * A card as it is drawn when nothing has been chosen.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'layout'      => 'photo-split',
			'featured'    => 'never',
			'scheme'      => 'light',
			'accent'      => self::DEFAULT_ACCENT,
			'title_font'  => 'sans',
			'uppercase'   => false,
			'show_logo'   => true,
			'show_site'   => true,
			'show_date'   => true,
			'show_domain' => true,
			'focal_x'     => 0.5,
			'focal_y'     => 0.4,
			'scrim'       => 85,
		);
	}

	/**
	 * A spec with every key present and every value within range.
	 *
	 * Anything unknown is dropped and anything out of range is brought back
	 * to the default rather than clamped to an edge: a value we cannot read
	 * is a value we have no reason to trust half of.
	 *
	 * @param mixed $raw Candidate spec.
	 *
	 * @return array
	 */
	public static function normalize( $raw ) {
		$defaults = self::defaults();
		$raw      = is_array( $raw ) ? $raw : array();
		$spec     = $defaults;

		if ( isset( $raw['layout'] ) && in_array( $raw['layout'], self::layouts(), true ) ) {
			$spec['layout'] = $raw['layout'];
		}

		if ( isset( $raw['featured'] ) && in_array( $raw['featured'], self::featured_rules(), true ) ) {
			$spec['featured'] = $raw['featured'];
		}

		if ( isset( $raw['scheme'] ) && in_array( $raw['scheme'], self::schemes(), true ) ) {
			$spec['scheme'] = $raw['scheme'];
		}

		if ( isset( $raw['title_font'] ) && in_array( $raw['title_font'], self::fonts(), true ) ) {
			$spec['title_font'] = $raw['title_font'];
		}

		$accent = isset( $raw['accent'] ) ? self::hex( $raw['accent'] ) : '';
		if ( '' !== $accent ) {
			$spec['accent'] = $accent;
		}

		foreach ( array( 'uppercase', 'show_logo', 'show_site', 'show_date', 'show_domain' ) as $flag ) {
			if ( array_key_exists( $flag, $raw ) ) {
				$spec[ $flag ] = self::boolean( $raw[ $flag ] );
			}
		}

		foreach ( array( 'focal_x', 'focal_y' ) as $axis ) {
			if ( ! isset( $raw[ $axis ] ) || ! is_numeric( $raw[ $axis ] ) ) {
				continue;
			}
			$value = (float) $raw[ $axis ];
			if ( $value >= 0 && $value <= 1 ) {
				$spec[ $axis ] = $value;
			}
		}

		if ( isset( $raw['scrim'] ) && is_numeric( $raw['scrim'] ) ) {
			$scrim = (int) round( (float) $raw['scrim'] );
			if ( $scrim >= 0 && $scrim <= 100 ) {
				$spec['scrim'] = $scrim;
			}
		}

		return $spec;
	}

	/**
	 * Whether a layout draws the featured image.
	 *
	 * @param array $spec Normalized spec.
	 *
	 * @return bool
	 */
	public static function uses_photo( array $spec ) {
		return in_array( $spec['layout'], self::photo_layouts(), true );
	}

	/**
	 * Whether a generated card is shared instead of a featured image.
	 *
	 * This answers a question about behaviour, not about drawing: the layout
	 * has no say in it. A layout without a photograph still replaces the
	 * featured image when the site asked for that, it simply draws a card
	 * that holds no photograph.
	 *
	 * @param array $spec   Normalized spec.
	 * @param int   $width  Pixels of the featured image.
	 * @param int   $height Pixels of the featured image.
	 *
	 * @return bool
	 */
	public static function replaces_featured( array $spec, $width, $height ) {
		if ( 'never' === $spec['featured'] ) {
			return false;
		}

		if ( 'always' === $spec['featured'] ) {
			return true;
		}

		if ( $width <= 0 || $height <= 0 ) {
			return false;
		}

		$ratio = $width / $height;

		return $ratio < self::RATIO_MIN || $ratio > self::RATIO_MAX;
	}

	/**
	 * `#rrggbb`, or an empty string when the value is not a colour.
	 *
	 * Three-digit forms are expanded: a builder that hands back `#fff` means
	 * white, not a colour we failed to read.
	 *
	 * @param mixed $value Candidate colour.
	 *
	 * @return string
	 */
	public static function hex( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$value = strtolower( ltrim( trim( $value ), '#' ) );

		if ( preg_match( '/^[0-9a-f]{3}$/', $value ) ) {
			$value = $value[0] . $value[0] . $value[1] . $value[1] . $value[2] . $value[2];
		}

		return preg_match( '/^[0-9a-f]{6}$/', $value ) ? '#' . $value : '';
	}

	/**
	 * A boolean from what a form, a REST body or an option can hold.
	 *
	 * @param mixed $value Value.
	 *
	 * @return bool
	 */
	public static function boolean( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			return ! in_array( strtolower( trim( $value ) ), array( '', '0', 'false', 'no', 'off' ), true );
		}

		return (bool) $value;
	}
}
