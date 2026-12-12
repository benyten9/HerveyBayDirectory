<?php
/**
 * The content of a portal section an add-on draws itself.
 *
 *   GET /doublescale/v1/portal/sections/{slug}
 *
 * The add-on registers the section with a `render` callback
 * ({@see PortalSections}); the portal shows the HTML it returns.
 *
 * @package DoubleScale\Modules\Portal
 */

namespace DoubleScale\Modules\Portal\Rest\Controllers;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abstracts\RestController;
use DoubleScale\Modules\Portal\Services\PortalIdentity;
use DoubleScale\Modules\Portal\Services\PortalSections;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * RestPortalSectionController.
 */
class RestPortalSectionController extends RestController {

	/**
	 * @var string
	 */
	protected $rest_base = 'portal/sections';

	/**
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<slug>[a-z0-9_-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_content' ),
					'permission_callback' => array( PortalIdentity::class, 'permission_check' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_content( $request ) {
		$slug    = sanitize_key( (string) $request->get_param( 'slug' ) );
		$contact = PortalIdentity::current_contact();

		// Hidden, switched off and unknown read the same.
		$section = PortalSections::rendered( $slug, $contact );
		if ( null === $section ) {
			return new WP_Error(
				'portal_feature_unavailable',
				__( 'This part of the portal is not available.', 'doublescale' ),
				array( 'status' => 404 )
			);
		}

		// Nobody's data to show: the login is no client's (or has not proved
		// its email yet). Add-ons are only ever asked about a real contact.
		$html = '';
		if ( null !== $contact ) {
			$level = ob_get_level();
			ob_start();
			try {
				$returned = call_user_func( $section['render'], $contact );
				$html     = (string) ob_get_clean() . ( is_scalar( $returned ) && ! is_bool( $returned ) ? (string) $returned : '' );
			} catch ( \Throwable $e ) {
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( sprintf( 'DoubleScale portal section "%s": %s in %s:%d', $slug, $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the add-on's developer needs the real error; the client gets a plain one.
				}
				return new WP_Error(
					'portal_section_failed',
					__( 'This page could not be loaded. Please try again later.', 'doublescale' ),
					array( 'status' => 500 )
				);
			}
		}

		// wp_kses() drops these tags but would leave their code on the page as text.
		$html = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $html );

		return new WP_REST_Response(
			array(
				'slug' => $slug,
				'html' => trim( wp_kses( $html, self::allowed_html( $slug ) ) ),
			),
			200
		);
	}

	/**
	 * The HTML a section may use: what a post may, plus simple SVG drawings.
	 * No scripts, styles or form fields.
	 *
	 * @param string $slug Section slug.
	 * @return array<string, array<string, bool>>
	 */
	private static function allowed_html( string $slug ): array {
		$allowed = wp_kses_allowed_html( 'post' );
		$svg     = array_fill_keys(
			array( 'class', 'role', 'aria-hidden', 'aria-label', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'stroke-dashoffset', 'transform', 'opacity', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'd', 'points', 'width', 'height', 'viewbox', 'xmlns', 'text-anchor', 'font-size', 'font-weight' ),
			true
		);
		foreach ( array( 'svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'text', 'tspan' ) as $tag ) {
			$allowed[ $tag ] = $svg;
		}

		/**
		 * Filter the HTML tags and attributes a portal section may use.
		 *
		 * @param array<string, array<string, bool>> $allowed Tags, as wp_kses() takes them.
		 * @param string                             $slug    Section slug.
		 */
		return (array) apply_filters( 'doublescale_portal_section_allowed_html', $allowed, $slug );
	}
}
