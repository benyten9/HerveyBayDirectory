<?php
/**
 * OttoKit talks to the website URL itself, the way the Zapier app does.
 *
 * OttoKit sends a POST to the website URL (the one shown on the OttoKit
 * screen) with the operation in `doublescale_ottokit_action` and the key in
 * `api_key`, as JSON or as a form:
 *
 *     POST https://example.com/
 *     {"doublescale_ottokit_action": "test_authentication", "api_key": "dsok_…"}
 *
 * Each operation is handed to the matching /doublescale/v1/ottokit/* REST
 * route inside the same request, so the key check (Auth), the permission
 * rules and the work are exactly those of the route. This keeps working on
 * sites where the /wp-json/ address is not reachable (plain permalinks, a
 * server or firewall rule on that path). A plugin that removes or filters
 * the routes themselves still affects both ways in.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Website URL entry point.
 */
final class SiteEntry {

	/**
	 * Body field naming the operation.
	 */
	public const FIELD = 'doublescale_ottokit_action';

	/**
	 * Bodies bigger than this are never read: OttoKit's requests are small.
	 */
	private const MAX_BODY = 1048576;

	/**
	 * Listen once everything (post types, REST routes) is registered.
	 */
	public static function register(): void {
		add_action( 'wp_loaded', array( self::class, 'maybe_handle' ), 100 );
	}

	/**
	 * Answer an OttoKit request and stop; leave every other request alone.
	 */
	public static function maybe_handle(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			return;
		}

		// Read whatever arrived, like the Zapier listener: no Content-Length
		// (chunked) and a text/plain JSON body must work too.
		$raw = (string) file_get_contents( 'php://input', false, null, 0, self::MAX_BODY + 1 );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- key-authenticated machine request, checked by Auth.
		$post = wp_unslash( $_POST );
		$ours = isset( $post[ self::FIELD ] ) || false !== strpos( $raw, self::FIELD );
		if ( ! $ours ) {
			return;
		}

		if ( strlen( $raw ) > self::MAX_BODY ) {
			self::send(
				array(
					'code'    => 'doublescale_ottokit_too_large',
					'message' => __( 'This request is too large.', 'doublescale' ),
					'data'    => array( 'status' => 413 ),
				),
				413
			);
			return;
		}

		$input = self::parse( $method, $raw, is_array( $post ) ? $post : array() );
		if ( null === $input ) {
			return;
		}

		list( $data, $status ) = self::respond( $input );
		self::send( $data, $status );
	}

	/**
	 * Run an operation and give back what to answer with.
	 *
	 * @param array<string, mixed> $input Request fields, the operation and key included.
	 * @return array{0: mixed, 1: int} Answer body and HTTP status.
	 */
	public static function respond( array $input ): array {
		$response = self::dispatch( $input );

		return array( rest_get_server()->response_to_data( $response, false ), (int) $response->get_status() );
	}

	/**
	 * Send the answer and stop. Anything another plugin already printed is
	 * dropped so OttoKit gets clean JSON.
	 *
	 * @param mixed $data   Body.
	 * @param int   $status HTTP status.
	 */
	private static function send( $data, int $status ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		wp_send_json( $data, $status );
	}

	/**
	 * The request fields when this is an OttoKit request, otherwise null.
	 *
	 * Form fields win; otherwise the raw body is read as JSON whatever
	 * content type it came with.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $raw    Raw body.
	 * @param array<string, mixed> $post   Form fields.
	 * @return array<string, mixed>|null
	 */
	public static function parse( string $method, string $raw, array $post ): ?array {
		if ( 'POST' !== strtoupper( $method ) ) {
			return null;
		}

		$input = $post;
		if ( ! isset( $input[ self::FIELD ] ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			$input   = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! isset( $input[ self::FIELD ] ) || ! is_string( $input[ self::FIELD ] ) || '' === $input[ self::FIELD ] ) {
			return null;
		}

		return $input;
	}

	/**
	 * Run one operation through its REST route.
	 *
	 * @param array<string, mixed> $input Request fields, the operation and key included.
	 */
	public static function dispatch( array $input ): WP_REST_Response {
		$action = sanitize_key( (string) ( $input[ self::FIELD ] ?? '' ) );
		$key    = isset( $input['api_key'] ) && is_string( $input['api_key'] ) ? $input['api_key'] : '';
		unset( $input[ self::FIELD ], $input['api_key'] );

		$route = self::route( $action, $input );
		if ( null === $route ) {
			return new WP_REST_Response(
				array(
					'code'    => 'doublescale_ottokit_unknown_action',
					'message' => __( 'DoubleScale does not know this OttoKit operation.', 'doublescale' ),
					'data'    => array( 'status' => 400 ),
				),
				400
			);
		}

		$request = new WP_REST_Request( $route['method'], '/doublescale/v1/ottokit/' . $route['path'] );
		if ( '' !== $key ) {
			$request->set_header( 'X-DoubleScale-Key', $key );
		}
		if ( 'GET' === $route['method'] ) {
			$request->set_query_params( $input );
		} else {
			$request->set_body_params( $input );
		}

		$response = rest_get_server()->dispatch( $request );

		// OttoKit's drop-downs read {"options": [{label, value}], "hasMore"}.
		if ( 0 === strpos( $route['path'], 'options/' ) && 200 === $response->get_status() && is_array( $response->get_data() ) ) {
			$response->set_data(
				array(
					'options' => array_values( $response->get_data() ),
					'hasMore' => false,
				)
			);
		}

		return $response;
	}

	/**
	 * Operation => REST method and path under /doublescale/v1/ottokit/.
	 *
	 * Names follow the Zapier app: test_authentication, subscribe,
	 * unsubscribe, get_triggers, get_sample, get_<list> for each drop-down
	 * list, and each action by its own name.
	 *
	 * @param string               $action Operation.
	 * @param array<string, mixed> $input  Request fields.
	 * @return array{method: string, path: string}|null
	 */
	private static function route( string $action, array $input ): ?array {
		switch ( $action ) {
			case 'test_authentication':
				return array( 'method' => 'GET', 'path' => 'me' );
			case 'get_triggers':
				return array( 'method' => 'GET', 'path' => 'triggers' );
			case 'subscribe':
				return array( 'method' => 'POST', 'path' => 'subscriptions' );
			case 'unsubscribe':
				return array( 'method' => 'POST', 'path' => 'unsubscribe' );
			case 'get_sample':
				$trigger = isset( $input['trigger'] ) && is_string( $input['trigger'] ) ? sanitize_key( $input['trigger'] ) : '';
				return '' === $trigger ? null : array( 'method' => 'GET', 'path' => 'samples/' . $trigger );
		}

		if ( 0 === strpos( $action, 'get_' ) && in_array( substr( $action, 4 ), Options::types(), true ) ) {
			return array( 'method' => 'GET', 'path' => 'options/' . substr( $action, 4 ) );
		}

		if ( array_key_exists( $action, Actions::all() ) ) {
			return array( 'method' => 'POST', 'path' => 'actions/' . $action );
		}

		return null;
	}
}
