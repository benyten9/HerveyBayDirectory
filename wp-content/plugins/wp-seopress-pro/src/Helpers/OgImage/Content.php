<?php
/**
 * What a generated social image shows, and what could not be shown.
 *
 * @package SEOPressPro\Helpers\OgImage
 */

namespace SEOPressPro\Helpers\OgImage;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the text and the files a card is drawn from.
 *
 * Every lookup that can fail answers with a warning rather than an empty
 * card: a logo saved as SVG, a photograph in a format this GD was not built
 * with, a title in a script the chosen font has no glyphs for. The builder
 * shows those warnings next to the preview, so the fallback is seen before
 * it is discovered on a shared link.
 *
 * @since 10.5.0
 */
class Content {

	/**
	 * Widest side we are willing to decode from the media library.
	 *
	 * The card is 1200 pixels wide and drawn at twice that. Decoding a
	 * 6000 pixel original to fill it would cost about 140 MB where the
	 * registered size costs 8.
	 */
	const MAX_SOURCE_WIDTH = 2400;

	/**
	 * Post meta holding the image a card shows, as an attachment ID.
	 *
	 * Set by hand on a post, it is the one unambiguous statement that an
	 * image is meant for sharing. A featured image is not: it is chosen for
	 * the theme's grid or the top of the article, and putting it in a card
	 * does not make it a social image. Everything else is a guess the
	 * settings let the site make on purpose.
	 */
	const META_PHOTO = '_seopress_og_image_photo';

	/**
	 * Post meta turning the card off for one post: `1`.
	 */
	const META_DISABLED = '_seopress_og_image_disabled';

	/**
	 * Content for a post.
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $spec Normalized spec.
	 *
	 * @return array{content: array, warnings: array}
	 */
	public static function for_post( $post, array $spec ) {
		$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$warnings = array();

		$content = array(
			'title'  => self::plain( get_the_title( $post ) ),
			'site'   => self::plain( get_bloginfo( 'name' ) ),
			'date'   => self::plain( get_the_date( '', $post ) ),
			'domain' => preg_replace( '/^www\./i', '', $host ),
			'photo'  => '',
			'logo'   => '',
		);

		$photo_id = self::photo_id( $post, $spec );

		if ( $photo_id > 0 ) {
			list( $content['photo'], $photo_warning ) = self::photo( $photo_id );

			if ( $photo_warning ) {
				$warnings[] = $photo_warning;
			}
		}

		if ( $spec['show_logo'] ) {
			list( $content['logo'], $logo_warning ) = self::logo();

			if ( $logo_warning ) {
				$warnings[] = $logo_warning;
			}
		}

		return self::prepare( $content, $spec, $warnings );
	}

	/**
	 * Content for the builder's preview.
	 *
	 * The site's own identity, so the preview shows the logo, the name and
	 * the domain that will really be drawn, with a sample title instead of
	 * whatever post happens to come first: a card is a template, and the
	 * title it is judged on should be a typical one, not a stray draft.
	 *
	 * @param array $spec Normalized spec.
	 *
	 * @return array{content: array, warnings: array}
	 */
	public static function sample( array $spec ) {
		$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$warnings = array();

		$content = array(
			'title'  => __( 'Five simple ways to make your pages load faster', 'wp-seopress-pro' ),
			'site'   => self::plain( get_bloginfo( 'name' ) ),
			'date'   => date_i18n( (string) get_option( 'date_format' ) ),
			'domain' => preg_replace( '/^www\./i', '', $host ),
			'photo'  => '',
			'logo'   => '',
		);

		if ( Spec::uses_photo( $spec ) ) {
			$photo_id = self::sample_photo_id();

			if ( $photo_id > 0 ) {
				list( $content['photo'], $photo_warning ) = self::photo( $photo_id );

				if ( $photo_warning ) {
					$warnings[] = $photo_warning;
				}
			}
		}

		if ( $spec['show_logo'] ) {
			list( $content['logo'], $logo_warning ) = self::logo();

			if ( $logo_warning ) {
				$warnings[] = $logo_warning;
			}
		}

		return self::prepare( $content, $spec, $warnings );
	}

	/**
	 * An image of the site to stand in for a featured image in the preview.
	 *
	 * The newest featured image, so the preview shows the kind of photograph
	 * the site really publishes. Any image in the library when no post has
	 * a featured image yet.
	 *
	 * @return int Attachment ID, 0 when the library holds no image.
	 */
	private static function sample_photo_id() {
		$posts = get_posts(
			array(
				'numberposts'      => 1,
				'post_status'      => 'publish',
				'meta_key'         => '_thumbnail_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One row, in the admin, behind a capability check.
				'suppress_filters' => false,
			)
		);

		if ( ! empty( $posts[0] ) ) {
			return (int) get_post_thumbnail_id( $posts[0] );
		}

		$images = get_posts(
			array(
				'numberposts'    => 1,
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
			)
		);

		return empty( $images[0] ) ? 0 : (int) $images[0]->ID;
	}

	/**
	 * The first bundled font that can draw a title, chosen font first.
	 *
	 * Each family covers a different part of Unicode: the condensed face
	 * reaches Vietnamese, the monospace one reaches Greek and Cyrillic, the
	 * neutral one reaches Cyrillic. Trying them all turns "no image at all"
	 * into "an image in another face" for a good share of Europe.
	 *
	 * @param array  $spec  Normalized spec.
	 * @param string $title Title.
	 *
	 * @return array{font: string, text: string}|null
	 */
	private static function first_font_that_draws( array $spec, $title ) {
		$families = array( $spec['title_font'] );

		foreach ( array_keys( Fonts::families() ) as $family ) {
			if ( ! in_array( $family, $families, true ) ) {
				$families[] = $family;
			}
		}

		foreach ( $families as $family ) {
			foreach ( Fonts::family( $family ) as $font ) {
				$drawn = FontCoverage::prepare( $font, $title );

				if ( null !== $drawn && '' !== $drawn ) {
					return array(
						'font' => $font,
						'text' => $drawn,
					);
				}
			}
		}

		return null;
	}

	/**
	 * The attachment a post's card shows, 0 for none.
	 *
	 * An image set on the post wins, always. The featured image is only
	 * taken when the settings say so, and `when_cropped` takes it only when
	 * its shape means the networks would crop it anyway.
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $spec Normalized spec.
	 *
	 * @return int
	 */
	public static function photo_id( $post, array $spec ) {
		if ( ! Spec::uses_photo( $spec ) ) {
			return 0;
		}

		$chosen = (int) get_post_meta( $post->ID, self::META_PHOTO, true );

		if ( $chosen > 0 && 'attachment' === get_post_type( $chosen ) ) {
			return $chosen;
		}

		// Whether the card replaces the featured image is settled before we
		// get here, by `Spec::replaces_featured()`. Once a card is being
		// drawn and the layout holds a photograph, the featured image is the
		// photograph: there is nothing else it could be.
		return has_post_thumbnail( $post ) ? (int) get_post_thumbnail_id( $post ) : 0;
	}

	/**
	 * Whether the card is turned off on this post.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return bool
	 */
	public static function is_disabled( $post ) {
		return '1' === (string) get_post_meta( $post->ID, self::META_DISABLED, true );
	}

	/**
	 * Apply the spec to the strings and check them against the fonts.
	 *
	 * @param array $content  Content.
	 * @param array $spec     Normalized spec.
	 * @param array $warnings Warnings so far.
	 *
	 * @return array{content: array, warnings: array}
	 */
	private static function prepare( array $content, array $spec, array $warnings ) {
		$fonts = Fonts::family( $spec['title_font'] );

		if ( $spec['uppercase'] ) {
			$content['title'] = Generator::to_upper( $content['title'] );
		}

		$content['title'] = CardLayout::truncate( $content['title'] );

		$title = FontCoverage::prepare( $fonts['title'], $content['title'] );

		if ( null === $title || '' === $title ) {
			$drawable = self::first_font_that_draws( $spec, $content['title'] );

			if ( null === $drawable ) {
				$warnings[]       = self::warning(
					'title_not_drawable',
					__( 'None of the bundled fonts can draw this title, so no image is generated for it. Scripts such as Arabic, Hebrew, Chinese, Japanese, Korean and Thai are not covered.', 'wp-seopress-pro' )
				);
				$content['title'] = '';

				return array(
					'content'  => $content,
					'warnings' => $warnings,
				);
			}

			$warnings[]             = self::warning(
				'title_font_fallback',
				__( 'The title uses characters the font you chose cannot draw, so it is drawn with another bundled font.', 'wp-seopress-pro' )
			);
			$content['title']       = $drawable['text'];
			$content['_title_font'] = $drawable['font'];
			$fonts['text']          = FontCoverage::is_readable_font( $fonts['text'] ) ? $fonts['text'] : $drawable['font'];
		} else {
			$content['title'] = $title;
		}

		foreach ( array( 'site', 'date', 'domain' ) as $key ) {
			$text             = FontCoverage::prepare( $fonts['text'], $content[ $key ] );
			$content[ $key ] = null === $text ? '' : $text;
		}

		$content['_format']    = '' !== (string) $content['photo'] ? 'jpg' : 'png';
		$content['_signature'] = self::signature( $content );

		return array(
			'content'  => $content,
			'warnings' => $warnings,
		);
	}

	/**
	 * What the files drawn on the card are, as a string the version hashes.
	 *
	 * A photograph replaced at the same path, or a logo swapped in the
	 * customizer, has to redraw the card. Only the paths would not say so.
	 *
	 * @param array $content Content.
	 *
	 * @return string
	 */
	private static function signature( array $content ) {
		$parts = array();

		foreach ( array( 'photo', 'logo' ) as $key ) {
			$path = isset( $content[ $key ] ) ? (string) $content[ $key ] : '';

			if ( '' === $path || ! is_file( $path ) ) {
				$parts[] = $key . ':';
				continue;
			}

			$parts[] = $key . ':' . basename( $path ) . ':' . (int) filemtime( $path ) . ':' . (int) filesize( $path );
		}

		return implode( '|', $parts );
	}

	/**
	 * The file of a featured image, at a size worth decoding.
	 *
	 * @param int $attachment_id Attachment.
	 *
	 * @return array{0: string, 1: array|null} Path and a warning.
	 */
	public static function photo( $attachment_id ) {
		$original = get_attached_file( $attachment_id );

		if ( ! $original || ! is_readable( $original ) ) {
			return array( '', self::warning( 'photo_missing', __( 'The featured image file is missing from the uploads folder, so the card is drawn without it.', 'wp-seopress-pro' ) ) );
		}

		$path = self::sized_file( $attachment_id, $original );

		if ( ! Canvas::can_read( $path ) ) {
			$type = strtoupper( (string) pathinfo( $path, PATHINFO_EXTENSION ) );

			return array(
				'',
				self::warning(
					'photo_unreadable',
					sprintf(
						/* translators: %s: image format, for example AVIF. */
						__( 'This server cannot read %s images, so the featured image is left out of the card.', 'wp-seopress-pro' ),
						'' !== $type ? $type : __( 'that format', 'wp-seopress-pro' )
					)
				),
			);
		}

		return array( $path, null );
	}

	/**
	 * The registered size closest to what the card needs.
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $original      Path of the original file.
	 *
	 * @return string
	 */
	private static function sized_file( $attachment_id, $original ) {
		$meta = wp_get_attachment_metadata( $attachment_id );

		if ( empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
			return $original;
		}

		$directory = trailingslashit( dirname( $original ) );
		$best      = '';
		$best_width = 0;

		foreach ( $meta['sizes'] as $size ) {
			if ( empty( $size['file'] ) || empty( $size['width'] ) ) {
				continue;
			}

			$width = (int) $size['width'];

			// Wide enough for the card, and the smallest such size.
			if ( $width < Canvas::WIDTH || $width > self::MAX_SOURCE_WIDTH ) {
				continue;
			}

			if ( 0 === $best_width || $width < $best_width ) {
				$best       = $directory . $size['file'];
				$best_width = $width;
			}
		}

		if ( '' !== $best && is_readable( $best ) ) {
			return $best;
		}

		// No registered size is wide enough: the original is the only option,
		// unless it is so large that decoding it would exhaust the memory
		// limit before anything is drawn.
		$dimensions = @getimagesize( $original ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Handled right below.

		if ( is_array( $dimensions ) && isset( $dimensions[0] ) && $dimensions[0] > 6000 ) {
			return '';
		}

		return $original;
	}

	/**
	 * The site's logo file, with a warning when it cannot be drawn.
	 *
	 * @return array{0: string, 1: array|null} Path and a warning.
	 */
	public static function logo() {
		$candidates = array();

		$custom_logo = (int) get_theme_mod( 'custom_logo' );

		if ( $custom_logo > 0 ) {
			$candidates[] = $custom_logo;
		}

		$site_icon = (int) get_option( 'site_icon' );

		if ( $site_icon > 0 ) {
			$candidates[] = $site_icon;
		}

		$svg_seen = false;

		foreach ( $candidates as $attachment_id ) {
			$file = get_attached_file( $attachment_id );

			if ( ! $file || ! is_readable( $file ) ) {
				continue;
			}

			if ( self::is_vector( $attachment_id, $file ) ) {
				$svg_seen = true;
				continue;
			}

			if ( Canvas::can_read( $file ) ) {
				return array( $file, null );
			}
		}

		if ( $svg_seen ) {
			return array(
				'',
				self::warning(
					'logo_is_svg',
					__( 'Your logo is an SVG file, and SVG cannot be drawn into the card. The site name is drawn instead. Set a PNG or JPEG site icon to show a logo here.', 'wp-seopress-pro' )
				),
			);
		}

		if ( ! empty( $candidates ) ) {
			return array( '', self::warning( 'logo_unreadable', __( 'Your logo file cannot be read on this server, so the site name is drawn instead.', 'wp-seopress-pro' ) ) );
		}

		return array( '', null );
	}

	/**
	 * Whether an attachment is a vector image.
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $file          Path.
	 *
	 * @return bool
	 */
	private static function is_vector( $attachment_id, $file ) {
		$mime = (string) get_post_mime_type( $attachment_id );

		if ( 'image/svg+xml' === $mime || 'image/svg' === $mime ) {
			return true;
		}

		return 'svg' === strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
	}

	/**
	 * The URL of a file inside the uploads folder.
	 *
	 * The builder needs it so the crop control can show the photograph the
	 * card was drawn from, rather than the card itself.
	 *
	 * @param string $path Absolute path.
	 *
	 * @return string Empty when the file is not in the uploads folder.
	 */
	public static function path_to_url( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return '';
		}

		$uploads = wp_get_upload_dir();

		if ( empty( $uploads['basedir'] ) || empty( $uploads['baseurl'] ) ) {
			return '';
		}

		$basedir = wp_normalize_path( trailingslashit( $uploads['basedir'] ) );
		$path    = wp_normalize_path( $path );

		if ( 0 !== strpos( $path, $basedir ) ) {
			return '';
		}

		return trailingslashit( $uploads['baseurl'] ) . substr( $path, strlen( $basedir ) );
	}

	/**
	 * A warning as the builder shows it.
	 *
	 * @param string $code    Stable code.
	 * @param string $message Translated sentence.
	 *
	 * @return array{code: string, message: string}
	 */
	private static function warning( $code, $message ) {
		return array(
			'code'    => $code,
			'message' => $message,
		);
	}

	/**
	 * Text with its entities decoded and its whitespace collapsed.
	 *
	 * @param mixed $text Text.
	 *
	 * @return string
	 */
	private static function plain( $text ) {
		$text = wp_strip_all_tags( (string) $text, true );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
