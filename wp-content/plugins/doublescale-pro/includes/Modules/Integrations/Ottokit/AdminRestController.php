<?php
/**
 * The one route the OttoKit settings screen uses.
 *
 * Signed-in CRM Managers and administrators only (cookie + nonce, like the
 * rest of the admin). Under /doublescale/v1/integrations/ottokit.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use DoubleScale\Pro\Modules\Integrations\Abstracts\RestIntegrationController;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Settings screen route.
 */
class AdminRestController extends RestIntegrationController {

	/**
	 * Only the state route. GET/POST /integrations/ottokit itself is served
	 * by the shared integrations controller, which reads get_settings() (a
	 * yes/no for the key) and saves through update_settings() (a no-op).
	 */
	public function register_routes() {
		$this->register_additional_routes();
	}

	/**
	 * Nothing is edited through the shared settings route.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(),
		);
	}

	/**
	 * Screen state.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_state( WP_REST_Request $request ) {
		// Like the Zapier screen: the key is made the first time a manager
		// opens the screen, for that manager.
		KeyStore::ensure( get_current_user_id() );

		return new WP_REST_Response( self::state(), 200 );
	}

	/**
	 * The screen state route.
	 */
	public function register_additional_routes() {
		register_rest_route(
			$this->namespace,
			"/{$this->rest_base}/state",
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_state' ),
				'permission_callback' => array( $this, 'update_permissions_check' ),
			)
		);
	}

	/**
	 * What the settings screen shows: the website URL and the API key, as the
	 * Zapier screen does.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		return array(
			'site_url' => home_url( '/' ),
			'secure'   => 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ),
			'key'      => KeyStore::describe(),
		);
	}
}
