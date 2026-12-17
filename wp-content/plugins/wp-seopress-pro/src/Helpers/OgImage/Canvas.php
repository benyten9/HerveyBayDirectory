<?php
/**
 * GD drawing surface for the generated social image.
 *
 * @package SEOPressPro\Helpers\OgImage
 */

namespace SEOPressPro\Helpers\OgImage;

defined( 'ABSPATH' ) || exit;

/**
 * A 1200x630 card, drawn at twice that size and reduced on the way out.
 *
 * GD antialiases text but not the edge of a filled ellipse or of a diagonal,
 * so a rounded corner drawn at the final size comes out as a staircase.
 * Drawing at 2400x1260 and resampling down to 1200x630 costs four times the
 * pixels while the card is in memory, about 12 MB, and removes the staircase
 * everywhere at once.
 *
 * Every coordinate a caller gives is in card pixels. The scaling is this
 * class's business, nobody else's.
 *
 * @since 10.5.0
 */
class Canvas {

	const WIDTH = 1200;

	const HEIGHT = 630;

	/**
	 * How many device pixels are drawn per card pixel.
	 */
	const SCALE = 2;

	/**
	 * @var \GdImage|resource|null
	 */
	private $image;

	/**
	 * Whether every drawing call so far succeeded.
	 *
	 * A card missing one line is worse than no card: it would be served for
	 * as long as the title does not change.
	 *
	 * @var bool
	 */
	private $intact = true;

	/**
	 * @param string $background `#rrggbb`.
	 */
	public function __construct( $background = '#ffffff' ) {
		$image = imagecreatetruecolor( self::WIDTH * self::SCALE, self::HEIGHT * self::SCALE );

		if ( false === $image ) {
			$this->intact = false;
			return;
		}

		$this->image = $image;
		imagealphablending( $this->image, true );
		$this->rect( $background, 0, 0, self::WIDTH, self::HEIGHT );
	}

	/**
	 * Whether this PHP can draw a card at all.
	 *
	 * @return bool
	 */
	public static function is_supported() {
		foreach ( array( 'imagecreatetruecolor', 'imagettftext', 'imagettfbbox', 'imagepng', 'imagecopyresampled' ) as $function ) {
			if ( ! function_exists( $function ) ) {
				return false;
			}
		}

		return (bool) ( imagetypes() & IMG_PNG );
	}

	/**
	 * Whether everything asked for was drawn.
	 *
	 * @return bool
	 */
	public function intact() {
		return $this->intact && null !== $this->image;
	}

	/**
	 * Card pixels to device pixels.
	 *
	 * @param float $value Card pixels.
	 *
	 * @return int
	 */
	private function px( $value ) {
		return (int) round( $value * self::SCALE );
	}

	/**
	 * Allocate a colour, optionally transparent.
	 *
	 * @param string $hex   `#rrggbb`.
	 * @param int    $alpha 0 opaque to 127 invisible.
	 *
	 * @return int
	 */
	private function color( $hex, $alpha = 0 ) {
		list( $red, $green, $blue ) = self::rgb( $hex );

		return imagecolorallocatealpha( $this->image, $red, $green, $blue, max( 0, min( 127, (int) $alpha ) ) );
	}

	/**
	 * Red, green and blue of a hex colour.
	 *
	 * @param string $hex `#rrggbb`.
	 *
	 * @return int[]
	 */
	public static function rgb( $hex ) {
		$hex = ltrim( (string) $hex, '#' );

		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			return array( 0, 0, 0 );
		}

		return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	/**
	 * A colour between two others.
	 *
	 * @param string $from  `#rrggbb`.
	 * @param string $to    `#rrggbb`.
	 * @param float  $ratio 0 gives `$from`, 1 gives `$to`.
	 *
	 * @return string `#rrggbb`.
	 */
	public static function mix( $from, $to, $ratio ) {
		$from  = self::rgb( $from );
		$to    = self::rgb( $to );
		$ratio = max( 0, min( 1, (float) $ratio ) );

		return sprintf(
			'#%02x%02x%02x',
			(int) round( $from[0] + ( $to[0] - $from[0] ) * $ratio ),
			(int) round( $from[1] + ( $to[1] - $from[1] ) * $ratio ),
			(int) round( $from[2] + ( $to[2] - $from[2] ) * $ratio )
		);
	}

	/**
	 * How light a colour reads, 0 black to 1 white (WCAG relative luminance).
	 *
	 * @param string $hex `#rrggbb`.
	 *
	 * @return float
	 */
	public static function luminance( $hex ) {
		$channels = array();

		foreach ( self::rgb( $hex ) as $value ) {
			$value      = $value / 255;
			$channels[] = $value <= 0.03928 ? $value / 12.92 : pow( ( $value + 0.055 ) / 1.055, 2.4 );
		}

		return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
	}

	/**
	 * Black or white, whichever reads on a background.
	 *
	 * @param string $background `#rrggbb`.
	 *
	 * @return string
	 */
	public static function readable_ink( $background ) {
		return self::luminance( $background ) > 0.45 ? '#111318' : '#ffffff';
	}

	/* ------------------------------------------------------------------ shapes */

	/**
	 * @param string $hex    `#rrggbb`.
	 * @param float  $x      Left edge.
	 * @param float  $y      Top edge.
	 * @param float  $width  Width.
	 * @param float  $height Height.
	 *
	 * @return void
	 */
	public function rect( $hex, $x, $y, $width, $height ) {
		if ( ! $this->intact() ) {
			return;
		}

		imagefilledrectangle( $this->image, $this->px( $x ), $this->px( $y ), $this->px( $x + $width ) - 1, $this->px( $y + $height ) - 1, $this->color( $hex ) );
	}

	/**
	 * A rectangle with rounded corners.
	 *
	 * @param string $hex    `#rrggbb`.
	 * @param float  $x      Left edge.
	 * @param float  $y      Top edge.
	 * @param float  $width  Width.
	 * @param float  $height Height.
	 * @param float  $radius Corner radius.
	 *
	 * @return void
	 */
	public function rounded( $hex, $x, $y, $width, $height, $radius ) {
		if ( ! $this->intact() ) {
			return;
		}

		$radius = max( 0, min( $radius, min( $width, $height ) / 2 ) );

		if ( 0.0 === (float) $radius ) {
			$this->rect( $hex, $x, $y, $width, $height );
			return;
		}

		$color    = $this->color( $hex );
		$left     = $this->px( $x );
		$top      = $this->px( $y );
		$right    = $this->px( $x + $width ) - 1;
		$bottom   = $this->px( $y + $height ) - 1;
		$r        = $this->px( $radius );
		$diameter = $r * 2;

		imagefilledrectangle( $this->image, $left + $r, $top, $right - $r, $bottom, $color );
		imagefilledrectangle( $this->image, $left, $top + $r, $right, $bottom - $r, $color );
		imagefilledellipse( $this->image, $left + $r, $top + $r, $diameter, $diameter, $color );
		imagefilledellipse( $this->image, $right - $r, $top + $r, $diameter, $diameter, $color );
		imagefilledellipse( $this->image, $left + $r, $bottom - $r, $diameter, $diameter, $color );
		imagefilledellipse( $this->image, $right - $r, $bottom - $r, $diameter, $diameter, $color );
	}

	/**
	 * A filled circle, given its centre.
	 *
	 * @param string $hex      `#rrggbb`.
	 * @param float  $center_x Centre.
	 * @param float  $center_y Centre.
	 * @param float  $size     Diameter.
	 *
	 * @return void
	 */
	public function dot( $hex, $center_x, $center_y, $size ) {
		if ( ! $this->intact() ) {
			return;
		}

		imagefilledellipse( $this->image, $this->px( $center_x ), $this->px( $center_y ), $this->px( $size ), $this->px( $size ), $this->color( $hex ) );
	}

	/**
	 * A vertical veil, so text stays readable over a photograph.
	 *
	 * @param string $hex        `#rrggbb`.
	 * @param float  $y          Top edge.
	 * @param float  $height     Height.
	 * @param int    $from_alpha Alpha at the top, 0 opaque to 127 invisible.
	 * @param int    $to_alpha   Alpha at the bottom.
	 *
	 * @return void
	 */
	public function scrim( $hex, $y, $height, $from_alpha, $to_alpha ) {
		if ( ! $this->intact() || $height <= 0 ) {
			return;
		}

		$top   = $this->px( $y );
		$rows  = $this->px( $height );
		$right = $this->px( self::WIDTH ) - 1;

		for ( $row = 0; $row < $rows; $row++ ) {
			$ratio = $rows > 1 ? $row / ( $rows - 1 ) : 0;
			$alpha = (int) round( $from_alpha + ( $to_alpha - $from_alpha ) * $ratio );
			imageline( $this->image, 0, $top + $row, $right, $top + $row, $this->color( $hex, $alpha ) );
		}
	}

	/**
	 * A vertical gradient over the whole card.
	 *
	 * @param string $from Colour of the top edge.
	 * @param string $to   Colour of the bottom edge.
	 *
	 * @return void
	 */
	public function gradient( $from, $to ) {
		if ( ! $this->intact() ) {
			return;
		}

		if ( $from === $to ) {
			$this->rect( $from, 0, 0, self::WIDTH, self::HEIGHT );
			return;
		}

		$rows  = $this->px( self::HEIGHT );
		$right = $this->px( self::WIDTH ) - 1;

		for ( $row = 0; $row < $rows; $row++ ) {
			$color = $this->color( self::mix( $from, $to, $row / max( 1, $rows - 1 ) ) );
			imageline( $this->image, 0, $row, $right, $row, $color );
		}
	}

	/* -------------------------------------------------------------------- text */

	/**
	 * Width of a string, in card pixels.
	 *
	 * @param string $font Font file.
	 * @param string $text Text.
	 * @param float  $size Size in card pixels.
	 *
	 * @return int
	 */
	public function measure( $font, $text, $size ) {
		if ( '' === (string) $text ) {
			return 0;
		}

		// A font FreeType refuses warns on every call. The caller already
		// treats a width of zero and a failed draw as a card not to save.
		$box = @imagettfbbox( $this->points( $size ), 0, $font, $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Handled by the return value.

		return is_array( $box ) ? (int) round( ( $box[2] - $box[0] ) / self::SCALE ) : 0;
	}

	/**
	 * Height of a capital letter, in card pixels.
	 *
	 * Used to sit a line on its optical centre rather than on its baseline.
	 *
	 * @param string $font Font file.
	 * @param float  $size Size in card pixels.
	 *
	 * @return int
	 */
	public function cap_height( $font, $size ) {
		$box = @imagettfbbox( $this->points( $size ), 0, $font, 'H' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Handled by the return value.

		return is_array( $box ) ? (int) round( abs( $box[5] ) / self::SCALE ) : (int) round( $size * 0.7 );
	}

	/**
	 * Draw one line, its left edge at `$x` and its baseline at `$baseline`.
	 *
	 * @param string $font     Font file.
	 * @param float  $size     Size in card pixels.
	 * @param string $hex      `#rrggbb`.
	 * @param float  $x        Left edge.
	 * @param float  $baseline Baseline.
	 * @param string $text     Text.
	 * @param int    $angle    Degrees, counter-clockwise.
	 *
	 * @return void
	 */
	public function text( $font, $size, $hex, $x, $baseline, $text, $angle = 0 ) {
		if ( ! $this->intact() || '' === (string) $text ) {
			return;
		}

		$drawn = @imagettftext( $this->image, $this->points( $size ), $angle, $this->px( $x ), $this->px( $baseline ), $this->color( $hex ), $font, $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A refused font marks the card as not drawable right below.

		if ( false === $drawn ) {
			$this->intact = false;
		}
	}

	/**
	 * Draw one line, centred on `$center_x`.
	 *
	 * @param string $font     Font file.
	 * @param float  $size     Size in card pixels.
	 * @param string $hex      `#rrggbb`.
	 * @param float  $center_x Centre.
	 * @param float  $baseline Baseline.
	 * @param string $text     Text.
	 *
	 * @return void
	 */
	public function text_center( $font, $size, $hex, $center_x, $baseline, $text ) {
		$this->text( $font, $size, $hex, $center_x - $this->measure( $font, $text, $size ) / 2, $baseline, $text );
	}

	/**
	 * Draw one line, its right edge at `$right`.
	 *
	 * @param string $font     Font file.
	 * @param float  $size     Size in card pixels.
	 * @param string $hex      `#rrggbb`.
	 * @param float  $right    Right edge.
	 * @param float  $baseline Baseline.
	 * @param string $text     Text.
	 *
	 * @return void
	 */
	public function text_right( $font, $size, $hex, $right, $baseline, $text ) {
		$this->text( $font, $size, $hex, $right - $this->measure( $font, $text, $size ), $baseline, $text );
	}

	/**
	 * Draw a wrapped block, centred in a band.
	 *
	 * @param string   $font    Font file.
	 * @param float    $size    Size in card pixels.
	 * @param string[] $lines   Lines.
	 * @param string   $hex     `#rrggbb`.
	 * @param float    $x       Left edge, or the left edge of the box when centred.
	 * @param float    $top     Top of the band.
	 * @param float    $height  Height of the band.
	 * @param float    $leading Line height, as a share of the size.
	 * @param string   $align   `left` or `center`.
	 * @param float    $width   Width of the box, when centred.
	 *
	 * @return void
	 */
	public function block( $font, $size, array $lines, $hex, $x, $top, $height, $leading, $align = 'left', $width = 0 ) {
		$line_height = $size * $leading;
		$block       = count( $lines ) * $line_height;
		$cap         = $this->cap_height( $font, $size );
		$y           = $top + ( $height - $block ) / 2;

		foreach ( $lines as $index => $line ) {
			$baseline = $y + $index * $line_height + ( $line_height + $cap ) / 2;

			if ( 'center' === $align ) {
				$this->text_center( $font, $size, $hex, $x + $width / 2, $baseline, $line );
				continue;
			}

			$this->text( $font, $size, $hex, $x, $baseline, $line );
		}
	}

	/**
	 * GD wants points where the rest of this code counts pixels.
	 *
	 * @param float $size Size in card pixels.
	 *
	 * @return float
	 */
	private function points( $size ) {
		return $size * self::SCALE * 0.75;
	}

	/* ------------------------------------------------------------------ images */

	/**
	 * Draw an image cropped to fill a box, as CSS `object-fit: cover` does.
	 *
	 * @param string $path    Image file.
	 * @param float  $x       Left edge.
	 * @param float  $y       Top edge.
	 * @param float  $width   Width.
	 * @param float  $height  Height.
	 * @param float  $focal_x 0 keeps the left edge, 1 the right.
	 * @param float  $focal_y 0 keeps the top edge, 1 the bottom.
	 *
	 * @return bool Whether it was drawn.
	 */
	public function cover( $path, $x, $y, $width, $height, $focal_x = 0.5, $focal_y = 0.5 ) {
		if ( ! $this->intact() ) {
			return false;
		}

		$source = self::read( $path );

		if ( ! $source ) {
			return false;
		}

		$source_width  = imagesx( $source );
		$source_height = imagesy( $source );
		$box_width     = $this->px( $width );
		$box_height    = $this->px( $height );

		$scale = max( $box_width / $source_width, $box_height / $source_height );
		$crop_width  = (int) round( $box_width / $scale );
		$crop_height = (int) round( $box_height / $scale );
		$crop_x      = (int) round( ( $source_width - $crop_width ) * max( 0, min( 1, $focal_x ) ) );
		$crop_y      = (int) round( ( $source_height - $crop_height ) * max( 0, min( 1, $focal_y ) ) );

		$drawn = imagecopyresampled( $this->image, $source, $this->px( $x ), $this->px( $y ), $crop_x, $crop_y, $box_width, $box_height, $crop_width, $crop_height );

		self::free( $source );

		return (bool) $drawn;
	}

	/**
	 * Draw a covered image with rounded corners.
	 *
	 * The corners are painted back in the colour behind the image rather
	 * than masked with alpha: GD has no clipping path, and a mask built
	 * pixel by pixel over a 900x880 area is roughly 800,000 calls.
	 *
	 * @param string $path       Image file.
	 * @param float  $x          Left edge.
	 * @param float  $y          Top edge.
	 * @param float  $width      Width.
	 * @param float  $height     Height.
	 * @param float  $radius     Corner radius.
	 * @param string $behind     `#rrggbb` of what the corners sit on.
	 * @param float  $focal_x    0 keeps the left edge, 1 the right.
	 * @param float  $focal_y    0 keeps the top edge, 1 the bottom.
	 *
	 * @return bool Whether it was drawn.
	 */
	public function cover_rounded( $path, $x, $y, $width, $height, $radius, $behind, $focal_x = 0.5, $focal_y = 0.5 ) {
		if ( ! $this->cover( $path, $x, $y, $width, $height, $focal_x, $focal_y ) ) {
			return false;
		}

		$radius = max( 0, min( $radius, min( $width, $height ) / 2 ) );

		if ( 0.0 === (float) $radius ) {
			return true;
		}

		$color  = $this->color( $behind );
		$left   = $this->px( $x );
		$top    = $this->px( $y );
		$right  = $this->px( $x + $width ) - 1;
		$bottom = $this->px( $y + $height ) - 1;
		$r      = $this->px( $radius );

		for ( $row = 0; $row < $r; $row++ ) {
			// Horizontal distance from the edge to the arc on this row.
			$inset = (int) ceil( $r - sqrt( max( 0, $r * $r - pow( $r - $row - 0.5, 2 ) ) ) );

			if ( $inset <= 0 ) {
				continue;
			}

			imagefilledrectangle( $this->image, $left, $top + $row, $left + $inset - 1, $top + $row, $color );
			imagefilledrectangle( $this->image, $right - $inset + 1, $top + $row, $right, $top + $row, $color );
			imagefilledrectangle( $this->image, $left, $bottom - $row, $left + $inset - 1, $bottom - $row, $color );
			imagefilledrectangle( $this->image, $right - $inset + 1, $bottom - $row, $right, $bottom - $row, $color );
		}

		return true;
	}

	/**
	 * Draw an image scaled to a height, keeping its transparency.
	 *
	 * @param string $path   Image file.
	 * @param float  $x      Left edge.
	 * @param float  $y      Top edge.
	 * @param float  $height Height.
	 *
	 * @return float The width it was drawn at, 0 when it was not drawn.
	 */
	public function image( $path, $x, $y, $height ) {
		if ( ! $this->intact() ) {
			return 0;
		}

		$source = self::read( $path );

		if ( ! $source ) {
			return 0;
		}

		imagealphablending( $source, true );
		imagesavealpha( $source, true );

		$source_width  = imagesx( $source );
		$source_height = imagesy( $source );
		$width         = $height * $source_width / max( 1, $source_height );

		imagecopyresampled( $this->image, $source, $this->px( $x ), $this->px( $y ), 0, 0, $this->px( $width ), $this->px( $height ), $source_width, $source_height );

		self::free( $source );

		return $width;
	}

	/**
	 * Width an image would be drawn at, for a given height.
	 *
	 * @param string $path   Image file.
	 * @param float  $height Height.
	 *
	 * @return float 0 when the file cannot be read.
	 */
	public static function image_width( $path, $height ) {
		if ( ! is_string( $path ) || '' === $path || ! is_readable( $path ) ) {
			return 0;
		}

		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file we cannot read is a card without a logo.

		if ( ! is_array( $info ) || empty( $info[1] ) ) {
			return 0;
		}

		return $height * $info[0] / $info[1];
	}

	/**
	 * Read an image file GD can open.
	 *
	 * @param string $path File.
	 *
	 * @return \GdImage|resource|null
	 */
	public static function read( $path ) {
		if ( ! is_string( $path ) || '' === $path || ! is_readable( $path ) ) {
			return null;
		}

		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file we cannot read is a card without a photo, not a warning in the log.

		if ( ! is_array( $info ) || ! isset( $info[2] ) ) {
			return null;
		}

		$readers = array(
			IMAGETYPE_JPEG => 'imagecreatefromjpeg',
			IMAGETYPE_PNG  => 'imagecreatefrompng',
			IMAGETYPE_GIF  => 'imagecreatefromgif',
			IMAGETYPE_WEBP => 'imagecreatefromwebp',
		);

		if ( defined( 'IMAGETYPE_AVIF' ) ) {
			$readers[ IMAGETYPE_AVIF ] = 'imagecreatefromavif';
		}

		if ( ! isset( $readers[ $info[2] ] ) || ! function_exists( $readers[ $info[2] ] ) ) {
			return null;
		}

		$image = @call_user_func( $readers[ $info[2] ], $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Same.

		return $image ? $image : null;
	}

	/**
	 * Whether GD on this server can open a file of this type.
	 *
	 * @param string $path File.
	 *
	 * @return bool
	 */
	public static function can_read( $path ) {
		$image = self::read( $path );

		if ( ! $image ) {
			return false;
		}

		self::free( $image );

		return true;
	}

	/**
	 * Quality a card holding a photograph is encoded at.
	 *
	 * Measured on a 1200x630 card over a photograph: 405 KB as a PNG, 68 KB
	 * at this quality, with no difference anyone reads in a feed. A card of
	 * flat colours and text stays a PNG, where it is both smaller and sharp.
	 */
	const JPEG_QUALITY = 82;

	/**
	 * The card as a PNG, reduced to its final size.
	 *
	 * @return string|null PNG bytes, or null when a line could not be drawn.
	 */
	public function png() {
		return $this->encode( 'png' );
	}

	/**
	 * The card as image bytes, reduced to its final size.
	 *
	 * @param string $format `png` or `jpg`.
	 *
	 * @return string|null Bytes, or null when a line could not be drawn.
	 */
	public function encode( $format = 'png' ) {
		if ( ! $this->intact() ) {
			return null;
		}

		$final = imagecreatetruecolor( self::WIDTH, self::HEIGHT );

		if ( false === $final ) {
			return null;
		}

		imagecopyresampled( $final, $this->image, 0, 0, 0, 0, self::WIDTH, self::HEIGHT, self::WIDTH * self::SCALE, self::HEIGHT * self::SCALE );

		ob_start();
		$written = 'jpg' === $format && function_exists( 'imagejpeg' )
			? imagejpeg( $final, null, self::JPEG_QUALITY )
			: imagepng( $final );
		$bytes   = ob_get_clean();

		self::free( $final );

		return $written ? $bytes : null;
	}

	/**
	 * Media type of a card format.
	 *
	 * @param string $format `png` or `jpg`.
	 *
	 * @return string
	 */
	public static function mime( $format ) {
		return 'jpg' === $format ? 'image/jpeg' : 'image/png';
	}

	/**
	 * Release the device-sized image.
	 *
	 * @return void
	 */
	public function destroy() {
		if ( null !== $this->image ) {
			self::free( $this->image );
			$this->image = null;
		}
	}

	/**
	 * Free an image on the PHP versions where that is still a thing.
	 *
	 * @param \GdImage|resource $image Image.
	 *
	 * @return void
	 */
	private static function free( $image ) {
		if ( PHP_VERSION_ID < 80000 ) {
			imagedestroy( $image ); // phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions -- A no-op since PHP 8, still frees the image before it.
		}
	}
}
