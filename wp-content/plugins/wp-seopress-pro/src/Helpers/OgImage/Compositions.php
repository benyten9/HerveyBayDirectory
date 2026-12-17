<?php
/**
 * The layouts a generated social image can be drawn in.
 *
 * @package SEOPressPro\Helpers\OgImage
 */

namespace SEOPressPro\Helpers\OgImage;

defined( 'ABSPATH' ) || exit;

/**
 * Draws a spec and its content onto a canvas.
 *
 * One method per layout. They share the colours, the fonts and the title
 * fitting, and nothing else: a layout is a composition, not a set of options
 * on a single arrangement, which is what the first version of this card was
 * and why every site shared the same look.
 *
 * @since 10.5.0
 */
class Compositions {

	/**
	 * Draw a card.
	 *
	 * @param array $spec    Normalized spec, see Spec::normalize().
	 * @param array $content Strings and files: `title`, `site`, `date`, `domain`, `photo`, `logo`.
	 *
	 * @return Canvas
	 */
	public static function draw( array $spec, array $content ) {
		$theme  = self::theme( $spec );
		$canvas = new Canvas( $theme['canvas'] );
		$method = str_replace( '-', '_', self::layout_for( $spec, $content ) );
		$method = method_exists( __CLASS__, $method ) ? $method : 'plain';

		self::$method( $canvas, $spec, $content, $theme );

		return $canvas;
	}

	/**
	 * The layout actually drawn.
	 *
	 * Three of the photograph layouts are built around the image: without
	 * one they would show an empty tinted block, which reads as a picture
	 * that failed to load rather than as a design. They fall back to the
	 * plain card. The two that hold their own are left alone: the full-bleed
	 * layout paints its gradient, and the inset panel simply widens its text.
	 *
	 * @param array $spec    Normalized spec.
	 * @param array $content Content.
	 *
	 * @return string
	 */
	public static function layout_for( array $spec, array $content ) {
		if ( ! empty( $content['photo'] ) ) {
			return $spec['layout'];
		}

		return in_array( $spec['layout'], array( 'photo-split', 'photo-band', 'dark-panel' ), true ) ? 'plain' : $spec['layout'];
	}

	/**
	 * Colours of a spec.
	 *
	 * @param array $spec Normalized spec.
	 *
	 * @return array{canvas: string, ink: string, muted: string, line: string, accent: string}
	 */
	public static function theme( array $spec ) {
		if ( 'dark' === $spec['scheme'] ) {
			return array(
				'canvas' => '#14161a',
				'ink'    => '#ffffff',
				'muted'  => '#9298a2',
				'line'   => '#2a2c31',
				'accent' => $spec['accent'],
			);
		}

		return array(
			'canvas' => '#ffffff',
			'ink'    => '#111318',
			'muted'  => '#8b8f98',
			'line'   => '#e8e9ec',
			'accent' => $spec['accent'],
		);
	}

	/**
	 * The fonts a card is drawn with.
	 *
	 * Content::prepare() sets `_title_font` when the headline face cannot
	 * draw the title and the smaller face of the same family can. Honouring
	 * it here keeps that decision in one place.
	 *
	 * @param array $spec    Normalized spec.
	 * @param array $content Content.
	 *
	 * @return array{title: string, text: string}
	 */
	private static function fonts( array $spec, array $content ) {
		$fonts = Fonts::family( $spec['title_font'] );

		if ( ! empty( $content['_title_font'] ) && is_string( $content['_title_font'] ) ) {
			$fonts['title'] = $content['_title_font'];
		}

		return $fonts;
	}

	/**
	 * Largest size at which the title fits its box, and the lines it makes.
	 *
	 * @param Canvas $canvas  Canvas, for its measurements.
	 * @param string $font    Font file.
	 * @param string $title   Title.
	 * @param float  $width   Box width.
	 * @param float  $height  Box height.
	 * @param float  $start   Largest size to try.
	 * @param float  $leading Line height, as a share of the size.
	 *
	 * @return array{0: int, 1: string[]}
	 */
	private static function fit( Canvas $canvas, $font, $title, $width, $height, $start, $leading ) {
		$measure = function ( $text, $size ) use ( $canvas, $font ) {
			return $canvas->measure( $font, $text, $size );
		};

		$minimum = max( 24, (int) round( $start * 0.42 ) );

		for ( $size = (int) $start; $size >= $minimum; $size -= 2 ) {
			$lines = CardLayout::wrap( $title, $size, $width, $measure );

			if ( count( $lines ) * $size * $leading <= $height ) {
				return array( $size, $lines );
			}
		}

		// Nothing fits: take the smallest size and drop the lines that
		// overflow, so the card is short rather than overrun.
		$lines     = CardLayout::wrap( $title, $minimum, $width, $measure );
		$max_lines = max( 1, (int) floor( $height / ( $minimum * $leading ) ) );

		if ( count( $lines ) > $max_lines ) {
			$lines   = array_slice( $lines, 0, $max_lines );
			$last    = (string) array_pop( $lines );
			$lines[] = rtrim( $last, " \t.,;:-" ) . '…';
		}

		return array( $minimum, $lines );
	}

	/**
	 * Alpha the scrim reaches at its darkest end.
	 *
	 * @param array $spec Normalized spec.
	 *
	 * @return int 0 opaque to 127 invisible.
	 */
	private static function scrim_alpha( array $spec ) {
		return (int) round( 127 * ( 1 - $spec['scrim'] / 100 ) );
	}

	/**
	 * Draw the logo and the site name, and say how wide the row came out.
	 *
	 * @param Canvas $canvas   Canvas.
	 * @param array  $spec     Normalized spec.
	 * @param array  $content  Content.
	 * @param string $font     Text font file.
	 * @param string $ink      `#rrggbb`.
	 * @param float  $x        Left edge.
	 * @param float  $y        Top edge of the row.
	 * @param float  $height   Height of the logo.
	 * @param float  $size     Size of the site name.
	 *
	 * @return void
	 */
	private static function identity( Canvas $canvas, array $spec, array $content, $font, $ink, $x, $y, $height, $size ) {
		$cursor = $x;

		if ( $spec['show_logo'] && ! empty( $content['logo'] ) ) {
			$width = $canvas->image( $content['logo'], $cursor, $y, $height );

			if ( $width > 0 ) {
				$cursor += $width + $height * 0.34;
			}
		}

		if ( $spec['show_site'] && '' !== (string) $content['site'] ) {
			$baseline = $y + ( $height + $canvas->cap_height( $font, $size ) ) / 2;
			$canvas->text( $font, $size, $ink, $cursor, $baseline, $content['site'] );
		}
	}

	/* ----------------------------------------------------------- the layouts */

	/**
	 * The photograph fills the card, the title sits in its lower half.
	 *
	 * @param Canvas $canvas  Canvas.
	 * @param array  $spec    Normalized spec.
	 * @param array  $content Content.
	 * @param array  $theme   Colours.
	 *
	 * @return void
	 */
	private static function photo_full( Canvas $canvas, array $spec, array $content, array $theme ) {
		$fonts = self::fonts( $spec, $content );
		$dark  = self::scrim_alpha( $spec );

		$drawn = ! empty( $content['photo'] ) && $canvas->cover( $content['photo'], 0, 0, Canvas::WIDTH, Canvas::HEIGHT, $spec['focal_x'], $spec['focal_y'] );

		if ( ! $drawn ) {
			$canvas->gradient( $theme['accent'], Canvas::mix( $theme['accent'], '#000000', 0.45 ) );
		} else {
			$canvas->scrim( '#000000', 250, 380, 127, $dark );
			$canvas->scrim( '#000000', 0, 170, min( 127, $dark + 50 ), 127 );
		}

		self::identity( $canvas, $spec, $content, $fonts['text'], '#ffffff', 72, 60, 52, 24 );

		list( $size, $lines ) = self::fit( $canvas, $fonts['title'], $content['title'], 1000, 230, 64, 1.2 );
		$canvas->block( $fonts['title'], $size, $lines, '#ffffff', 72, 330, 190, 1.2 );

		self::footer( $canvas, $spec, $content, $fonts['text'], '#d8dade', '#d8dade', 72, 1128, 566, 21 );
	}

	/**
	 * The photograph takes the right side, the text the left.
	 *
	 * @param Canvas $canvas  Canvas.
	 * @param array  $spec    Normalized spec.
	 * @param array  $content Content.
	 * @param array  $theme   Colours.
	 *
	 * @return void
	 */
	private static function photo_split( Canvas $canvas, array $spec, array $content, array $theme ) {
		$fonts = self::fonts( $spec, $content );

		if ( empty( $content['photo'] ) || ! $canvas->cover( $content['photo'], 660, 0, 540, Canvas::HEIGHT, $spec['focal_x'], $spec['focal_y'] ) ) {
			$canvas->rect( Canvas::mix( $theme['canvas'], $theme['accent'], 0.18 ), 660, 0, 540, Canvas::HEIGHT );
		}

		self::identity( $canvas, $spec, $content, $fonts['text'], $theme['ink'], 80, 66, 46, 23 );

		list( $size, $lines ) = self::fit( $canvas, $fonts['title'], $content['title'], 500, 290, 56, 1.24 );
		$canvas->block( $fonts['title'], $size, $lines, $theme['ink'], 80, 150, 320, 1.24 );

		$canvas->rect( $theme['accent'], 80, 492, 40, 4 );
		self::footer( $canvas, $spec, $content, $fonts['text'], $theme['muted'], $theme['muted'], 80, 580, 556, 20, false );
	}

	/**
	 * The photograph is a band across the top.
	 *
	 * @param Canvas $canvas  Canvas.
	 * @param array  $spec    Normalized spec.
	 * @param array  $content Content.
	 * @param array  $theme   Colours.
	 *
	 * @return void
	 */
	private static function photo_band( Canvas $canvas, array $spec, array $content, array $theme ) {
		$fonts = self::fonts( $spec, $content );

		if ( empty( $content['photo'] ) || ! $canvas->cover( $content['photo'], 0, 0, Canvas::WIDTH, 300, $spec['focal_x'], $spec['focal_y'] ) ) {
			$canvas->rect( Canvas::mix( $theme['canvas'], $theme['accent'], 0.18 ), 0, 0, Canvas::WIDTH, 300 );
		}

		$canvas->rect( $theme['accent'], 0, 300, Canvas::WIDTH, 5 );

		self::identity( $canvas, $spec, $content, $fonts['text'], $theme['ink'], 80, 346, 44, 23 );

		list( $size, $lines ) = self::fit( $canvas, $fonts['title'], $content['title'], 1040, 150, 56, 1.2 );
		$canvas->block( $fonts['title'], $size, $lines, $theme['ink'], 80, 420, 110, 1.2 );

		self::footer( $canvas, $spec, $content, $fonts['text'], $theme['muted'], $theme['muted'], 80, 1120, 580, 20 );
	}

	/**
	 * A panel on a tinted background, with the photograph as a thumbnail.
	 *
	 * @param Canvas $canvas  Canvas.
	 * @param array  $spec    Normalized spec.
	 * @param array  $content Content.
	 * @param array  $theme   Colours.
	 *
	 * @return void
	 */
	private static function photo_inset( Canvas $canvas, array $spec, array $content, array $theme ) {
		$fonts = self::fonts( $spec, $content );
		$panel = 'dark' === $spec['scheme'] ? '#1b1e24' : '#ffffff';

		$canvas->rect( Canvas::mix( $theme['canvas'], $theme['accent'], 0.12 ), 0, 0, Canvas::WIDTH, Canvas::HEIGHT );
		$canvas->rounded( $panel, 48, 48, Canvas::WIDTH - 96, Canvas::HEIGHT - 96, 28 );

		$has_photo = ! empty( $content['photo'] ) && $canvas->cover_rounded( $content['photo'], 700, 96, 452, 438, 20, $panel, $spec['focal_x'], $spec['focal_y'] );
		$text_wide = $has_photo ? 540 : 1000;

		self::identity( $canvas, $spec, $content, $fonts['text'], $theme['ink'], 100, 104, 44, 22 );

		list( $size, $lines ) = self::fit( $canvas, $fonts['title'], $content['title'], $text_wide, 250, $has_photo ? 52 : 64, 1.25 );
		$canvas->block( $fonts['title'], $size, $lines, $theme['ink'], 100, 180, 290, 1.25 );

		self::footer( $canvas, $spec, $content, $fonts['text'], $theme['muted'], $theme['muted'], 100, 1100, 510, 19, ! $has_photo );
	}

	/**
	 * Everything on the centre line, no photograph.
	 *
	 * @param Canvas $canvas  Canvas.
	 * @param array  $spec    Normalized spec.
	 * @param array  $content Content.
	 * @param array  $theme   Colours.
	 *
	 * @return void
	 */
	private static function logo_centered( Canvas $canvas, array $spec, array $content, array $theme ) {
		$fonts = self::fonts( $spec, $content );
		$mark  = 64;
		$width = $spec['show_logo'] && ! empty( $content['logo'] ) ? Canvas::image_width( $content['logo'], $mark ) : 0;

		if ( $width > 0 ) {
			$canvas->image( $content['logo'], ( Canvas::WIDTH - $width ) / 2, 62, $mark );
		} elseif ( $spec['show_site'] && '' !== (string) $content['site'] ) {
			$pill = $canvas->measure( $fonts['text'], $content['site'], 22 ) + 56;
			$canvas->rounded( Canvas::mix( $theme['canvas'], $theme['ink'], 0.07 ), ( Canvas::WIDTH - $pill ) / 2, 62, $pill, 46, 23 );
			$canvas->text_center( $fonts['text'], 22, $theme['muted'], Canvas::WIDTH / 2, 92, $content['site'] );
		}

		list( $size, $lines ) = self::fit( $canvas, $fonts['title'], $content['title'], 920, 260, 68, 1.26 );
		$canvas->block( $fonts['title'], $size, $lines, $theme['ink'], 140, 180, 280, 1.26, 'center', 920 );

		$canvas->rect( $theme['accent'], ( Canvas::WIDTH - 44 ) / 2, 492, 44, 4 );

		if ( $spec['show_domain'] && '' !== (string) $content['domain'] ) {
			$canvas->text_center( $fonts['text'], 21, $theme['muted'], Canvas::WIDTH / 2, 560, $content['domain'] );
		}
	}

	/**
	 * A solid panel for the text, the photograph beside it.
	 *
	 * @param Canvas $canvas  Canvas.
	 * @param array  $spec    Normalized spec.
	 * @param array  $content Content.
	 * @param array  $theme   Colours.
	 *
	 * @return void
	 */
	private static function dark_panel( Canvas $canvas, array $spec, array $content, array $theme ) {
		$fonts = self::fonts( $spec, $content );
		$panel = 'dark' === $spec['scheme'] ? '#ffffff' : '#14161a';
		$ink   = Canvas::readable_ink( $panel );
		$muted = Canvas::mix( $ink, $panel, 0.45 );

		if ( empty( $content['photo'] ) || ! $canvas->cover( $content['photo'], 520, 0, 680, Canvas::HEIGHT, $spec['focal_x'], $spec['focal_y'] ) ) {
			$canvas->rect( Canvas::mix( $panel, $theme['accent'], 0.55 ), 520, 0, 680, Canvas::HEIGHT );
		}

		$canvas->rect( $panel, 0, 0, 520, Canvas::HEIGHT );

		self::identity( $canvas, $spec, $content, $fonts['text'], $ink, 72, 64, 48, 23 );

		list( $size, $lines ) = self::fit( $canvas, $fonts['title'], $content['title'], 380, 300, 52, 1.26 );
		$canvas->block( $fonts['title'], $size, $lines, $ink, 72, 160, 320, 1.26 );

		$canvas->rect( $theme['accent'], 72, 500, 40, 4 );

		if ( $spec['show_domain'] && '' !== (string) $content['domain'] ) {
			$canvas->text( $fonts['text'], 20, $muted, 72, 560, $content['domain'] );
		}
	}

	/**
	 * Title, identity and footer on a flat background. No photograph.
	 *
	 * @param Canvas $canvas  Canvas.
	 * @param array  $spec    Normalized spec.
	 * @param array  $content Content.
	 * @param array  $theme   Colours.
	 *
	 * @return void
	 */
	private static function plain( Canvas $canvas, array $spec, array $content, array $theme ) {
		$fonts = self::fonts( $spec, $content );

		$canvas->rect( $theme['canvas'], 0, 0, Canvas::WIDTH, Canvas::HEIGHT );
		$canvas->rect( $theme['accent'], 0, 0, Canvas::WIDTH, 8 );

		self::identity( $canvas, $spec, $content, $fonts['text'], $theme['ink'], 80, 70, 46, 24 );

		list( $size, $lines ) = self::fit( $canvas, $fonts['title'], $content['title'], 1040, 300, 76, 1.22 );
		$canvas->block( $fonts['title'], $size, $lines, $theme['ink'], 80, 160, 330, 1.22 );

		$canvas->rect( $theme['line'], 80, 528, Canvas::WIDTH - 160, 1 );
		self::footer( $canvas, $spec, $content, $fonts['text'], $theme['muted'], $theme['muted'], 80, 1120, 572, 21 );
	}

	/**
	 * The bottom row: the domain on the left, the date on the right.
	 *
	 * @param Canvas $canvas     Canvas.
	 * @param array  $spec       Normalized spec.
	 * @param array  $content    Content.
	 * @param string $font       Text font file.
	 * @param string $left_ink   `#rrggbb`.
	 * @param string $right_ink  `#rrggbb`.
	 * @param float  $left       Left edge.
	 * @param float  $right      Right edge.
	 * @param float  $baseline   Baseline.
	 * @param float  $size       Size.
	 * @param bool   $with_date  Whether the date is drawn at all in this layout.
	 *
	 * @return void
	 */
	private static function footer( Canvas $canvas, array $spec, array $content, $font, $left_ink, $right_ink, $left, $right, $baseline, $size, $with_date = true ) {
		if ( $spec['show_domain'] && '' !== (string) $content['domain'] ) {
			$canvas->text( $font, $size, $left_ink, $left, $baseline, $content['domain'] );
		}

		if ( $with_date && $spec['show_date'] && '' !== (string) $content['date'] ) {
			$canvas->text_right( $font, $size, $right_ink, $right, $baseline, $content['date'] );
		}
	}
}
