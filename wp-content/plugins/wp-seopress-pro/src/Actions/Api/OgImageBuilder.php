<?php

namespace SEOPressPro\Actions\Api;

defined( 'ABSPATH' ) or exit( 'Cheatin&#8217; uh?' );

use SEOPress\Core\Hooks\ExecuteHooks;
use SEOPressPro\Helpers\OgImage\Canvas;
use SEOPressPro\Helpers\OgImage\Compositions;
use SEOPressPro\Helpers\OgImage\Content;
use SEOPressPro\Helpers\OgImage\Fonts;
use SEOPressPro\Helpers\OgImage\Generator;
use SEOPressPro\Helpers\OgImage\Spec;

/**
 * REST API behind the social image builder.
 *
 * Routes (namespace `seopress/v1`):
 *  - POST /og-image/preview  Draw a spec and return the image, PNG or JPEG as the front end saves it.
 *
 * The preview is drawn by the same code the front end runs, and returned as
 * a data URI. Drawing the real thing is the point: an approximation in the
 * browser would wrap the title on the browser's text measurements, and
 * FreeType does not measure a string the way a browser does, so a card that
 * fits on three lines in the preview can come out on four when shared.
 *
 * @since 10.5.0
 */
class OgImageBuilder implements ExecuteHooks {

	/**
	 * @return void
	 */
	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	/**
	 * Permission check. Uses the live current-user state on purpose (see
	 * ProSettings::permissionCheck for why it is not cached).
	 *
	 * @return boolean
	 */
	public function permissionCheck() {
		return current_user_can( seopress_capability( 'manage_options', 'pro' ) );
	}

	/**
	 * @return void
	 */
	public function register() {
		register_rest_route(
			'seopress/v1',
			'/og-image/preview',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'permissionCheck' ),
				'args'                => array(
					'spec'    => array(
						'required' => true,
						'type'     => 'object',
					),
					'post_id' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Draw a spec and answer with the image.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( $request ) {
		if ( ! Canvas::is_supported() ) {
			return new \WP_Error(
				'seopress_og_image_unsupported',
				__( 'This server cannot draw social images: the GD extension with FreeType and PNG support is required.', 'wp-seopress-pro' ),
				array( 'status' => 501 )
			);
		}

		$spec    = Spec::normalize( $request->get_param( 'spec' ) );
		$post_id = (int) $request->get_param( 'post_id' );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		$started = microtime( true );

		$resolved = $post instanceof \WP_Post
			? Content::for_post( $post, $spec )
			: Content::sample( $spec );

		$content  = $resolved['content'];
		$warnings = $resolved['warnings'];

		if ( '' === (string) $content['title'] ) {
			return rest_ensure_response(
				array(
					'image'    => '',
					'warnings' => $warnings,
					'spec'     => $spec,
					'ms'       => (int) round( ( microtime( true ) - $started ) * 1000 ),
				)
			);
		}

		// Encoded as the front end saves it, so the weight shown under the
		// preview is the weight of the file that is shared.
		$format = Generator::format( $content );
		$canvas = Compositions::draw( $spec, $content );
		$bytes  = $canvas->encode( $format );
		$canvas->destroy();

		if ( null === $bytes ) {
			return new \WP_Error(
				'seopress_og_image_not_drawn',
				__( 'The image could not be drawn with these settings.', 'wp-seopress-pro' ),
				array( 'status' => 500 )
			);
		}

		return rest_ensure_response(
			array(
				'image'    => 'data:' . Canvas::mime( $format ) . ';base64,' . base64_encode( $bytes ),
				'warnings' => $warnings,
				'spec'     => $spec,
				'bytes'    => strlen( $bytes ),
				'photo'    => Content::path_to_url( isset( $content['photo'] ) ? $content['photo'] : '' ),
				'ms'       => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'fonts'    => Fonts::available(),
			)
		);
	}
}
