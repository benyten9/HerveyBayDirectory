<?php
/**
 * Read an existing REST route as the signed-in user.
 *
 * Tools built on a screen's own route reach exactly what that screen reaches
 * for the same user: the route's permission check and ownership rules decide,
 * not a second copy of them here.
 *
 * @package DoubleScale\Pro\Modules\Analytics
 */

namespace DoubleScale\Pro\Modules\Analytics\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityResult;

/**
 * GET a /doublescale/v1 route in-process.
 */
final class RestRead {

	/**
	 * Ask a route and return its data.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $route          Route under /doublescale/v1, e.g. /reports/tasks.
	 * @param array<string, mixed> $input          Ability input.
	 * @param array<int, string>   $keys           Input keys to pass as route parameters.
	 * @param bool                 $hide_forbidden Treat a refusal as "not found" (for a route that names one record).
	 * @return mixed|\WP_Error The route's data, or an error.
	 */
	public static function get( string $route, array $input, array $keys, bool $hide_forbidden = false ) {
		$request = new \WP_REST_Request( 'GET', '/doublescale/v1' . $route );

		foreach ( $keys as $key ) {
			if ( isset( $input[ $key ] ) && '' !== $input[ $key ] ) {
				$request->set_param( $key, $input[ $key ] );
			}
		}

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			$status = (int) $response->get_status();

			if ( $hide_forbidden && in_array( $status, array( 401, 403, 404 ), true ) ) {
				return AbilityResult::not_found( AbilityResult::HIDDEN_RECORD );
			}

			return $response->as_error();
		}

		return $response->get_data();
	}
}
