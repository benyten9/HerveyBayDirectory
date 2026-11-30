<?php
/**
 * Checks the key on every request from OttoKit.
 *
 * The key travels in the X-DoubleScale-Key header (or as a Bearer token).
 * A valid key signs the request in as the key's owner for this request only,
 * and only while that person is still a CRM Manager or an administrator.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use DoubleScale\Core\UserRoles\Permissions;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Key authentication.
 */
final class Auth {

	/**
	 * REST permission callback.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check( WP_REST_Request $request ) {
		$key = self::presented_key( $request );
		if ( '' === $key ) {
			return new WP_Error(
				'doublescale_ottokit_missing_key',
				__( 'Send the API key from DoubleScale (Integrations, then OttoKit).', 'doublescale' ),
				array( 'status' => 401 )
			);
		}

		$user_id = KeyStore::resolve_user( $key );
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			wp_set_current_user( 0 );
			return new WP_Error(
				'doublescale_ottokit_invalid_key',
				__( 'This API key is not valid. Copy the current key from DoubleScale under Integrations, then OttoKit.', 'doublescale' ),
				array( 'status' => 401 )
			);
		}

		if ( ! Permissions::has_crm_manager_access( $user_id ) ) {
			wp_set_current_user( 0 );
			return new WP_Error(
				'doublescale_ottokit_owner_lost_access',
				__( 'The person who made this OttoKit key can no longer manage the CRM. A CRM Manager needs to make a new key.', 'doublescale' ),
				array( 'status' => 403 )
			);
		}

		wp_set_current_user( $user_id );
		KeyStore::touch();

		return true;
	}

	/**
	 * The key from the request headers, or ''.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function presented_key( WP_REST_Request $request ): string {
		$explicit = trim( (string) $request->get_header( 'x_doublescale_key' ) );
		if ( '' !== $explicit ) {
			return $explicit;
		}

		$header = trim( (string) $request->get_header( 'authorization' ) );
		if ( 0 === stripos( $header, 'bearer ' ) ) {
			return trim( substr( $header, 7 ) );
		}

		return '';
	}
}
