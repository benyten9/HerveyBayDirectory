<?php
/**
 * Generated social image for posts that have none.
 *
 * @package SEOPressPro\Actions\Front
 */

namespace SEOPressPro\Actions\Front;

defined( 'ABSPATH' ) || exit;

use SEOPress\Core\Hooks\ExecuteHooks;
use SEOPressPro\Helpers\OgImage\Canvas;
use SEOPressPro\Helpers\OgImage\Generator;

/**
 * Adds the generated card as the last link of the og:image and twitter:image
 * chains of the free plugin, serves it, and removes it with its post.
 *
 * @since 10.5.0
 */
class OgImage implements ExecuteHooks {

	/**
	 * Hook into WordPress.
	 *
	 * @return void
	 */
	public function hooks() {
		// Priority 1, so a site's own filter on these tags still has the last word.
		add_filter( 'seopress_social_og_thumb', array( $this, 'og_image' ), 1 );
		add_filter( 'seopress_social_twitter_card_thumb', array( $this, 'twitter_image' ), 1 );

		// After the main query, so the card is drawn in the same state as the
		// page that printed its URL. Priority 1, before the redirects and the
		// canonical redirect, which have nothing to do with an image.
		add_action( 'template_redirect', array( $this, 'serve' ), 1 );

		add_action( 'deleted_post', array( $this, 'delete_files' ) );
		add_action( 'transition_post_status', array( $this, 'unpublished' ), 10, 3 );
		add_action( 'update_option_seopress_social_option_name', array( Generator::class, 'settings_updated' ), 10, 2 );
		add_filter( 'seopress_sanitize_options_fields', array( Generator::class, 'sanitize_options' ) );
	}

	/**
	 * The og:image tags of the generated card, when the page gets one.
	 *
	 * @param string $tags og:image tags built by the free plugin.
	 *
	 * @return string
	 */
	public function og_image( $tags ) {
		$post  = $this->current_post( 'facebook' );
		$image = null !== $post ? Generator::image_for_post( $post ) : null;

		if ( null === $image ) {
			return $tags;
		}

		$url    = $image['url'];
		$output = '<meta property="og:image" content="' . esc_url( $url ) . '">' . "\n";

		if ( is_ssl() ) {
			$output .= '<meta property="og:image:secure_url" content="' . esc_url( $url ) . '">' . "\n";
		}

		// A card over a photograph is a JPEG, the others are PNGs.
		$output .= '<meta property="og:image:type" content="' . esc_attr( $image['type'] ) . '">' . "\n";
		$output .= '<meta property="og:image:width" content="1200">' . "\n";
		$output .= '<meta property="og:image:height" content="630">' . "\n";
		$output .= '<meta property="og:image:alt" content="' . esc_attr( wp_strip_all_tags( get_the_title( $post ) ) ) . '">' . "\n";

		return $output;
	}

	/**
	 * The twitter:image tag of the generated card, when the page gets one.
	 *
	 * @param string $tag twitter:image tag built by the free plugin.
	 *
	 * @return string
	 */
	public function twitter_image( $tag ) {
		$post = $this->current_post( 'twitter' );
		$url  = null !== $post ? Generator::url_for_post( $post ) : '';

		if ( '' === $url ) {
			return $tag;
		}

		return '<meta name="twitter:image" content="' . esc_url( $url ) . '">';
	}

	/**
	 * Draw and send a card requested through its endpoint URL.
	 *
	 * @return void
	 */
	public function serve() {
		if ( ! isset( $_GET[ Generator::QUERY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public image URL, read only.
			return;
		}

		$path = $this->requested_image();

		if ( '' === $path ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}

		status_header( 200 );
		header( 'Content-Type: ' . Canvas::mime( strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ) ) );
		header( 'Content-Length: ' . filesize( $path ) );
		// The URL carries the version, so what it serves never changes.
		header( 'Cache-Control: public, max-age=31536000, immutable' );
		header( 'X-Robots-Tag: noindex' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams our own image.
		exit;
	}

	/**
	 * Path of the card the current request asks for, drawn if needed.
	 *
	 * The request must be the URL of the post itself: the card is then
	 * hashed after the same main query as on the post's page.
	 *
	 * @return string File path, or '' when there is no such image.
	 */
	public function requested_image() {
		$post_id = isset( $_GET[ Generator::QUERY_ARG ] ) ? absint( wp_unslash( $_GET[ Generator::QUERY_ARG ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public image URL, read only.
		$version = isset( $_GET['v'] ) ? sanitize_text_field( wp_unslash( $_GET['v'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public image URL, read only.
		$post    = is_singular() ? get_queried_object() : null;

		if ( ! $post instanceof \WP_Post || $post->ID !== $post_id ) {
			return '';
		}

		return Generator::image_path( $post, $version );
	}

	/**
	 * Remove the cards of a deleted post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	public function delete_files( $post_id ) {
		// Uploading an older version over this one deletes the uploaded archive,
		// an attachment, while this code is loaded and its files are already gone.
		if ( ! class_exists( Generator::class ) ) {
			return;
		}

		Generator::delete_files( $post_id );
	}

	/**
	 * Remove the cards of a post leaving the published state, so its title
	 * is not left readable in the uploads folder.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Previous status.
	 * @param \WP_Post $post       Post.
	 *
	 * @return void
	 */
	public function unpublished( $new_status, $old_status, $post ) {
		if ( 'publish' === $old_status && 'publish' !== $new_status && $post instanceof \WP_Post ) {
			Generator::delete_files( $post->ID );
		}
	}

	/**
	 * The singular post being displayed, when it has no image of its own.
	 *
	 * @param string $platform `facebook` or `twitter`.
	 *
	 * @return \WP_Post|null
	 */
	private function current_post( $platform ) {
		if ( ! is_singular() || ( function_exists( 'is_shop' ) && is_shop() ) ) {
			return null;
		}

		$post = get_queried_object();

		if ( ! $post instanceof \WP_Post || Generator::post_has_own_image( $post, $platform ) ) {
			return null;
		}

		return $post;
	}
}
