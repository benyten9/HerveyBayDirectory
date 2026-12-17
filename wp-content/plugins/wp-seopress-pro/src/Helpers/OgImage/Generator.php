<?php
/**
 * Generated social images: settings, eligibility, storage.
 *
 * @package SEOPressPro\Helpers\OgImage
 */

namespace SEOPressPro\Helpers\OgImage;

defined( 'ABSPATH' ) || exit;

/**
 * Decides when a post gets a generated social image and where it lives.
 *
 * The image is a pure function of what it shows (title, site name, date,
 * domain), the colours and the fonts. Hashing those inputs gives a version:
 * it is computed again on every request, so a post never needs a meta write,
 * a bulk edit stays as cheap as before, and a changed title yields a new file
 * name that no crawler has cached. The file is drawn the first time its URL is
 * requested, and only when the version in the URL is the current one, so a
 * flood of made-up versions never reaches GD.
 *
 * Files live in `uploads/seopress/og/`, outside the media library: no
 * attachment posts, nothing for users to edit or delete by mistake, and the
 * whole folder can be removed to start over.
 *
 * Any failure (GD or FreeType missing, unwritable uploads, unreadable font, a
 * title the font cannot draw) leaves the page exactly as it was without the
 * feature.
 *
 * @since 10.5.0
 */
class Generator {

	/**
	 * Bump to redraw every card after a change to the drawing code.
	 */
	const RENDERER_VERSION = '1';

	/**
	 * Query argument of the URL that draws and serves a card.
	 */
	const QUERY_ARG = 'seopress_og_image';

	/**
	 * Option keys, in `seopress_social_option_name`.
	 */
	const OPTION_ENABLE     = 'seopress_og_images_enable';
	const OPTION_POST_TYPES = 'seopress_og_images_post_types';
	const OPTION_SPEC       = 'seopress_og_images_spec';

	/**
	 * Transient prefix, followed by the post ID, holding the version of a card
	 * that could not be drawn.
	 */
	const FAILED_TRANSIENT = 'seopress_og_image_failed_';

	/**
	 * How long a card that could not be drawn is left alone before a new try.
	 */
	const FAILED_RETRY_DELAY = DAY_IN_SECONDS;

	/**
	 * The settings of the feature. A change to any of them empties the folder.
	 *
	 * @return string[]
	 */
	public static function settings() {
		return array( self::OPTION_ENABLE, self::OPTION_POST_TYPES, self::OPTION_SPEC );
	}

	/**
	 * Whether the feature is turned on.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		if ( function_exists( 'seopress_get_toggle_option' ) && '1' !== seopress_get_toggle_option( 'social' ) ) {
			return false;
		}

		return '1' === (string) self::option( self::OPTION_ENABLE );
	}

	/**
	 * Post types that get a generated image.
	 *
	 * Posts and pages until the setting is saved. Products are left out by
	 * default: a product without an image is rare, and its name on a card says
	 * less than a photo.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$saved = self::option( self::OPTION_POST_TYPES );

		if ( ! is_array( $saved ) ) {
			return array( 'post', 'page' );
		}

		$post_types = array();
		foreach ( $saved as $post_type => $settings ) {
			if ( is_array( $settings ) && isset( $settings['include'] ) && '1' === (string) $settings['include'] && 'attachment' !== $post_type ) {
				$post_types[] = (string) $post_type;
			}
		}

		return $post_types;
	}

	/**
	 * Font files of the family the card is drawn with.
	 *
	 * @return array{title: string, text: string}
	 */
	public static function fonts() {
		return Fonts::family( self::spec()['title_font'] );
	}

	/**
	 * The card as the site has set it up.
	 *
	 * @return array Normalized spec, see Spec::normalize().
	 */
	public static function spec() {
		$spec = Spec::normalize( self::option( self::OPTION_SPEC ) );

		/**
		 * Filter the description of the generated social image.
		 *
		 * @since 10.5.0
		 *
		 * @param array $spec Normalized spec.
		 */
		return Spec::normalize( apply_filters( 'seopress_og_image_spec', $spec ) );
	}

	/**
	 * Whether this server can draw the card with the current fonts.
	 *
	 * @return bool
	 */
	public static function is_supported() {
		if ( ! Canvas::is_supported() ) {
			return false;
		}

		foreach ( self::fonts() as $font ) {
			if ( ! FontCoverage::is_readable_font( $font ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a post may get a generated image at all.
	 *
	 * The static front page never does: it is the page a site shares most,
	 * its fallback image is usually the brand image picked on purpose, and a
	 * card reading "Home" would replace it.
	 *
	 * @param \WP_Post|mixed $post Post.
	 *
	 * @return bool
	 */
	public static function post_is_eligible( $post ) {
		$eligible = $post instanceof \WP_Post
			&& 'publish' === $post->post_status
			&& '' === (string) $post->post_password
			&& in_array( $post->post_type, self::post_types(), true )
			&& ! ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $post->ID );

		/**
		 * Filter whether a post gets a generated social image when it has none.
		 *
		 * @since 10.5.0
		 *
		 * @param bool     $eligible Whether the post qualifies.
		 * @param \WP_Post $post     The post.
		 */
		return $post instanceof \WP_Post && (bool) apply_filters( 'seopress_og_image_post_is_eligible', $eligible, $post );
	}

	/**
	 * Whether the post already shares an image someone chose.
	 *
	 * A social image set in the SEO metabox, a featured image, or the default
	 * image forced on every page in SEO > Social Networks all come first. The
	 * site-wide default image and the site icon do not: they are what the page
	 * falls back to when nothing was chosen for it, and the generated card
	 * replaces them.
	 *
	 * @param \WP_Post $post     Post.
	 * @param string   $platform `facebook` or `twitter`.
	 *
	 * @return bool
	 */
	public static function post_has_own_image( $post, $platform = 'facebook' ) {
		if ( '' !== (string) get_post_meta( $post->ID, '_seopress_social_fb_img', true ) ) {
			return true;
		}

		if ( 'twitter' === $platform && '' !== (string) get_post_meta( $post->ID, '_seopress_social_twitter_img', true ) ) {
			return true;
		}

		if ( has_post_thumbnail( $post ) && ! self::replaces_featured( $post ) ) {
			return true;
		}

		if ( function_exists( 'seopress_get_service' ) ) {
			$social = seopress_get_service( 'SocialOption' );
			if ( $social && '1' === $social->getSocialFacebookImgDefault() && ! empty( $social->getSocialFacebookImg() ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether this post's featured image gives way to a generated card.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return bool
	 */
	private static function replaces_featured( $post ) {
		$meta   = wp_get_attachment_metadata( (int) get_post_thumbnail_id( $post ) );
		$width  = isset( $meta['width'] ) ? (int) $meta['width'] : 0;
		$height = isset( $meta['height'] ) ? (int) $meta['height'] : 0;

		return Spec::replaces_featured( self::spec(), $width, $height );
	}

	/**
	 * The strings drawn on a post's card, each checked against its font.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return array{title: string, kicker: string, footer_left: string, footer_right: string}|null Null when the title cannot be drawn.
	 */
	public static function card( $post ) {
		if ( Content::is_disabled( $post ) ) {
			return null;
		}

		$resolved = Content::for_post( $post, self::spec() );
		$card     = $resolved['content'];

		/**
		 * Filter the text drawn on a generated social image.
		 *
		 * @since 10.5.0
		 *
		 * @param array    $card Strings and files: `title`, `site`, `date`, `domain`, `photo`, `logo`.
		 * @param \WP_Post $post The post.
		 */
		$filtered = apply_filters( 'seopress_og_image_card', $card, $post );
		$card     = is_array( $filtered ) ? array_merge( $card, $filtered ) : $card;

		return '' === (string) $card['title'] ? null : $card;
	}

	/**
	 * Text in capitals, as the card draws it.
	 *
	 * WordPress 6.5 ships a replacement for `mb_substr()` and `mb_strlen()`,
	 * but not for `mb_strtoupper()` (nor for `mb_ord()`, added in 7.1), and
	 * mbstring is missing from a share of shared hosts. The card text is
	 * built from the og:image filter, during `wp_head`, so calling a function
	 * that is not there would take down the post's own page. Where mbstring
	 * is missing the title is drawn as it was written: `strtoupper()` would
	 * leave every accented letter in lower case in the middle of a line of
	 * capitals.
	 *
	 * @param mixed     $text      Text.
	 * @param bool|null $multibyte Whether mb_strtoupper() can be called. Null asks PHP.
	 *
	 * @return string
	 */
	public static function to_upper( $text, $multibyte = null ) {
		$multibyte = null === $multibyte ? function_exists( 'mb_strtoupper' ) : (bool) $multibyte;

		return $multibyte ? mb_strtoupper( (string) $text, 'UTF-8' ) : (string) $text;
	}

	/**
	 * Version of a card: changes whenever anything drawn on it changes.
	 *
	 * @param array $card Card strings, from card().
	 *
	 * @return string 12 hexadecimal characters.
	 */
	public static function version( array $card ) {
		$fonts = array();
		foreach ( self::fonts() as $key => $path ) {
			$fonts[ $key ] = basename( $path ) . ':' . ( is_file( $path ) ? filesize( $path ) : 0 );
		}

		return substr( md5( (string) wp_json_encode( array( self::RENDERER_VERSION, $card, self::spec(), $fonts ) ) ), 0, 12 );
	}

	/**
	 * Folder holding the generated images.
	 *
	 * @return array{path: string, url: string}|null
	 */
	public static function directory() {
		$uploads = wp_upload_dir( null, false );

		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return null;
		}

		return array(
			'path' => trailingslashit( $uploads['basedir'] ) . 'seopress/og',
			'url'  => trailingslashit( $uploads['baseurl'] ) . 'seopress/og',
		);
	}

	/**
	 * File name of a card.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $version Card version.
	 *
	 * @return string
	 */
	public static function file_name( $post_id, $version, $format = 'png' ) {
		return absint( $post_id ) . '-' . $version . '.' . ( 'jpg' === $format ? 'jpg' : 'png' );
	}

	/**
	 * Format a card is saved in.
	 *
	 * A card holding a photograph is a JPEG, unless GD was built without
	 * JPEG support: Canvas::encode() then writes a PNG, and the file name
	 * and the announced type have to say so.
	 *
	 * @param array     $card Card, from card().
	 * @param bool|null $jpeg Whether GD can write a JPEG. Null asks PHP.
	 *
	 * @return string `png` or `jpg`.
	 */
	public static function format( array $card, $jpeg = null ) {
		$jpeg = null === $jpeg ? function_exists( 'imagejpeg' ) : (bool) $jpeg;

		return $jpeg && isset( $card['_format'] ) && 'jpg' === $card['_format'] ? 'jpg' : 'png';
	}

	/**
	 * URL of the generated image for a post, or '' when it gets none.
	 *
	 * Once drawn, the image is a plain file in the uploads folder. Before
	 * that, the URL points to the endpoint drawing it on first request. The
	 * endpoint is the post's own URL, so the card is drawn after the same main
	 * query as the page that printed the tag: anything set from the queried
	 * post (a language read from the content, for one) is the same on both,
	 * and so is the version. After a failed drawing, the page keeps its
	 * fallback image until the next try.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return string
	 */
	public static function url_for_post( $post ) {
		$image = self::image_for_post( $post );

		return null === $image ? '' : $image['url'];
	}

	/**
	 * URL and media type of the generated image for a post, or null when it
	 * gets none. See url_for_post() for which URL is given.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return array{url: string, type: string}|null
	 */
	public static function image_for_post( $post ) {
		if ( ! self::is_enabled() || ! self::post_is_eligible( $post ) || ! self::is_supported() ) {
			return null;
		}

		$card = self::card( $post );

		if ( null === $card ) {
			return null;
		}

		$directory = self::directory();

		if ( null === $directory ) {
			return null;
		}

		$version = self::version( $card );
		$format  = self::format( $card );
		$name    = self::file_name( $post->ID, $version, $format );
		$type    = Canvas::mime( $format );

		if ( is_file( $directory['path'] . '/' . $name ) ) {
			return array(
				'url'  => $directory['url'] . '/' . $name,
				'type' => $type,
			);
		}

		// The endpoint creates the folder: what has to be writable is the
		// folder itself once it exists, the uploads folder before that.
		$writable_dir = is_dir( $directory['path'] ) ? $directory['path'] : dirname( $directory['path'] );
		if ( ! is_dir( $writable_dir ) ) {
			$writable_dir = dirname( $writable_dir );
		}

		if ( ! wp_is_writable( $writable_dir ) || self::drawing_failed( $post->ID, $version ) ) {
			return null;
		}

		$permalink = get_permalink( $post );

		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return null;
		}

		return array(
			'url'  => add_query_arg(
				array(
					self::QUERY_ARG => $post->ID,
					'v'             => $version,
				),
				$permalink
			),
			'type' => $type,
		);
	}

	/**
	 * Whether this version of a post's card recently failed to draw.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $version Card version.
	 *
	 * @return bool
	 */
	public static function drawing_failed( $post_id, $version ) {
		return get_transient( self::FAILED_TRANSIENT . absint( $post_id ) ) === $version;
	}

	/**
	 * Path of the current image of a post, drawn now when missing.
	 *
	 * Draws only when `$version` is the post's current version: anything
	 * else returns '' before GD is touched, so requests with made-up versions
	 * cost no rendering. The PNG is written to a temporary file and renamed,
	 * so two first requests at once never serve a half-written file.
	 *
	 * A post with an image of its own is never drawn, whatever URL is asked.
	 * A drawing that fails is remembered for this version, so the next
	 * requests answer 404 without drawing again, and the page goes back to
	 * its fallback image meanwhile.
	 *
	 * @param \WP_Post|mixed $post    Post.
	 * @param string         $version Requested version.
	 *
	 * @return string File path, or '' when there is no such image.
	 */
	public static function image_path( $post, $version ) {
		if ( ! is_string( $version ) || ! preg_match( '/^[a-f0-9]{12}$/', $version ) ) {
			return '';
		}

		if ( ! self::is_enabled() || ! self::post_is_eligible( $post ) || ! self::is_supported() || self::post_has_own_image( $post ) ) {
			return '';
		}

		$card = self::card( $post );

		if ( null === $card || ! hash_equals( self::version( $card ), $version ) ) {
			return '';
		}

		$directory = self::directory();

		if ( null === $directory ) {
			return '';
		}

		$path = $directory['path'] . '/' . self::file_name( $post->ID, $version, self::format( $card ) );

		if ( is_file( $path ) ) {
			return $path;
		}

		if ( self::drawing_failed( $post->ID, $version ) || ! wp_mkdir_p( $directory['path'] ) || ! wp_is_writable( $directory['path'] ) ) {
			return '';
		}

		$temporary = $path . '.' . wp_generate_password( 8, false, false ) . '.tmp';

		try {
			$canvas = Compositions::draw( self::spec(), $card );
			$bytes  = $canvas->encode( self::format( $card ) );
			$canvas->destroy();

			// Written whole or not at all: a half-written file would be
			// served for a year behind an immutable cache header.
			$drawn = null !== $bytes && false !== file_put_contents( $temporary, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Binary write of our own file, before an atomic rename.
		} catch ( \Throwable $e ) {
			$drawn = false;
		}

		if ( ! $drawn || ! rename( $temporary, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic rename of our own file within one folder.
			if ( is_file( $temporary ) ) {
				wp_delete_file( $temporary );
			}

			// A request drawing the same card at the same time may have
			// written it already: only a card that is still missing failed.
			if ( is_file( $path ) ) {
				return $path;
			}

			set_transient( self::FAILED_TRANSIENT . absint( $post->ID ), $version, self::FAILED_RETRY_DELAY );

			return '';
		}

		self::delete_files( $post->ID, basename( $path ) );

		return $path;
	}

	/**
	 * Delete the generated images of a post, and the temporary files a
	 * drawing cut short left behind.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $keep    File name to keep.
	 *
	 * @return void
	 */
	public static function delete_files( $post_id, $keep = '' ) {
		if ( '' === $keep ) {
			delete_transient( self::FAILED_TRANSIENT . absint( $post_id ) );
		}

		$directory = self::directory();

		if ( null === $directory || ! is_dir( $directory['path'] ) ) {
			return;
		}

		$files = glob( $directory['path'] . '/' . absint( $post_id ) . '-*' );

		foreach ( (array) $files as $file ) {
			if ( basename( $file ) !== $keep && self::is_own_file( basename( $file ) ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Delete every generated image.
	 *
	 * Runs when a setting of the feature changes: turning it off, or taking a
	 * post type out, leaves cards nothing points to any more, and a new accent
	 * colour gives every card a new version.
	 *
	 * @return void
	 */
	public static function delete_all_files() {
		$directory = self::directory();

		if ( null === $directory || ! is_dir( $directory['path'] ) ) {
			return;
		}

		foreach ( (array) glob( $directory['path'] . '/*' ) as $file ) {
			if ( self::is_own_file( basename( $file ) ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Empty the folder when a setting of the feature changed.
	 *
	 * @param mixed $old_options Social options before the update.
	 * @param mixed $new_options Social options after the update.
	 *
	 * @return void
	 */
	public static function settings_updated( $old_options, $new_options ) {
		$old_options = is_array( $old_options ) ? $old_options : array();
		$new_options = is_array( $new_options ) ? $new_options : array();

		foreach ( self::settings() as $key ) {
			$before = isset( $old_options[ $key ] ) ? $old_options[ $key ] : null;
			$after  = isset( $new_options[ $key ] ) ? $new_options[ $key ] : null;

			if ( $before != $after ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- '' and null, or the same list saved in another order, are no change.
				self::delete_all_files();

				return;
			}
		}
	}

	/**
	 * The settings of the feature as they may be saved.
	 *
	 * The filter runs on every save of the SEOPress option groups, whatever
	 * the value: anything that is not an array holds none of these keys and
	 * goes through as it came.
	 *
	 * @param mixed $input Options about to be saved.
	 *
	 * @return mixed
	 */
	public static function sanitize_options( $input ) {
		if ( ! is_array( $input ) ) {
			return $input;
		}

		if ( array_key_exists( self::OPTION_ENABLE, $input ) ) {
			$input[ self::OPTION_ENABLE ] = '1' === (string) $input[ self::OPTION_ENABLE ] ? '1' : '';
		}

		if ( array_key_exists( self::OPTION_SPEC, $input ) ) {
			$input[ self::OPTION_SPEC ] = Spec::normalize( $input[ self::OPTION_SPEC ] );
		}

		if ( array_key_exists( self::OPTION_POST_TYPES, $input ) ) {
			$post_types = array();

			foreach ( is_array( $input[ self::OPTION_POST_TYPES ] ) ? $input[ self::OPTION_POST_TYPES ] : array() as $post_type => $settings ) {
				$post_type = sanitize_key( (string) $post_type );

				if ( '' !== $post_type && is_array( $settings ) && isset( $settings['include'] ) && '1' === (string) $settings['include'] ) {
					$post_types[ $post_type ] = array( 'include' => '1' );
				}
			}

			$input[ self::OPTION_POST_TYPES ] = $post_types;
		}

		return $input;
	}

	/**
	 * Whether a file name is one of our cards or one of their temporary files.
	 *
	 * @param string $name File name.
	 *
	 * @return bool
	 */
	private static function is_own_file( $name ) {
		return (bool) preg_match( '/^\d+-[a-f0-9]{12}\.(png|jpg)(\.[A-Za-z0-9]{8}\.tmp)?$/', $name );
	}

	/**
	 * Read a key of the PRO options.
	 *
	 * @param string $key Option key.
	 *
	 * @return mixed
	 */
	private static function option( $key ) {
		// These live with the other settings that decide which image a
		// shared link carries, on SEO > Social Networks.
		$options = get_option( 'seopress_social_option_name' );

		return is_array( $options ) && isset( $options[ $key ] ) ? $options[ $key ] : null;
	}

	/**
	 * Text without markup or entities, on one line.
	 *
	 * @param mixed $text Text.
	 *
	 * @return string
	 */
	private static function plain( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

}
