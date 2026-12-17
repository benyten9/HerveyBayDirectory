<?php
/**
 * Which characters a font file can draw.
 *
 * @package SEOPressPro\Helpers\OgImage
 */

namespace SEOPressPro\Helpers\OgImage;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the character map of a TrueType or OpenType font.
 *
 * FreeType draws an empty box for a character the font has no glyph for, and
 * GD reports success all the same. A title in a script the bundled face does
 * not cover (Arabic, Hebrew, Chinese, Cyrillic for Anton) would turn into a
 * row of boxes on every share. Reading the font's own `cmap` table answers the
 * question for whatever font is in use, the bundled ones or one supplied
 * through the `seopress_og_image_fonts` filter.
 *
 * Only uncompressed TrueType (`0x00010000`, `true`) and OpenType (`OTTO`)
 * files are read. WOFF and WOFF2 compress their tables, FreeType in GD cannot
 * draw WOFF2 at all, and a collection (`ttcf`) holds several fonts: each of
 * them reads as unusable, which turns the feature off rather than drawing
 * boxes.
 *
 * @since 10.5.0
 */
class FontCoverage {

	/**
	 * Parsed character maps, by font path. False for a font that cannot be read.
	 *
	 * @var array<string, array|false>
	 */
	private static $maps = array();

	/**
	 * Whether the font at `$path` can be read and holds a Unicode character map.
	 *
	 * @param string $path Font file path.
	 *
	 * @return bool
	 */
	public static function is_readable_font( $path ) {
		return false !== self::map( $path );
	}

	/**
	 * Whether the font has a glyph for a code point.
	 *
	 * @param string $path      Font file path.
	 * @param int    $codepoint Unicode code point.
	 *
	 * @return bool
	 */
	public static function covers( $path, $codepoint ) {
		$map = self::map( $path );

		if ( false === $map ) {
			return false;
		}

		if ( 12 === $map['format'] ) {
			foreach ( $map['groups'] as $group ) {
				if ( $codepoint >= $group[0] && $codepoint <= $group[1] ) {
					return 0 !== $group[2] + ( $codepoint - $group[0] );
				}
			}

			return false;
		}

		if ( $codepoint > 0xFFFF ) {
			return false;
		}

		foreach ( $map['segments'] as $index => $segment ) {
			list( $start, $end, $delta, $range_offset ) = $segment;

			if ( $codepoint > $end ) {
				continue;
			}

			if ( $codepoint < $start ) {
				return false;
			}

			if ( 0 === $range_offset ) {
				return 0 !== ( ( $codepoint + $delta ) & 0xFFFF );
			}

			// idRangeOffset counts bytes from its own slot in the array, so the
			// glyph index sits that far past the segment's position.
			$glyph_slot = (int) ( $range_offset / 2 ) + ( $codepoint - $start ) - ( $map['segment_count'] - $index );

			if ( ! isset( $map['glyphs'][ $glyph_slot ] ) || 0 === $map['glyphs'][ $glyph_slot ] ) {
				return false;
			}

			return 0 !== ( ( $map['glyphs'][ $glyph_slot ] + $delta ) & 0xFFFF );
		}

		return false;
	}

	/**
	 * Prepare a string for drawing with a font.
	 *
	 * Characters the font draws are kept. Emoji and other symbols, and the
	 * invisible joiners and variation selectors that travel with them, are
	 * dropped when the font lacks them: a title losing its emoji still reads
	 * the same. Any other missing character (a letter, a digit, punctuation)
	 * would change what the text says, so the string is refused.
	 *
	 * @param string $path Font file path.
	 * @param string $text Text to draw.
	 *
	 * @return string|null The text to draw, or null when the font cannot draw it.
	 */
	public static function prepare( $path, $text ) {
		if ( ! self::is_readable_font( $path ) ) {
			return null;
		}

		$text = (string) $text;

		if ( class_exists( '\Normalizer' ) ) {
			$normalized = \Normalizer::normalize( $text, \Normalizer::FORM_C );
			if ( is_string( $normalized ) ) {
				$text = $normalized;
			}
		}

		$characters = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );

		if ( false === $characters ) {
			return null;
		}

		$kept = '';

		foreach ( $characters as $character ) {
			if ( preg_match( '/^\s$/u', $character ) ) {
				$kept .= ' ';
				continue;
			}

			if ( self::covers( $path, self::codepoint( $character ) ) ) {
				$kept .= $character;
				continue;
			}

			// Symbols (emoji, dingbats), format characters (joiners, direction
			// marks) and variation selectors carry no wording.
			if ( preg_match( '/^[\p{So}\p{Sk}\p{Cf}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}\x{1F3FB}-\x{1F3FF}\x{E0020}-\x{E007F}]$/u', $character ) ) {
				continue;
			}

			return null;
		}

		return trim( (string) preg_replace( '/\s+/u', ' ', $kept ) );
	}

	/**
	 * Unicode code point of a single UTF-8 character.
	 *
	 * `mb_ord()` is not used: WordPress only replaces it since 7.1, and this
	 * runs from the og:image filter during `wp_head`, so a host without
	 * mbstring on an older WordPress would lose the post's page to a fatal
	 * error. The character comes from `preg_split( '//u' )`, which only splits
	 * valid UTF-8, so the bytes are decoded as they are.
	 *
	 * @param string $character One UTF-8 encoded character.
	 *
	 * @return int The code point, or -1 for an empty string.
	 */
	public static function codepoint( $character ) {
		$character = (string) $character;

		if ( '' === $character ) {
			return -1;
		}

		$first = ord( $character[0] );

		if ( $first < 0x80 ) {
			return $first;
		}

		if ( $first >= 0xF0 ) {
			$length    = 4;
			$codepoint = $first & 0x07;
		} elseif ( $first >= 0xE0 ) {
			$length    = 3;
			$codepoint = $first & 0x0F;
		} else {
			$length    = 2;
			$codepoint = $first & 0x1F;
		}

		for ( $i = 1; $i < $length && $i < strlen( $character ); $i++ ) {
			$codepoint = ( $codepoint << 6 ) | ( ord( $character[ $i ] ) & 0x3F );
		}

		return $codepoint;
	}

	/**
	 * Read and cache the Unicode character map of a font.
	 *
	 * @param string $path Font file path.
	 *
	 * @return array|false
	 */
	private static function map( $path ) {
		$path = (string) $path;

		if ( ! array_key_exists( $path, self::$maps ) ) {
			self::$maps[ $path ] = self::read_map( $path );
		}

		return self::$maps[ $path ];
	}

	/**
	 * Parse the `cmap` table of a font file.
	 *
	 * @param string $path Font file path.
	 *
	 * @return array|false
	 */
	private static function read_map( $path ) {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return false;
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reads a local font file in place, WP_Filesystem offers no seek.

		if ( false === $handle ) {
			return false;
		}

		$map = self::read_map_from_handle( $handle );

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs the fopen() above.

		return $map;
	}

	/**
	 * Parse the `cmap` table from an open font file.
	 *
	 * @param resource $handle Open font file.
	 *
	 * @return array|false
	 */
	private static function read_map_from_handle( $handle ) {
		$header = fread( $handle, 12 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See read_map().

		if ( false === $header || 12 !== strlen( $header ) ) {
			return false;
		}

		$signature = substr( $header, 0, 4 );

		if ( "\x00\x01\x00\x00" !== $signature && 'true' !== $signature && 'OTTO' !== $signature ) {
			return false;
		}

		$table_count = unpack( 'n', substr( $header, 4, 2 ) )[1];
		$directory   = fread( $handle, 16 * $table_count ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See read_map().

		if ( false === $directory || strlen( $directory ) !== 16 * $table_count ) {
			return false;
		}

		$cmap_offset = null;
		$cmap_length = 0;

		for ( $i = 0; $i < $table_count; $i++ ) {
			$record = substr( $directory, 16 * $i, 16 );

			if ( 'cmap' === substr( $record, 0, 4 ) ) {
				$values      = unpack( 'Noffset/Nlength', substr( $record, 8, 8 ) );
				$cmap_offset = $values['offset'];
				$cmap_length = $values['length'];
				break;
			}
		}

		// A character map past a few megabytes is not something a title card
		// needs to read; it also keeps a hostile file from exhausting memory.
		if ( null === $cmap_offset || $cmap_length < 4 || $cmap_length > 8 * MB_IN_BYTES ) {
			return false;
		}

		if ( 0 !== fseek( $handle, $cmap_offset ) ) {
			return false;
		}

		$cmap = fread( $handle, $cmap_length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See read_map().

		if ( false === $cmap || strlen( $cmap ) !== $cmap_length ) {
			return false;
		}

		return self::parse_cmap( $cmap );
	}

	/**
	 * Pick the best Unicode subtable of a `cmap` table and parse it.
	 *
	 * @param string $cmap Raw `cmap` table.
	 *
	 * @return array|false
	 */
	private static function parse_cmap( $cmap ) {
		$length         = strlen( $cmap );
		$subtable_count = unpack( 'n', substr( $cmap, 2, 2 ) )[1];
		$full           = null;
		$basic          = null;

		for ( $i = 0; $i < $subtable_count; $i++ ) {
			$position = 4 + 8 * $i;

			if ( $position + 8 > $length ) {
				return false;
			}

			$record = unpack( 'nplatform/nencoding/Noffset', substr( $cmap, $position, 8 ) );

			if ( $record['offset'] + 2 > $length ) {
				continue;
			}

			$unicode = 0 === $record['platform'] || ( 3 === $record['platform'] && in_array( $record['encoding'], array( 1, 10 ), true ) );

			if ( ! $unicode ) {
				continue;
			}

			$format = unpack( 'n', substr( $cmap, $record['offset'], 2 ) )[1];

			if ( 12 === $format && null === $full ) {
				$full = $record['offset'];
			} elseif ( 4 === $format && null === $basic ) {
				$basic = $record['offset'];
			}
		}

		if ( null !== $full ) {
			return self::parse_format_12( $cmap, $full );
		}

		if ( null !== $basic ) {
			return self::parse_format_4( $cmap, $basic );
		}

		return false;
	}

	/**
	 * Parse a format 4 subtable (Basic Multilingual Plane).
	 *
	 * @param string $cmap   Raw `cmap` table.
	 * @param int    $offset Subtable offset.
	 *
	 * @return array|false
	 */
	private static function parse_format_4( $cmap, $offset ) {
		if ( $offset + 14 > strlen( $cmap ) ) {
			return false;
		}

		$header   = unpack( 'nformat/nlength/nlanguage/nsegx2', substr( $cmap, $offset, 8 ) );
		$segments = (int) ( $header['segx2'] / 2 );
		$end      = $offset + $header['length'];

		if ( 0 === $segments || $end > strlen( $cmap ) ) {
			return false;
		}

		$ends_at   = $offset + 14;
		$starts_at = $ends_at + 2 * $segments + 2;
		$deltas_at = $starts_at + 2 * $segments;
		$ranges_at = $deltas_at + 2 * $segments;
		$glyphs_at = $ranges_at + 2 * $segments;

		if ( $glyphs_at > $end ) {
			return false;
		}

		$ends   = array_values( unpack( 'n*', substr( $cmap, $ends_at, 2 * $segments ) ) );
		$starts = array_values( unpack( 'n*', substr( $cmap, $starts_at, 2 * $segments ) ) );
		$deltas = array_values( unpack( 'n*', substr( $cmap, $deltas_at, 2 * $segments ) ) );
		$ranges = array_values( unpack( 'n*', substr( $cmap, $ranges_at, 2 * $segments ) ) );
		$glyphs = $glyphs_at < $end ? array_values( unpack( 'n*', substr( $cmap, $glyphs_at, $end - $glyphs_at - ( ( $end - $glyphs_at ) % 2 ) ) ) ) : array();

		$parsed = array();
		for ( $i = 0; $i < $segments; $i++ ) {
			$parsed[] = array( $starts[ $i ], $ends[ $i ], $deltas[ $i ], $ranges[ $i ] );
		}

		return array(
			'format'        => 4,
			'segments'      => $parsed,
			'segment_count' => $segments,
			'glyphs'        => $glyphs,
		);
	}

	/**
	 * Parse a format 12 subtable (every plane, emoji included).
	 *
	 * @param string $cmap   Raw `cmap` table.
	 * @param int    $offset Subtable offset.
	 *
	 * @return array|false
	 */
	private static function parse_format_12( $cmap, $offset ) {
		if ( $offset + 16 > strlen( $cmap ) ) {
			return false;
		}

		$count = unpack( 'N', substr( $cmap, $offset + 12, 4 ) )[1];

		if ( $offset + 16 + 12 * $count > strlen( $cmap ) ) {
			return false;
		}

		$groups = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$groups[] = array_values( unpack( 'N3', substr( $cmap, $offset + 16 + 12 * $i, 12 ) ) );
		}

		return array(
			'format' => 12,
			'groups' => $groups,
		);
	}
}
