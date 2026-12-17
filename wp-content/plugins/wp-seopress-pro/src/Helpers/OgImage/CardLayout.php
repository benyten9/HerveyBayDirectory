<?php
/**
 * Layout maths of the generated social image.
 *
 * @package SEOPressPro\Helpers\OgImage
 */

namespace SEOPressPro\Helpers\OgImage;

defined( 'ABSPATH' ) || exit;

/**
 * Title sizing, wrapping and truncation.
 *
 * GD draws a string where it is told to and nothing more: no wrapping, no
 * ellipsis. Both are computed here from measurements the caller supplies, as
 * a `callable( string $text, int $size_px ): int` giving the width of a
 * string, so the maths can be tested without a font or GD.
 *
 * @since 10.5.0
 */
class CardLayout {

	/**
	 * Titles longer than this are cut with an ellipsis before any sizing.
	 */
	const MAX_TITLE_LENGTH = 130;

	/**
	 * Cut a title to MAX_TITLE_LENGTH characters, ellipsis included.
	 *
	 * @param string $title Title.
	 *
	 * @return string
	 */
	public static function truncate( $title ) {
		$title = trim( (string) $title );

		if ( mb_strlen( $title, 'UTF-8' ) <= self::MAX_TITLE_LENGTH ) {
			return $title;
		}

		return rtrim( mb_substr( $title, 0, self::MAX_TITLE_LENGTH - 1, 'UTF-8' ) ) . '…';
	}

	/**
	 * Break text into lines no wider than `$max_width`.
	 *
	 * Words go on the current line while they fit. A single word wider than
	 * the whole line is broken between characters, so no line ever overflows.
	 *
	 * @param string   $text      Text.
	 * @param int      $size      Font size in pixels.
	 * @param int      $max_width Line width in pixels.
	 * @param callable $measure   Width of a string at a size.
	 *
	 * @return string[]
	 */
	public static function wrap( $text, $size, $max_width, $measure ) {
		$words = preg_split( '/\s+/u', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
		$lines = array();
		$line  = '';

		foreach ( (array) $words as $word ) {
			$candidate = '' === $line ? $word : $line . ' ' . $word;

			if ( call_user_func( $measure, $candidate, $size ) <= $max_width ) {
				$line = $candidate;
				continue;
			}

			if ( '' !== $line ) {
				$lines[] = $line;
			}

			// The word alone does not fit: break it where it overflows.
			while ( call_user_func( $measure, $word, $size ) > $max_width && mb_strlen( $word, 'UTF-8' ) > 1 ) {
				$cut = mb_strlen( $word, 'UTF-8' ) - 1;
				while ( $cut > 1 && call_user_func( $measure, mb_substr( $word, 0, $cut, 'UTF-8' ), $size ) > $max_width ) {
					--$cut;
				}
				$lines[] = mb_substr( $word, 0, $cut, 'UTF-8' );
				$word    = mb_substr( $word, $cut, null, 'UTF-8' );
			}

			$line = $word;
		}

		if ( '' !== $line ) {
			$lines[] = $line;
		}

		return $lines;
	}

}
