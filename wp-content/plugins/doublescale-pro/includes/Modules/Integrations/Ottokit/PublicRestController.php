<?php
/**
 * The REST routes OttoKit calls.
 *
 * All under /doublescale/v1/ottokit, all signed with the site key (see Auth).
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use DoubleScale\Core\Abstracts\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * OttoKit-facing routes.
 */
class PublicRestController extends RestController {

	/**
	 * REST base.
	 *
	 * @var string
	 */
	protected $rest_base = 'ottokit';

	/**
	 * Subscription ids are UUIDs.
	 */
	private const ID_PATTERN = '[A-Za-z0-9\-]{1,64}';

	/**
	 * Hook the routes.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 */
	public function register_routes() {
		$auth = array( Auth::class, 'check' );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/me',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'me' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/triggers',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'triggers' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/subscriptions',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'subscribe' ),
				'permission_callback' => $auth,
				'args'                => array(
					'trigger' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/subscriptions/(?P<id>' . self::ID_PATTERN . ')',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'unsubscribe' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/unsubscribe',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'unsubscribe' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/samples/(?P<trigger>[a-z_]{1,64})',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'samples' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/options/(?P<type>[a-z_]{1,64})',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'options' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/actions/(?P<action>[a-z_]{1,64})',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'action' ),
				'permission_callback' => $auth,
			)
		);
	}

	/**
	 * Connection test: who the key signs in as.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function me( WP_REST_Request $request ) {
		$user = wp_get_current_user();

		return new WP_REST_Response(
			array(
				'connected'    => true,
				'site_name'    => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'site_url'     => home_url( '/' ),
				'connected_as' => (string) $user->display_name,
				'version'      => defined( 'DOUBLESCALE_PRO_VERSION' ) ? DOUBLESCALE_PRO_VERSION : '',
			),
			200
		);
	}

	/**
	 * Triggers this site offers.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function triggers( WP_REST_Request $request ) {
		return new WP_REST_Response( Triggers::listing(), 200 );
	}

	/**
	 * OttoKit switched a workflow on: send this trigger's events to its address.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function subscribe( WP_REST_Request $request ) {
		$trigger = sanitize_key( (string) $request->get_param( 'trigger' ) );
		$url     = self::first_string( $request, array( 'url', 'hook_url', 'target_url', 'webhook_url' ) );

		$filters = $request->get_param( 'filters' );
		$filters = is_array( $filters ) ? $filters : array();
		foreach ( array( 'tag_ids', 'list_ids', 'pipeline_id', 'stage_id', 'owner_id', 'form_id', 'hours_before', 'days' ) as $key ) {
			if ( ! isset( $filters[ $key ] ) && null !== $request->get_param( $key ) ) {
				$filters[ $key ] = $request->get_param( $key );
			}
		}

		$label = self::first_string( $request, array( 'label', 'workflow_name' ) );
		$row   = Subscriptions::add( $trigger, $url, $filters, $label );
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		return new WP_REST_Response( self::public_row( $row ), 201 );
	}

	/**
	 * OttoKit switched a workflow off: stop sending.
	 *
	 * Answers 200 even for an id that is already gone, so switching a
	 * workflow off never fails.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function unsubscribe( WP_REST_Request $request ) {
		$id = self::first_string( $request, array( 'id', 'subscription_id' ) );

		if ( '' === $id ) {
			$url     = Subscriptions::normalize_url( self::first_string( $request, array( 'url', 'hook_url', 'target_url', 'webhook_url' ) ) );
			$trigger = sanitize_key( (string) $request->get_param( 'trigger' ) );
			if ( '' !== $url ) {
				foreach ( Subscriptions::all() as $row_id => $row ) {
					if ( ( $row['url'] ?? '' ) === $url && ( '' === $trigger || ( $row['trigger'] ?? '' ) === $trigger ) ) {
						$id = (string) $row_id;
						break;
					}
				}
			}
		}

		$deleted = '' !== $id && Subscriptions::remove( $id );

		return new WP_REST_Response(
			array(
				'id'      => $id,
				'deleted' => $deleted,
			),
			200
		);
	}

	/**
	 * Sample events for a trigger.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function samples( WP_REST_Request $request ) {
		$samples = Samples::for_trigger( self::from_path( $request, 'trigger' ) );
		if ( is_wp_error( $samples ) ) {
			return $samples;
		}
		return new WP_REST_Response( $samples, 200 );
	}

	/**
	 * Choices for a drop-down.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function options( WP_REST_Request $request ) {
		$rows = Options::get( self::from_path( $request, 'type' ), $request->get_query_params() );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		return new WP_REST_Response( $rows, 200 );
	}

	/**
	 * Run an action.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action( WP_REST_Request $request ) {
		$input = $request->get_json_params();
		if ( ! is_array( $input ) || array() === $input ) {
			$input = $request->get_body_params();
		}
		$input = is_array( $input ) ? $input : array();

		$result = Actions::run( self::from_path( $request, 'action' ), $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * A value from the route path only. get_param() would let a body or query
	 * field of the same name (a contact field called "action", say) choose a
	 * different action or list than the address names.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Path parameter.
	 */
	private static function from_path( WP_REST_Request $request, string $name ): string {
		$params = $request->get_url_params();
		return isset( $params[ $name ] ) && is_string( $params[ $name ] ) ? $params[ $name ] : '';
	}

	/**
	 * A subscription as OttoKit sees it.
	 *
	 * @param array<string, mixed> $row Subscription.
	 * @return array<string, mixed>
	 */
	public static function public_row( array $row ): array {
		return array(
			'id'      => (string) ( $row['id'] ?? '' ),
			'trigger' => (string) ( $row['trigger'] ?? '' ),
			'url'     => (string) ( $row['url'] ?? '' ),
			'filters' => is_array( $row['filters'] ?? null ) ? $row['filters'] : array(),
			'status'  => (string) ( $row['status'] ?? '' ),
		);
	}

	/**
	 * The first non-empty string parameter among several names.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string[]        $names   Parameter names.
	 */
	private static function first_string( WP_REST_Request $request, array $names ): string {
		foreach ( $names as $name ) {
			$value = $request->get_param( $name );
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				return trim( (string) $value );
			}
		}
		return '';
	}
}
