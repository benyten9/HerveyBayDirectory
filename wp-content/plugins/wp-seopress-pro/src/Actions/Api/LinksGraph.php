<?php

namespace SEOPressPro\Actions\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SEOPress\Core\Hooks\ExecuteHooks;
use SEOPressPro\Helpers\LinksGraph\GraphBuilder;
use SEOPressPro\Helpers\LinksGraph\Module;

/**
 * Serves the internal links graph to the admin page that draws it.
 *
 * Reading every published post and its content is too slow to do on each
 * paint, so the answer is cached. Publishing, editing, unpublishing or
 * deleting a post the graph can draw moves a counter that is part of the
 * cache key, which retires every cached graph at once without a list of keys
 * to walk.
 *
 * @since {VERSION}
 */
class LinksGraph implements ExecuteHooks {

	/**
	 * Prefix of the transients holding a built graph.
	 *
	 * @var string
	 */
	const CACHE_PREFIX = 'seopress_links_graph_';

	/**
	 * Option holding the number the cache keys are built with.
	 *
	 * @var string
	 */
	const CACHE_VERSION_OPTION = 'seopress_links_graph_version';

	/**
	 * How long a built graph is served again.
	 *
	 * A post saved outside the editor (an import, a REST write, WP-CLI) still
	 * goes through `wp_insert_post()` and its status transition, so the cache
	 * rarely reaches this age. It is the floor
	 * under the cases nothing announces: a plugin writing straight to the
	 * table.
	 *
	 * @var int
	 */
	const CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * @return void
	 */
	public function hooks() {
		add_action( 'init', array( Module::class, 'seed' ) );
		add_action( 'rest_api_init', array( $this, 'register' ) );
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'on_delete' ), 10, 2 );
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! Module::enabled() ) {
			return;
		}

		register_rest_route(
			'seopress/v1',
			'/links-graph',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'process' ),
				'permission_callback' => function () {
					return current_user_can( seopress_capability( 'manage_options', 'links_graph' ) );
				},
				'args'                => array(
					'post_types' => array(
						'default'           => array(),
						'sanitize_callback' => function ( $param ) {
							$types = is_array( $param ) ? $param : explode( ',', (string) $param );

							return array_values( array_filter( array_map( 'sanitize_key', $types ) ) );
						},
					),
					'limit'      => array(
						'default'           => GraphBuilder::DEFAULT_LIMIT,
						'sanitize_callback' => 'absint',
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && (int) $param > 0 && (int) $param <= GraphBuilder::MAX_LIMIT;
						},
					),
					'category'   => array(
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'refresh'    => array(
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
				),
			)
		);
	}

	/**
	 * Answer with the graph, from the cache when there is one.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function process( $request ) {
		$args = array(
			'post_types' => (array) $request->get_param( 'post_types' ),
			'limit'      => (int) $request->get_param( 'limit' ),
			'category'   => (int) $request->get_param( 'category' ),
		);

		$key = self::cache_key( $args );

		if ( ! $request->get_param( 'refresh' ) ) {
			$cached = get_transient( $key );

			if ( is_array( $cached ) ) {
				$cached['cached'] = true;

				return rest_ensure_response( $cached );
			}
		}

		$graph           = GraphBuilder::build( $args );
		$graph['cached'] = false;

		set_transient( $key, $graph, self::CACHE_TTL );

		return rest_ensure_response( $graph );
	}

	/**
	 * Retire the cached graphs when a post the graph can draw is published,
	 * edited while published, or taken offline.
	 *
	 * `save_post` ran for everything WordPress stores as a post: menu items,
	 * customizer changesets, the `oembed_cache` entries written while a
	 * visitor reads a page, drafts typed in the editor. None of those moves a
	 * node or an edge, and each one cost an option write and the next paint a
	 * full rebuild.
	 *
	 * @param string   $new_status Status the post moves to.
	 * @param string   $old_status Status it had.
	 * @param \WP_Post $post       The post.
	 *
	 * @return void
	 */
	public function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}

		if ( ! $post instanceof \WP_Post || ! self::is_drawn( $post->post_type ) ) {
			return;
		}

		self::invalidate();
	}

	/**
	 * Retire the cached graphs when a published post is deleted outright.
	 * Trashing it is a status transition, handled above.
	 *
	 * @param int      $post_id The post.
	 * @param \WP_Post $post    The post as it was.
	 *
	 * @return void
	 */
	public function on_delete( $post_id, $post = null ) {
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! self::is_drawn( $post->post_type ) ) {
			return;
		}

		self::invalidate();
	}

	/**
	 * Whether posts of a type can be nodes of the graph.
	 *
	 * @param string $post_type Post type name.
	 *
	 * @return bool
	 */
	private static function is_drawn( $post_type ) {
		return array_key_exists( $post_type, GraphBuilder::post_types() );
	}

	/**
	 * Retire every cached graph.
	 *
	 * @return void
	 */
	public static function invalidate() {
		update_option( self::CACHE_VERSION_OPTION, (int) get_option( self::CACHE_VERSION_OPTION, 0 ) + 1, false );
	}

	/**
	 * The transient name a set of arguments is cached under.
	 *
	 * @param array $args Arguments passed to the builder.
	 *
	 * @return string
	 */
	public static function cache_key( $args ) {
		$types = (array) $args['post_types'];
		sort( $types );

		return self::CACHE_PREFIX . md5(
			wp_json_encode(
				array(
					'version' => (int) get_option( self::CACHE_VERSION_OPTION, 0 ),
					'types'   => $types,
					'limit'   => (int) $args['limit'],
					'cat'     => isset( $args['category'] ) ? (int) $args['category'] : 0,
					'home'    => home_url(),
				)
			)
		);
	}
}
