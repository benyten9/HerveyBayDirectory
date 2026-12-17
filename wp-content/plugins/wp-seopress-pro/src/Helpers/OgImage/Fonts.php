<?php
/**
 * Font families the generated social image can be drawn with.
 *
 * @package SEOPressPro\Helpers\OgImage
 */

namespace SEOPressPro\Helpers\OgImage;

defined( 'ABSPATH' ) || exit;

/**
 * The font files behind each family key of a spec.
 *
 * A family is two files: `title` for the headline and `text` for the small
 * lines. They are kept apart because a display face set at 20 pixels is
 * unreadable, and the small lines are what carry the date and the domain.
 *
 * @since 10.5.0
 */
class Fonts {

	/**
	 * Directory the bundled fonts live in.
	 *
	 * @return string With a trailing slash.
	 */
	public static function directory() {
		return dirname( __DIR__, 3 ) . '/assets/fonts/og-images/';
	}

	/**
	 * Every family, by spec key.
	 *
	 * @return array<string, array{title: string, text: string}>
	 */
	public static function families() {
		$directory = self::directory();

		return array(
			'sans'    => array(
				'title' => $directory . 'Geist-Bold.ttf',
				'text'  => $directory . 'Geist-Medium.ttf',
			),
			'display' => array(
				'title' => $directory . 'Anton-Regular.ttf',
				'text'  => $directory . 'JetBrainsMono-Regular.ttf',
			),
			'mono'    => array(
				'title' => $directory . 'JetBrainsMono-Regular.ttf',
				'text'  => $directory . 'JetBrainsMono-Regular.ttf',
			),
		);
	}

	/**
	 * The files of one family.
	 *
	 * @param string $family Spec key.
	 *
	 * @return array{title: string, text: string}
	 */
	public static function family( $family ) {
		$families = self::families();
		$fonts    = isset( $families[ $family ] ) ? $families[ $family ] : $families['sans'];

		/**
		 * Filter the fonts of the generated social image.
		 *
		 * Paths to TrueType (.ttf) or OpenType (.otf) files on disk. WOFF and
		 * WOFF2 cannot be used: with one of them, no image is generated.
		 *
		 * @since 10.5.0
		 *
		 * @param array  $fonts  Font paths: `title` and `text`.
		 * @param string $family The family asked for.
		 */
		$filtered = apply_filters( 'seopress_og_image_fonts', $fonts, $family );

		if ( is_array( $filtered ) ) {
			foreach ( array_keys( $fonts ) as $key ) {
				if ( isset( $filtered[ $key ] ) && is_string( $filtered[ $key ] ) && '' !== $filtered[ $key ] ) {
					$fonts[ $key ] = $filtered[ $key ];
				}
			}
		}

		return $fonts;
	}

	/**
	 * Families whose files are all there and readable by FreeType.
	 *
	 * @return string[]
	 */
	public static function available() {
		$available = array();

		foreach ( array_keys( self::families() ) as $family ) {
			$fonts = self::family( $family );

			if ( FontCoverage::is_readable_font( $fonts['title'] ) && FontCoverage::is_readable_font( $fonts['text'] ) ) {
				$available[] = $family;
			}
		}

		return $available;
	}
}
