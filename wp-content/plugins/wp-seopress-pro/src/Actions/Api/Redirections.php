<?php

namespace SEOPressPro\Actions\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SEOPress\Core\Hooks\ExecuteHooks;
use SEOPressPro\Actions\Api\Traits\ViewPreferencesTrait;

class Redirections implements ExecuteHooks {

	use ViewPreferencesTrait;

	/**
	 * @var int|null
	 */
	protected $current_user = null;

	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	/**
	 * @since 8.8.0
	 *
	 * @return void
	 */
	public function register() {
		register_rest_route(
			'seopress/v1',
			'/redirections/post-conflict',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'process_post_conflict' ),
				'permission_callback' => array( $this, 'permission_post_conflict' ),
				'args'                => array(
					'post_id' => array(
						'required'          => true,
						'validate_callback' => function ( $value ) {
							return is_numeric( $value ) && 0 < (int) $value;
						},
						'sanitize_callback' => 'absint',
					),
					'url' => array(
						'required'          => true,
						'validate_callback' => function ( $value ) {
							return is_string( $value ) && strlen( $value ) <= 2048
								&& in_array( wp_parse_url( $value, PHP_URL_SCHEME ), array( 'http', 'https' ), true )
								&& wp_parse_url( home_url(), PHP_URL_HOST ) === wp_parse_url( $value, PHP_URL_HOST );
						},
						'sanitize_callback' => 'esc_url_raw',
					),
				),
			)
		);
		register_rest_route(
			'seopress/v1',
			'/redirections',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'processGetAll' ),
				'args'                => array(
					'id'       => array(
						'validate_callback' => function ( $param ) {
							return is_numeric( $param );
						},
					),
					'enabled'  => array(
						'validate_callback' => function ( $param ) {
							return in_array( $param, array( 'yes', 'no' ), true );
						},
					),
					'type'     => array(
						'validate_callback' => function ( $param ) {
							$types = array( '301', '302', '307', '404', '410', '451' );
							if ( is_array( $param ) ) {
								return array_intersect( $param, $types ) === $param;
							}
							return in_array( $param, $types, true );
						},
					),
					'per_page' => array(
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && (int) $param > 0 && (int) $param <= 100;
						},
						'sanitize_callback' => 'absint',
						'default'           => 20,
					),
					'page'     => array(
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && (int) $param > 0;
						},
						'sanitize_callback' => 'absint',
						'default'           => 1,
					),
					'orderby'  => array(
						'validate_callback' => function ( $param ) {
							return in_array( $param, array( 'title', 'date', 'count', 'type', 'last_hit', 'enabled', 'regex' ), true );
						},
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => 'date',
					),
					'view'     => array(
						'validate_callback' => function ( $param ) {
							return in_array( $param, array( 'redirects', '404', 'all' ), true );
						},
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => 'redirects',
					),
					'order'    => array(
						'validate_callback' => function ( $param ) {
							return in_array( strtoupper( $param ), array( 'ASC', 'DESC' ), true );
						},
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => 'DESC',
					),
					'search'   => array(
						'validate_callback' => function ( $param ) {
							return is_string( $param );
						},
						'sanitize_callback' => 'sanitize_text_field',
					),
					'category' => array(
						'validate_callback' => function ( $param ) {
							return is_numeric( $param );
						},
						'sanitize_callback' => 'absint',
					),
				),
				'permission_callback' => function () {
					$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
					return user_can( $current_user, 'read_redirection' );
				},
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'processGet' ),
				'permission_callback' => function () {
					// Use the primitive capability (no object id) so the meta-cap mapping does not
					// collapse to the bare "read" capability for published redirections, which every
					// subscriber holds. Mirrors the collection route above.
					$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
					return user_can( $current_user, 'read_redirection' );
				},
				'args'                => array(
					'id' => array(
						'validate_callback' => function ( $param ) {
							return is_numeric( $param );
						},
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'processCreate' ),
				'permission_callback' => function () {
					return current_user_can( 'publish_redirections' );
				},
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/(?P<id>\d+)',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'processUpdate' ),
				'permission_callback' => function ( $request ) {
					return current_user_can( 'edit_redirection', (int) $request['id'] );
				},
				'args'                => array(
					'id' => array(
						'validate_callback' => function ( $param ) {
							return is_numeric( $param );
						},
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'processDelete' ),
				'permission_callback' => function ( $request ) {
					return current_user_can( 'delete_redirection', (int) $request['id'] );
				},
				'args'                => array(
					'id' => array(
						'validate_callback' => function ( $param ) {
							return is_numeric( $param );
						},
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/validate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'processValidate' ),
				'permission_callback' => function () {
					$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
					return user_can( $current_user, 'edit_redirections' );
				},
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'processTest' ),
				'permission_callback' => function () {
					$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
					return user_can( $current_user, 'edit_redirections' );
				},
				'args'                => array(
					'url' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $param ) {
							return is_string( $param ) && '' !== trim( $param );
						},
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/categories',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'processGetCategories' ),
					'permission_callback' => function () {
						$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
						return user_can( $current_user, 'edit_redirections' );
					},
					// Optional filter params. When provided, the returned `count` for
					// each category is scoped to posts matching the same filters as
					// the listing endpoint, so the sidebar numbers stay in sync with
					// what the user will see after clicking a category.
					'args'                => array(
						'view'    => array(
							'validate_callback' => function ( $param ) {
								return in_array( $param, array( 'redirects', '404', 'all' ), true );
							},
							'sanitize_callback' => 'sanitize_text_field',
						),
						'enabled' => array(
							'validate_callback' => function ( $param ) {
								return in_array( $param, array( 'yes', 'no' ), true );
							},
						),
						'type'    => array(
							'validate_callback' => function ( $param ) {
								$types = array( '301', '302', '307', '404', '410', '451' );
								if ( is_array( $param ) ) {
									return array_intersect( $param, $types ) === $param;
								}
								return in_array( $param, $types, true );
							},
						),
						'search'  => array(
							'validate_callback' => function ( $param ) {
								return is_string( $param );
							},
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'processCreateCategory' ),
					'permission_callback' => array( $this, 'permissionManageCategories' ),
					'args'                => array(
						'name'   => array(
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => function ( $param ) {
								return is_string( $param ) && '' !== trim( $param );
							},
						),
						'parent' => array(
							'sanitize_callback' => 'absint',
							'default'           => 0,
						),
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/categories/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'processUpdateCategory' ),
					'permission_callback' => array( $this, 'permissionManageCategories' ),
					'args'                => array(
						'id'     => array(
							'required'          => true,
							'sanitize_callback' => 'absint',
							'validate_callback' => function ( $param ) {
								return is_numeric( $param ) && (int) $param > 0;
							},
						),
						'name'   => array(
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => function ( $param ) {
								return is_string( $param ) && '' !== trim( $param );
							},
						),
						'parent' => array(
							'sanitize_callback' => 'absint',
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'processDeleteCategory' ),
					'permission_callback' => array( $this, 'permissionManageCategories' ),
					'args'                => array(
						'id' => array(
							'required'          => true,
							'sanitize_callback' => 'absint',
							'validate_callback' => function ( $param ) {
								return is_numeric( $param ) && (int) $param > 0;
							},
						),
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/view-preferences',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'processGetViewPreferences' ),
					'permission_callback' => function () {
						$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
						return user_can( $current_user, 'edit_redirections' );
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'processSaveViewPreferences' ),
					'permission_callback' => function () {
						$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
						return user_can( $current_user, 'edit_redirections' );
					},
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/bulk',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'processBulkDelete' ),
				'permission_callback' => function () {
					return current_user_can( 'delete_others_redirections' );
				},
				'args'                => array(
					'ids' => array(
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return is_array( $param ) && ! empty( $param );
						},
						'sanitize_callback' => function ( $param ) {
							return array_map( 'absint', $param );
						},
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/bulk',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'processBulkUpdate' ),
				'permission_callback' => function () {
					$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
					return user_can( $current_user, 'edit_redirections' );
				},
				'args'                => array(
					'ids'         => array(
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return is_array( $param ) && ! empty( $param );
						},
						'sanitize_callback' => function ( $param ) {
							return array_map( 'absint', $param );
						},
					),
					'action'      => array(
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return in_array( $param, array( 'enable', 'disable', 'assign_category', 'remove_category', 'set_type' ), true );
						},
						'sanitize_callback' => 'sanitize_text_field',
					),
					// Kept for backward compatibility with callers that only
					// ever sent a single term. `category_ids` supersedes it.
					'category_id' => array(
						'sanitize_callback' => 'absint',
					),
					'category_ids' => array(
						'validate_callback' => function ( $param ) {
							return is_array( $param );
						},
						'sanitize_callback' => function ( $param ) {
							return array_map( 'absint', $param );
						},
					),
					// 'add' appends to the terms already on the redirect,
					// 'replace' swaps them out. Only read by assign_category.
					'mode'        => array(
						'validate_callback' => function ( $param ) {
							return in_array( $param, array( 'add', 'replace' ), true );
						},
						'sanitize_callback' => 'sanitize_text_field',
					),
					'type'        => array(
						'validate_callback' => function ( $param ) {
							return in_array( (string) $param, array( '301', '302', '307', '410', '451' ), true );
						},
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/cleanup',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'processCleanup' ),
				'permission_callback' => function () {
					return current_user_can( 'delete_others_redirections' );
				},
				'args'                => array(
					'scope' => array(
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return in_array( $param, array( 'older_than', 'zero_hits' ), true );
						},
						'sanitize_callback' => 'sanitize_text_field',
					),
					'days'  => array(
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/(?P<id>\d+)/duplicate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'processDuplicate' ),
				'permission_callback' => function () {
					$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
					return user_can( $current_user, 'publish_redirections' );
				},
				'args'                => array(
					'id' => array(
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return is_numeric( $param );
						},
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/scan',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'processScan' ),
				'permission_callback' => function () {
					$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
					return user_can( $current_user, 'edit_redirections' );
				},
				'args'                => array(
					'page'     => array(
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
					'per_page' => array(
						'default'           => 50,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'seopress/v1',
			'/redirections/scan/fix',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'processScanFix' ),
				'permission_callback' => function () {
					$current_user = $this->current_user ? $this->current_user : wp_get_current_user()->ID;
					return user_can( $current_user, 'edit_redirections' );
				},
				'args'                => array(
					'ids' => array(
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return is_array( $param ) && ! empty( $param ) && count( $param ) <= self::SCAN_FIX_MAX_IDS;
						},
						'sanitize_callback' => function ( $param ) {
							return array_map( 'absint', $param );
						},
					),
				),
			)
		);
	}

	/**
	 * Valid HTTP status codes for redirections.
	 *
	 * @return array
	 */
	private function get_valid_types() {
		return array( '301', '302', '307', '410', '451' );
	}

	/**
	 * Build a redirection data object from a post.
	 *
	 * @param \WP_Post $post The post.
	 *
	 * @return array
	 */
	private function build_redirection_data( $post ) {
		$id = $post->ID;

		// Categories (taxonomy terms).
		$categories   = array();
		$category_ids = array();
		$terms        = wp_get_post_terms( $id, 'seopress_404_cat' );
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$categories[]   = $term->name;
				$category_ids[] = (int) $term->term_id;
			}
		}

		$stored_type   = get_post_meta( $id, '_seopress_redirections_type', true );
		$stored_param  = get_post_meta( $id, '_seopress_redirections_param', true );
		$stored_logged = get_post_meta( $id, '_seopress_redirections_logged_status', true );

		return array(
			'id'           => $id,
			// A logged 404 is stored escaped. The editor sends this value back
			// as the origin when the entry is converted to a redirection.
			'origin'       => '' === (string) $stored_type ? seopress_pro_unescape_logged_404( $post->post_title ) : $post->post_title,
			'destination'  => get_post_meta( $id, '_seopress_redirections_value', true ),
			'enabled'      => 'yes' === get_post_meta( $id, '_seopress_redirections_enabled', true ),
			// Empty type means a logged 404 error not yet converted to a redirection.
			'type'         => ! empty( $stored_type ) ? $stored_type : '',
			'param'        => ! empty( $stored_param ) ? $stored_param : 'exact_match',
			'enabledRegex' => 'yes' === get_post_meta( $id, '_seopress_redirections_enabled_regex', true ),
			'loggedStatus' => ! empty( $stored_logged ) ? $stored_logged : 'both',
			'count'        => (int) get_post_meta( $id, 'seopress_404_count', true ),
			'lastHit'      => get_post_meta( $id, '_seopress_404_redirect_date_request', true ),
			'dateCreated'  => $post->post_date,
			'userAgent'    => get_post_meta( $id, 'seopress_redirections_ua', true ),
			'fullOrigin'   => get_post_meta( $id, 'seopress_redirections_referer', true ),
			'categories'   => $categories,
			'categoryIds'  => $category_ids,
		);
	}

	/**
	 * GET /seopress/v1/redirections — List redirections.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function processGetAll( \WP_REST_Request $request ) {
		$id            = $request->get_param( 'id' );
		$enabled       = $request->get_param( 'enabled' );
		$type          = $request->get_param( 'type' );
		$per_page      = $request->get_param( 'per_page' ) ? $request->get_param( 'per_page' ) : 20;
		$page          = $request->get_param( 'page' ) ? $request->get_param( 'page' ) : 1;
		$orderby_param = $request->get_param( 'orderby' ) ? $request->get_param( 'orderby' ) : 'date';
		$order_param   = $request->get_param( 'order' ) ? $request->get_param( 'order' ) : 'DESC';
		$order         = strtoupper( $order_param );
		$search        = $request->get_param( 'search' );
		$category      = $request->get_param( 'category' );
		$view          = $request->get_param( 'view' ) ? $request->get_param( 'view' ) : 'redirects';

		$args = array(
			'post_type'      => 'seopress_404',
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'post_status'    => 'publish',
			'order'          => $order,
		);

		// Meta-based orderby mapping. Using a named meta_query clause (see below)
		// forces a LEFT JOIN so posts without the meta are still returned.
		$sort_meta_map = array(
			'count'    => array(
				'key'  => 'seopress_404_count',
				'type' => 'NUMERIC',
			),
			'type'     => array(
				'key'  => '_seopress_redirections_type',
				'type' => 'CHAR',
			),
			'last_hit' => array(
				'key'  => '_seopress_404_redirect_date_request',
				'type' => 'NUMERIC',
			),
			'enabled'  => array(
				'key'  => '_seopress_redirections_enabled',
				'type' => 'CHAR',
			),
			'regex'    => array(
				'key'  => '_seopress_redirections_enabled_regex',
				'type' => 'CHAR',
			),
		);

		$sort_clause_config = null;
		switch ( $orderby_param ) {
			case 'title':
				$args['orderby'] = 'title';
				break;
			case 'date':
				$args['orderby'] = 'date';
				break;
			default:
				if ( isset( $sort_meta_map[ $orderby_param ] ) ) {
					$sort_clause_config = $sort_meta_map[ $orderby_param ];
				} else {
					$args['orderby'] = 'date';
				}
				break;
		}

		// Search. WP_Query's `s` only matches post_title (the origin URL)
		// for this CPT. We widen the search clause so the same term also
		// matches the destination URL, stored in the
		// `_seopress_redirections_value` post meta.
		$search_filter = null;
		if ( ! empty( $search ) ) {
			$args['s']                           = $search;
			$args['seopress_search_destination'] = true;

			global $wpdb;
			$search_like = '%' . $wpdb->esc_like( $search ) . '%';

			// A logged 404 is displayed unescaped and stored escaped.
			$escaped_like = '%' . $wpdb->esc_like( htmlspecialchars( $search, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) ) . '%';

			$search_filter = function ( $search_sql, $wp_query ) use ( $wpdb, $search_like, $escaped_like ) {
				if ( true !== $wp_query->get( 'seopress_search_destination' ) ) {
					return $search_sql;
				}

				// Only WP-managed table names ({$wpdb->posts}, {$wpdb->postmeta})
				// are interpolated; every user value goes through %s placeholders.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return $wpdb->prepare(
					" AND ( {$wpdb->posts}.post_title LIKE %s OR {$wpdb->posts}.post_title LIKE %s OR {$wpdb->posts}.ID IN (
						SELECT post_id FROM {$wpdb->postmeta}
						WHERE meta_key = '_seopress_redirections_value' AND meta_value LIKE %s
					) ) ",
					$search_like,
					$escaped_like,
					$search_like
				);
			};

			add_filter( 'posts_search', $search_filter, 10, 2 );
		}

		// Single ID.
		if ( ! empty( $id ) ) {
			$args['p'] = (int) $id;
		}

		// Meta query — shared with processGetCategories so the per-category
		// counts use exactly the same predicates as the visible list.
		$meta_query = $this->build_filters_meta_query( $view, $enabled, $type );

		// Sort clause with LEFT JOIN (EXISTS OR NOT EXISTS) so posts missing the
		// sorted meta are still returned. The OR + NOT EXISTS forces WP to
		// convert the EXISTS branch's INNER JOIN to LEFT JOIN. The EXISTS leaf
		// must itself be named so WP_Query::parse_orderby() can resolve the
		// alias — only leaf clauses (not relation groups) end up in
		// WP_Meta_Query::get_clauses().
		if ( null !== $sort_clause_config ) {
			$meta_query[] = array(
				'relation'    => 'OR',
				'sort_clause' => array(
					'key'     => $sort_clause_config['key'],
					'compare' => 'EXISTS',
					'type'    => $sort_clause_config['type'],
				),
				array(
					'key'     => $sort_clause_config['key'],
					'compare' => 'NOT EXISTS',
				),
			);

			$args['orderby'] = array(
				'sort_clause' => $order,
				'date'        => $order,
			);
		}

		if ( ! empty( $meta_query ) ) {
			$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		// Category (taxonomy) filter.
		if ( ! empty( $category ) ) {
			$args['tax_query'] = array(
				array(
					'taxonomy' => 'seopress_404_cat',
					'field'    => 'term_id',
					'terms'    => (int) $category,
				),
			);
		}

		$query = new \WP_Query( $args );

		if ( null !== $search_filter ) {
			remove_filter( 'posts_search', $search_filter, 10 );
		}

		$items = array();

		foreach ( $query->posts as $post ) {
			$items[] = $this->build_redirection_data( $post );
		}

		return new \WP_REST_Response(
			array(
				'data'       => $items,
				'total'      => $query->found_posts,
				'totalPages' => $query->max_num_pages,
			)
		);
	}

	/**
	 * GET /seopress/v1/redirections/{id} — Get one.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function processGet( \WP_REST_Request $request ) {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );

		if ( ! $post || 'seopress_404' !== $post->post_type ) {
			return new \WP_Error(
				'not_found',
				__( 'Redirection not found.', 'wp-seopress-pro' ),
				array( 'status' => 404 )
			);
		}

		return new \WP_REST_Response( $this->build_redirection_data( $post ) );
	}

	/**
	 * Cast the boolean fields of a create, update or validate request to booleans.
	 *
	 * These routes declare no argument schema, so a client sending `"false"`
	 * had it read as true: the redirection was created enabled, or in regex
	 * mode. The create and update abilities call them too, and core only casts
	 * ability input to its schema types over REST from WordPress 7.1, not on a
	 * direct `execute()` call such as the MCP server's.
	 *
	 * @param mixed $params The request params.
	 *
	 * @return mixed
	 */
	private function sanitize_boolean_params( $params ) {
		if ( ! is_array( $params ) ) {
			return $params;
		}

		foreach ( array( 'enabled', 'enabledRegex' ) as $key ) {
			if ( isset( $params[ $key ] ) ) {
				$params[ $key ] = rest_sanitize_boolean( $params[ $key ] );
			}
		}

		return $params;
	}

	/**
	 * Sanitize and apply redirection fields to a post.
	 *
	 * @param int   $post_id The post ID.
	 * @param array $params  The request params.
	 *
	 * @return void
	 */
	private function save_redirection_fields( $post_id, $params ) {
		if ( isset( $params['destination'] ) ) {
			update_post_meta( $post_id, '_seopress_redirections_value', esc_url_raw( $params['destination'] ) );
		}
		if ( isset( $params['type'] ) ) {
			$type = (string) $params['type'];
			if ( in_array( $type, $this->get_valid_types(), true ) ) {
				update_post_meta( $post_id, '_seopress_redirections_type', $type );
			}
		}
		if ( isset( $params['enabled'] ) ) {
			if ( $params['enabled'] ) {
				update_post_meta( $post_id, '_seopress_redirections_enabled', 'yes' );
			} else {
				delete_post_meta( $post_id, '_seopress_redirections_enabled' );
			}
		}
		if ( isset( $params['enabledRegex'] ) ) {
			if ( $params['enabledRegex'] ) {
				update_post_meta( $post_id, '_seopress_redirections_enabled_regex', 'yes' );
			} else {
				delete_post_meta( $post_id, '_seopress_redirections_enabled_regex' );
			}
		}
		if ( isset( $params['param'] ) ) {
			$param = sanitize_text_field( $params['param'] );
			if ( in_array( $param, array( 'exact_match', 'without_param', 'with_ignored_param' ), true ) ) {
				update_post_meta( $post_id, '_seopress_redirections_param', $param );
			}
		}
		if ( isset( $params['loggedStatus'] ) ) {
			$status = sanitize_text_field( $params['loggedStatus'] );
			if ( in_array( $status, array( 'both', 'only_logged_in', 'only_not_logged_in' ), true ) ) {
				update_post_meta( $post_id, '_seopress_redirections_logged_status', $status );
			}
		}
		if ( isset( $params['categoryIds'] ) && is_array( $params['categoryIds'] ) ) {
			$ids = array_map( 'absint', $params['categoryIds'] );
			$ids = array_filter( $ids );
			wp_set_post_terms( $post_id, $ids, 'seopress_404_cat' );
		}
	}

	/**
	 * Normalize an origin (strip domain, leading slash, anchors).
	 *
	 * In regex mode none of that applies. A pattern is not a path: `#` is a
	 * comment delimiter, `?` and `//` confuse wp_parse_url(), and the leading
	 * `/` is a meaningful anchor. Stripping it turns `/it(/(.*))?$` into
	 * `it(/(.*))?$`, and since the matcher wraps the stored pattern in `/…/i`
	 * without anchoring it, that then matches every URL merely *containing*
	 * "it": /credit, /produits/kit, /about-it. The redirection silently
	 * swallows most of the site. So regex patterns are stored verbatim, with
	 * only the hardening below applied.
	 *
	 * @param string $origin   Raw origin input.
	 * @param bool   $is_regex Whether the origin is a regular expression.
	 *
	 * @return string
	 */
	private function normalize_origin( $origin, $is_regex = false ) {
		$origin = trim( (string) $origin );

		if ( ! $is_regex ) {
			// Strip anchor.
			$pos = strpos( $origin, '#' );
			if ( false !== $pos ) {
				$origin = substr( $origin, 0, $pos );
			}
			// Strip the domain if a full URL was pasted, and trim the leading
			// slash for consistency with legacy storage.
			//
			// Not through wp_parse_url(): the value is decoded here, and
			// parse_url() replaces every C1 byte with an underscore. The result
			// is invalid UTF-8, so wp_check_invalid_utf8() below reduced it to
			// an empty string and the redirection was created with no origin at
			// all — silently, with a 201 and an `(empty)` row in the list.
			// Pasting the URL of any page whose slug is not ASCII was enough.
			$raw_origin = $origin;
			$origin     = seopress_pro_redirection_origin_path( $origin );
			// Keep an explicit homepage distinct from invalid or blank origins.
			if ( '' === trim( seopress_pro_strip_home_path( $origin ), '/' ) && ( '' !== $origin || '/' === $raw_origin || wp_parse_url( $raw_origin, PHP_URL_HOST ) ) ) {
				$origin = '/';
			}
		}

		// Do NOT use sanitize_text_field() here: it runs _sanitize_text_fields(),
		// which strips every %XX sequence and destroys percent-encoded UTF-8
		// paths (e.g. /%C3%BCber-uns → ber-uns). esc_url_raw() is also unsuitable
		// because it percent-encodes / strips regex metacharacters ([]{}\^),
		// which would silently break regex-mode redirections that also pass
		// through this method. Instead, apply the same hardening as
		// sanitize_text_field() *except* the %XX-stripping loop: drop invalid
		// UTF-8, strip HTML tags, and collapse whitespace/control characters.
		// This preserves %XX, raw UTF-8 and regex patterns alike. post_title is
		// additionally KSES-filtered by core on save, and every read path
		// escapes at output, so removing the %XX loop does not widen exposure.
		//
		// The `<` of a named group or a lookbehind is not HTML, so a pattern has
		// its own sanitizer, which seopress_keep_regex_origin() also applies.
		if ( $is_regex ) {
			$origin = seopress_pro_sanitize_regex_origin( $origin );
		} else {
			$origin = wp_check_invalid_utf8( $origin );
			$origin = wp_strip_all_tags( $origin );
		}
		$origin = preg_replace( '/[\r\n\t ]+/', ' ', $origin );
		return trim( $origin );
	}

	/**
	 * POST /seopress/v1/redirections — Create a new redirection.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function processCreate( \WP_REST_Request $request ) {
		$params = $this->sanitize_boolean_params( $request->get_json_params() );

		if ( empty( $params['origin'] ) ) {
			return new \WP_Error(
				'missing_parameters',
				__( 'Origin URL is required.', 'wp-seopress-pro' ),
				array( 'status' => 400 )
			);
		}

		$is_regex = ! empty( $params['enabledRegex'] );
		$origin   = $this->normalize_origin( $params['origin'], $is_regex );

		// The 404 log and the redirections share one row per origin: the 404
		// logger and the front-end matcher both look a URL up by title and use
		// the first row they find. When the origin is already logged as a 404,
		// that row becomes the redirection, the same way "Convert to redirect"
		// does from the 404 errors tab, and keeps its hit count.
		$post_id = $is_regex ? 0 : $this->find_logged_404( $origin );
		$code    = 'converted';

		if ( $post_id ) {
			// The logger may have stored the row under another author, and
			// `publish_redirections` alone does not allow editing it.
			if ( ! current_user_can( 'edit_redirection', $post_id ) ) {
				return new \WP_Error(
					'rest_cannot_edit',
					__( 'This URL is in the 404 errors log and you are not allowed to edit that entry.', 'wp-seopress-pro' ),
					array( 'status' => rest_authorization_required_code() )
				);
			}

			$result = $this->start_redirection_from_404( $post_id );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		} else {
			$code    = 'created';
			$post_id = wp_insert_post(
				array(
					// wp_insert_post() expects slashed data and unslashes it, which
					// eats every backslash in a regex: `\d{4}` would be stored as
					// `d{4}` and `\.html$` as `.html$`, silently widening the match.
					'post_title'             => wp_slash( $origin ),
					'post_type'              => 'seopress_404',
					'post_status'            => 'publish',
					// For seopress_keep_regex_origin(): the meta is saved below.
					'seopress_enabled_regex' => $is_regex,
				),
				true
			);

			if ( is_wp_error( $post_id ) ) {
				return $post_id;
			}
		}

		// Default enabled = true on create unless explicitly set.
		if ( ! isset( $params['enabled'] ) ) {
			$params['enabled'] = true;
		}
		// Default type = 301 on create.
		if ( ! isset( $params['type'] ) ) {
			$params['type'] = '301';
		}
		// Default Query Parameters mode for new redirects: respect the global
		// option (set in SEO PRO > 404 / Redirections), falling back to
		// 'exact_match' for backward compatibility. Only applied when the
		// client didn't send an explicit value, so the React editor's choice
		// always wins.
		if ( ! isset( $params['param'] ) && function_exists( 'seopress_pro_get_service' ) ) {
			$params['param'] = seopress_pro_get_service( 'OptionPro' )->get404DefaultParam();
		}

		$this->save_redirection_fields( $post_id, $params );

		$this->dismiss_matching_slug_change_notices( $origin );

		return new \WP_REST_Response(
			array(
				'code' => $code,
				'id'   => $post_id,
				'data' => $this->build_redirection_data( get_post( $post_id ) ),
			),
			'created' === $code ? 201 : 200
		);
	}

	/**
	 * Find the logged 404 error recorded for an origin.
	 *
	 * A logged 404 is a `seopress_404` row without a redirection type. The 404
	 * logger only ever publishes them.
	 *
	 * The logger stores `$wp->request`, which never ends with a slash, and
	 * escapes it with htmlspecialchars(). The front-end matcher tries both
	 * trailing-slash shapes and compares unescaped values, so `dashboard/` and
	 * `a&b` serve the URLs logged as `dashboard` and `a&amp;b`. Each origin is
	 * looked up under all of those shapes, the typed one first.
	 *
	 * @param string $origin     Normalized origin.
	 * @param int    $exclude_id Row to leave out, the one being edited.
	 *
	 * @return int The row ID, or 0 when the origin is not in the 404 log.
	 */
	private function find_logged_404( $origin, $exclude_id = 0 ) {
		foreach ( $this->logged_404_titles( $origin ) as $title ) {
			$ids = get_posts(
				array(
					'post_type'      => 'seopress_404',
					'post_status'    => 'publish',
					// WP_Query unslashes it.
					'title'          => wp_slash( $title ),
					'posts_per_page' => 1,
					'post__not_in'   => $exclude_id ? array( $exclude_id ) : array(),
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the title clause already narrows the lookup to a row or two.
						array(
							'key'     => '_seopress_redirections_type',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);

			if ( ! empty( $ids ) ) {
				return (int) $ids[0];
			}
		}

		return 0;
	}

	/**
	 * The titles the 404 logger may have stored for an origin.
	 *
	 * @param string $origin Normalized origin.
	 *
	 * @return string[] The origin first, then its other shapes.
	 */
	private function logged_404_titles( $origin ) {
		$origin = (string) $origin;

		// WP_Query drops an empty (or whitespace-only) title clause and would
		// answer with the first logged 404 of the site. The root is never
		// logged either: `$wp->request` is empty there.
		if ( '' === trim( $origin, " \t\n\r\0\x0B/" ) ) {
			return array();
		}

		$shapes = array( $origin );

		// Only the path is flipped: a query string keeps its place.
		$separator = strpos( $origin, '?' );
		$path      = false === $separator ? $origin : substr( $origin, 0, $separator );
		$query     = false === $separator ? '' : substr( $origin, $separator );
		$flipped   = '/' === substr( $path, -1 ) ? rtrim( $path, '/' ) : $path . '/';

		if ( '' !== trim( $flipped, '/' ) ) {
			$shapes[] = $flipped . $query;
		}

		foreach ( $shapes as $shape ) {
			$shapes[] = htmlspecialchars( $shape, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );
		}

		return array_values( array_unique( $shapes ) );
	}

	/**
	 * The origin a redirection should store to replace a logged 404.
	 *
	 * The 404 logger finds its row again by exact title: it looks up the
	 * escaped request without a trailing slash and compares the title it gets
	 * back case-sensitively. Renaming the row to `dashboard/` or `Dashboard`
	 * made the logger insert a new `dashboard` row whenever the redirection
	 * did not answer (disabled, logged-in status, exact match with
	 * parameters), so the URL had two rows again. The logged title is kept,
	 * since the matcher serves both trailing-slash shapes and ignores case.
	 *
	 * It is unescaped, though, see seopress_pro_unescape_logged_404().
	 *
	 * @param int $logged_id Logged 404 row.
	 *
	 * @return string
	 */
	private function logged_404_origin( $logged_id ) {
		return seopress_pro_unescape_logged_404( get_post_field( 'post_title', $logged_id, 'raw' ) );
	}

	/**
	 * Turn a logged 404 into the redirection the user is creating.
	 *
	 * The row keeps its logged title, see logged_404_origin(). It takes the
	 * current date, so the new redirection sorts and reads as created now
	 * rather than when the URL first returned a 404.
	 *
	 * @param int $post_id Logged 404 row.
	 *
	 * @return int|\WP_Error The row ID, or why it could not be written.
	 */
	private function start_redirection_from_404( $post_id ) {
		return wp_update_post(
			array(
				'ID'            => $post_id,
				'post_title'    => wp_slash( $this->logged_404_origin( $post_id ) ),
				'post_date'     => current_time( 'mysql' ),
				'post_date_gmt' => current_time( 'mysql', true ),
			),
			true
		);
	}

	/**
	 * Fold a logged 404 into the redirection that now serves its URL.
	 *
	 * Editing a redirection onto a URL from the 404 log left two rows with one
	 * origin. Both the matcher and the logger take the first row they find, so
	 * while the redirection was disabled the hits went to either row. The
	 * redirection takes over the hit count, the last hit and the logged title
	 * (see logged_404_origin()), and the logged 404 is removed, as creating the
	 * redirection would have done.
	 *
	 * @param int $redirection_id Redirection row.
	 * @param int $logged_id      Logged 404 row.
	 *
	 * @return void
	 */
	private function absorb_logged_404( $redirection_id, $logged_id ) {
		$title = $this->logged_404_origin( $logged_id );

		if ( get_post_field( 'post_title', $redirection_id, 'raw' ) !== $title ) {
			wp_update_post(
				array(
					'ID'                     => $redirection_id,
					'post_title'             => wp_slash( $title ),
					// Only a plain origin is ever matched against the 404 log.
					'seopress_enabled_regex' => false,
				)
			);
		}

		$hits = (int) get_post_meta( $redirection_id, 'seopress_404_count', true )
			+ (int) get_post_meta( $logged_id, 'seopress_404_count', true );

		if ( $hits > 0 ) {
			update_post_meta( $redirection_id, 'seopress_404_count', $hits );
		}

		$last_hit = (int) get_post_meta( $logged_id, '_seopress_404_redirect_date_request', true );

		if ( $last_hit > (int) get_post_meta( $redirection_id, '_seopress_404_redirect_date_request', true ) ) {
			update_post_meta( $redirection_id, '_seopress_404_redirect_date_request', $last_hit );
		}

		wp_delete_post( $logged_id, true );
	}

	/**
	 * Remove any pending "we detected a slug change / deletion" admin notice
	 * whose before_url matches the origin of a redirection that was just
	 * created. The user has now done what the notice was suggesting.
	 *
	 * Match is tolerant: leading/trailing slashes are stripped and the
	 * comparison is case-insensitive.
	 *
	 * @param string $origin Normalized origin of the new redirection.
	 * @return void
	 */
	private function dismiss_matching_slug_change_notices( $origin ) {
		if ( ! function_exists( 'seopress_get_option_post_need_redirects' ) || ! function_exists( 'seopress_remove_notification_for_redirect' ) ) {
			return;
		}

		$notices = seopress_get_option_post_need_redirects();
		if ( ! is_array( $notices ) || empty( $notices ) ) {
			return;
		}

		$needle = strtolower( trim( (string) $origin, '/' ) );
		if ( '' === $needle ) {
			return;
		}

		foreach ( $notices as $notice ) {
			if ( ! isset( $notice['before_url'], $notice['id'] ) ) {
				continue;
			}
			if ( strtolower( trim( (string) $notice['before_url'], '/' ) ) === $needle ) {
				seopress_remove_notification_for_redirect( $notice['id'] );
			}
		}
	}

	/**
	 * PUT /seopress/v1/redirections/{id} — Update a redirection.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function processUpdate( \WP_REST_Request $request ) {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );

		if ( ! $post || 'seopress_404' !== $post->post_type ) {
			return new \WP_Error(
				'not_found',
				__( 'Redirection not found.', 'wp-seopress-pro' ),
				array( 'status' => 404 )
			);
		}

		$params    = $this->sanitize_boolean_params( $request->get_json_params() );
		$logged_id = 0;
		$was_404   = '' === (string) get_post_meta( $id, '_seopress_redirections_type', true );

		if ( isset( $params['origin'] ) ) {
			// A partial update may change the origin without resending the mode,
			// so fall back to what is already stored rather than assuming plain.
			$is_regex = isset( $params['enabledRegex'] )
				? ! empty( $params['enabledRegex'] )
				: 'yes' === get_post_meta( $id, '_seopress_redirections_enabled_regex', true );

			$origin = $this->normalize_origin( $params['origin'], $is_regex );

			// Checked before anything is written, so a refusal changes nothing.
			$logged_id = $is_regex ? 0 : $this->find_logged_404( $origin, $id );

			if ( $logged_id && ! current_user_can( 'delete_redirection', $logged_id ) ) {
				return new \WP_Error(
					'rest_cannot_delete',
					__( 'This URL is in the 404 errors log and you are not allowed to delete that entry.', 'wp-seopress-pro' ),
					array( 'status' => rest_authorization_required_code() )
				);
			}

			$result = wp_update_post(
				array(
					'ID'                     => $id,
					'post_title'             => wp_slash( $origin ),
					// Not a post field: seopress_filter_post_title() reads it to
					// know which mode this write is in. That filter runs on every
					// update and would otherwise re-normalize the pattern we just
					// took care to keep verbatim, and the regex meta it falls back
					// on is only saved further down, so it still holds the previous
					// mode when the editor flips the toggle and the origin at once.
					'seopress_enabled_regex' => $is_regex,
				),
				true
			);

			// Nothing else is stored: a logged 404 given a type under its
			// escaped title would be a redirection that never answers.
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$this->save_redirection_fields( $id, $params );

		$is_redirection = '' !== (string) get_post_meta( $id, '_seopress_redirections_type', true );

		// "Convert to redirect" from the 404 errors tab: the redirection is
		// created now, not when the URL first returned a 404.
		if ( $was_404 && $is_redirection ) {
			wp_update_post(
				array(
					'ID'            => $id,
					'post_date'     => current_time( 'mysql' ),
					'post_date_gmt' => current_time( 'mysql', true ),
				)
			);
		}

		if ( $logged_id && $is_redirection ) {
			$this->absorb_logged_404( $id, $logged_id );
		}

		return new \WP_REST_Response(
			array(
				'code' => 'updated',
				'data' => $this->build_redirection_data( get_post( $id ) ),
			)
		);
	}

	/**
	 * DELETE /seopress/v1/redirections/{id} — Delete a redirection.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function processDelete( \WP_REST_Request $request ) {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );

		if ( ! $post || 'seopress_404' !== $post->post_type ) {
			return new \WP_Error(
				'not_found',
				__( 'Redirection not found.', 'wp-seopress-pro' ),
				array( 'status' => 404 )
			);
		}

		wp_delete_post( $id, true );

		return new \WP_REST_Response(
			array(
				'code' => 'deleted',
				'id'   => $id,
			)
		);
	}

	/**
	 * POST /seopress/v1/redirections/validate — Validate a redirection draft.
	 *
	 * Performs server-side checks:
	 * - Duplicate origin: another redirection already uses this origin
	 * - Redirect chain: destination matches the origin of another redirection
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function processValidate( \WP_REST_Request $request ) {
		$params      = $this->sanitize_boolean_params( $request->get_json_params() );
		$origin      = isset( $params['origin'] ) ? $this->normalize_origin( $params['origin'], ! empty( $params['enabledRegex'] ) ) : '';
		$destination = isset( $params['destination'] ) ? (string) $params['destination'] : '';
		$exclude_id  = isset( $params['id'] ) ? absint( $params['id'] ) : 0;

		$result = array(
			'duplicate' => null,
			'logged404' => null,
			'chain'     => null,
		);

		// Duplicate origin check.
		if ( ! empty( $origin ) ) {
			// Only entries with a redirection type are redirections. A row without
			// one is a 404 the logger recorded: the Redirects tab hides it, so
			// reporting it as "a redirection with this origin already exists"
			// blocked the user with a match they could not find in the list.
			$existing = get_posts(
				array(
					'post_type'      => 'seopress_404',
					'post_status'    => 'any',
					// Slashed: WP_Query unslashes it, so a pattern holding a
					// backslash was never found.
					'title'          => wp_slash( $origin ),
					'posts_per_page' => 1,
					'post__not_in'   => $exclude_id ? array( $exclude_id ) : array(),
					'fields'         => 'ids',
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the title clause already narrows the lookup to a row or two.
						array(
							'key'     => '_seopress_redirections_type',
							'compare' => 'EXISTS',
						),
					),
				)
			);

			if ( ! empty( $existing ) ) {
				$dup_id              = $existing[0];
				$result['duplicate'] = array(
					'id'    => $dup_id,
					// Raw: the notice prints it as text, and get_the_title()
					// turns `l'offre` into `l&#8217;offre`.
					'title' => get_post_field( 'post_title', $dup_id, 'raw' ),
				);
			} else {
				// A pattern is not a URL the logger could have recorded.
				$logged_id = empty( $params['enabledRegex'] ) ? $this->find_logged_404( $origin, $exclude_id ) : 0;

				if ( $logged_id ) {
					$result['logged404'] = array(
						'id'    => $logged_id,
						// The URL that was requested, as the list shows it.
						'title' => $this->logged_404_origin( $logged_id ),
						'count' => (int) get_post_meta( $logged_id, 'seopress_404_count', true ),
					);
				}
			}
		}

		// Redirect chain check: destination is the origin of another redirection.
		if ( ! empty( $destination ) ) {
			// `trim()` matters as much as `ltrim()`: `WP_Query::parse_query()` trims
			// `title` before `get_posts()` tests it, so a path made only of whitespace
			// reaches the query as an empty string exactly like "/" does. A trailing
			// space in a pasted destination is enough.
			$dest_path = trim( ltrim( (string) wp_parse_url( $destination, PHP_URL_PATH ), '/' ) );

			// A destination pointing at the site root leaves no path to match on. The
			// check has to happen after the leading slash is stripped, because "/" is
			// truthy but becomes an empty string, and WP_Query answers an empty title
			// clause by dropping it and returning the first redirection it finds.
			if ( '' !== $dest_path ) {
				$chain_post = get_posts(
					array(
						'post_type'      => 'seopress_404',
						'post_status'    => 'any',
						'title'          => $dest_path,
						'posts_per_page' => 1,
						'post__not_in'   => $exclude_id ? array( $exclude_id ) : array(),
						'fields'         => 'ids',
					)
				);

				if ( ! empty( $chain_post ) ) {
					$chain_id          = $chain_post[0];
					$chain_destination = get_post_meta( $chain_id, '_seopress_redirections_value', true );

					if ( ! empty( $chain_destination ) ) {
						$result['chain'] = array(
							'id'          => $chain_id,
							'origin'      => $dest_path,
							'destination' => $chain_destination,
						);
					}
				}
			}
		}

		return new \WP_REST_Response( $result );
	}

	/**
	 * POST /seopress/v1/redirections/test — Test a URL against existing redirections.
	 *
	 * Finds the first matching redirection (exact or regex) and follows the chain
	 * up to 5 hops to surface infinite loops.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function processTest( \WP_REST_Request $request ) {
		$input_url = (string) $request->get_param( 'url' );
		$path      = $this->normalize_origin( $input_url );

		$result = $this->resolve_redirection_chain( $path, array() );

		return new \WP_REST_Response( $result );
	}

	/** Allow authors to check their own content without exposing redirect records. */
	public function permission_post_conflict( \WP_REST_Request $request ) {
		$post = get_post( (int) $request->get_param( 'post_id' ) );
		return $post && is_post_type_viewable( $post->post_type ) && current_user_can( 'edit_post', $post->ID );
	}

	/** Check the first matching rule, without making any HTTP request. */
	public function process_post_conflict( \WP_REST_Request $request ) {
		if ( ! $this->permission_post_conflict( $request ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot edit this post.', 'wp-seopress-pro' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$match = null;
		if ( '1' === seopress_get_toggle_option( '404' ) ) {
			$match = $this->find_matching_redirection( $this->normalize_origin( (string) $request->get_param( 'url' ) ) );
		}
		$conflict = $match && ( in_array( $match['type'], array( '410', '451' ), true )
			|| ( in_array( $match['type'], array( '301', '302', '307' ), true ) && '' !== trim( $match['destination'] ) ) );
		return new \WP_REST_Response( array( 'conflict' => (bool) $conflict ) );
	}

	/**
	 * Find a matching redirection for a given path, following redirect chains.
	 *
	 * @param string $path      Normalized path (no leading slash, no anchor).
	 * @param array  $visited   Already-visited redirection IDs (loop protection).
	 *
	 * @return array { matched: bool, hops: array, loop: bool }
	 */
	private function resolve_redirection_chain( $path, $visited = array() ) {
		$hops    = array();
		$loop    = false;
		$hop     = 0;
		$max     = 5;
		$current = $path;

		while ( $hop < $max ) {
			$match = $this->find_matching_redirection( $current );
			if ( ! $match ) {
				break;
			}
			if ( in_array( (int) $match['id'], $visited, true ) ) {
				$loop   = true;
				$hops[] = $match;
				break;
			}
			$visited[] = (int) $match['id'];
			$hops[]    = $match;

			if ( in_array( $match['type'], array( '410', '451' ), true ) ) {
				break;
			}

			// Continue the chain with the destination.
			$destination = $match['destination'];
			if ( empty( $destination ) ) {
				break;
			}
			$current = $this->normalize_origin( $destination );
			++$hop;
		}

		return array(
			'matched' => ! empty( $hops ),
			'hops'    => $hops,
			'loop'    => $loop,
			'input'   => $path,
		);
	}

	/**
	 * Most redirections the scanner follows from one origin before it stops.
	 *
	 * Browsers give up after about 20 redirects, and a chain is already worth
	 * fixing at two, so ten is enough to report a chain without letting one
	 * pathological entry slow the whole batch down.
	 */
	const SCAN_MAX_HOPS = 10;

	/**
	 * Most redirections one fix request accepts.
	 *
	 * Each one is followed again before it changes. The screen sends 25 at a time.
	 */
	const SCAN_FIX_MAX_IDS = 100;

	/**
	 * Matches already looked up during the current request, keyed by path.
	 *
	 * Many chains share their tail, so the same destination is resolved again
	 * and again within a batch.
	 *
	 * @var array
	 */
	private $scan_matches = array();

	/**
	 * Enabled regex redirections, read once per scan request. Null outside a scan.
	 *
	 * @var \WP_Post[]|null
	 */
	private $scan_regex_rules = null;

	/**
	 * Keys of the enabled origins, read once per scan request. Null outside a scan.
	 *
	 * @var array<string, true>|null
	 */
	private $scan_origins = null;

	/**
	 * GET /seopress/v1/redirections/scan: report redirect chains and loops.
	 *
	 * Follows every enabled 301, 302 and 307 redirection with a plain origin, one
	 * page at a time, and reports those whose destination is itself redirected.
	 * The screen calls it page after page, so a site with thousands of
	 * redirections is scanned without one request running into a timeout.
	 *
	 * Regex origins are not scanned as a starting point: they stand for a set of
	 * URLs, not one. They are still followed when a destination matches them,
	 * exactly as the front end would.
	 *
	 * @since 10.5.0
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function processScan( \WP_REST_Request $request ) {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( 200, max( 1, (int) $request->get_param( 'per_page' ) ) );

		$this->begin_scan();

		$query = new \WP_Query(
			array(
				'post_type'      => 'seopress_404',
				'post_status'    => 'publish',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => '_seopress_redirections_enabled',
						'value' => 'yes',
					),
					array(
						'key'     => '_seopress_redirections_type',
						'value'   => array( '301', '302', '307' ),
						'compare' => 'IN',
					),
				),
			)
		);

		$issues = array();
		foreach ( $query->posts as $post ) {
			$issue = $this->scan_redirection( $post );
			if ( null !== $issue ) {
				$issues[] = $issue;
			}
		}

		$this->end_scan();

		return new \WP_REST_Response(
			array(
				'issues'      => $issues,
				'page'        => $page,
				'total'       => (int) $query->found_posts,
				'total_pages' => (int) $query->max_num_pages,
			)
		);
	}

	/**
	 * POST /seopress/v1/redirections/scan/fix: point chains at their final URL.
	 *
	 * Each redirection is scanned again before it is changed, so a stale report
	 * in the browser can never write a destination the chain no longer leads
	 * to. Only chains the scanner flags as fixable are changed: loops, chains
	 * ending in a 410 or 451, chains through a temporary redirection or through
	 * one restricted to logged in or logged out visitors, chains too long to
	 * follow, and final URLs relative to the page they are reached from are left
	 * alone.
	 *
	 * @since 10.5.0
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function processScanFix( \WP_REST_Request $request ) {
		$fixed   = array();
		$skipped = array();

		$this->begin_scan();

		foreach ( (array) $request->get_param( 'ids' ) as $id ) {
			$post = get_post( $id );
			if ( ! $post || 'seopress_404' !== $post->post_type || ! current_user_can( 'edit_redirection', $id ) ) {
				$skipped[] = (int) $id;
				continue;
			}

			$issue = $this->scan_redirection( $post );
			if ( null === $issue || ! $issue['fixable'] ) {
				$skipped[] = (int) $id;
				continue;
			}

			update_post_meta( $id, '_seopress_redirections_value', esc_url_raw( $issue['suggested_destination'] ) );
			$fixed[] = array(
				'id'          => (int) $id,
				'destination' => get_post_meta( $id, '_seopress_redirections_value', true ),
			);

			// Later chains must not reuse this redirection's old destination.
			// Every other lookup is still valid, and many chains share their tail.
			$this->scan_matches = array_filter(
				$this->scan_matches,
				static function ( $match ) use ( $id ) {
					return null === $match || (int) $id !== (int) $match['id'];
				}
			);
		}

		$this->end_scan();

		return new \WP_REST_Response(
			array(
				'fixed'   => $fixed,
				'skipped' => $skipped,
			)
		);
	}

	/**
	 * Read what every lookup of this scan request needs, once.
	 *
	 * @since 10.5.0
	 *
	 * @return void
	 */
	private function begin_scan() {
		// The controller outlives a request under WP-CLI or a persistent object.
		$this->scan_matches     = array();
		$this->scan_regex_rules = $this->get_enabled_regex_rules();
		$this->scan_origins     = $this->get_enabled_origin_keys();
	}

	/**
	 * Let the other callers of the matcher read the current rows again.
	 *
	 * @since 10.5.0
	 *
	 * @return void
	 */
	private function end_scan() {
		$this->scan_matches     = array();
		$this->scan_regex_rules = null;
		$this->scan_origins     = null;
	}

	/**
	 * Follow one redirection and describe the chain or loop it starts, if any.
	 *
	 * @since 10.5.0
	 *
	 * @param \WP_Post $post Redirection post.
	 *
	 * @return array|null The issue, or null when the redirection reaches its
	 *                    destination in one hop or cannot be scanned.
	 */
	private function scan_redirection( $post ) {
		$id          = (int) $post->ID;
		$type        = (string) get_post_meta( $id, '_seopress_redirections_type', true );
		$destination = (string) get_post_meta( $id, '_seopress_redirections_value', true );

		if ( 'publish' !== $post->post_status
			|| '' === trim( (string) $post->post_title )
			|| 'yes' !== get_post_meta( $id, '_seopress_redirections_enabled', true )
			|| 'yes' === get_post_meta( $id, '_seopress_redirections_enabled_regex', true )
			|| ! in_array( $type, array( '301', '302', '307' ), true )
			|| '' === trim( $destination ) ) {
			return null;
		}

		$hops      = array(
			array(
				'id'            => $id,
				'origin'        => $post->post_title,
				'destination'   => $destination,
				'type'          => $type,
				'logged_status' => $this->get_logged_status( $id ),
			),
		);
		$visited   = array( (string) $id );
		$status    = 'chain';
		$truncated = false;
		$current   = $destination;

		while ( '' !== trim( $current ) && $this->is_internal_url( $current ) ) {
			$path  = $this->normalize_origin( $current );
			$match = $this->find_scan_match( $path );
			if ( null === $match ) {
				break;
			}
			// The front end only redirects when there is somewhere to go, so
			// the visitor stays on this URL and the chain ends here.
			if ( '' === trim( (string) $match['replaced'] ) && ! in_array( $match['type'], array( '410', '451' ), true ) ) {
				break;
			}
			// A regex rule stands for many URLs, so firing twice is no loop as
			// long as the URL is a new one. An ever-growing URL stops on the
			// hop limit.
			$visit = (string) $match['id'] . ( $match['regex'] ? '|' . rawurldecode( trim( $path, '/' ) ) : '' );
			if ( in_array( $visit, $visited, true ) ) {
				$status = ( 1 === count( $hops ) ) ? 'self' : 'loop';
				break;
			}
			if ( count( $hops ) >= self::SCAN_MAX_HOPS ) {
				$truncated = true;
				break;
			}

			$visited[] = $visit;
			$hops[]    = array(
				'id'            => (int) $match['id'],
				'origin'        => $match['origin'],
				'destination'   => (string) $match['replaced'],
				'type'          => (string) $match['type'],
				'logged_status' => $match['logged_status'],
			);

			if ( in_array( $match['type'], array( '410', '451' ), true ) ) {
				break;
			}
			$current = (string) $match['replaced'];
		}

		if ( 'chain' === $status && 1 === count( $hops ) ) {
			return null;
		}

		$last       = $hops[ count( $hops ) - 1 ];
		$final_type = $last['type'];
		$final_url  = ( 'chain' === $status && ! $truncated && ! in_array( $final_type, array( '410', '451' ), true ) ) ? $last['destination'] : '';

		// A relative URL is resolved against the page it is reached from, so it
		// would lead somewhere else once it is stored on the first redirection.
		$fixable = 1 === preg_match( '#^(/|[a-z][a-z0-9+.\-]*:)#i', trim( $final_url ) );
		foreach ( array_slice( $hops, 1 ) as $hop ) {
			// The chain only exists for part of the visitors, so collapsing it
			// would change where the others land. A temporary hop can change
			// its destination at any time, and the first redirection keeps its
			// own type, so collapsing it could make a temporary step permanent.
			if ( 'both' !== $hop['logged_status'] || '301' !== $hop['type'] ) {
				$fixable = false;
			}
		}

		return array(
			'id'                    => $id,
			'origin'                => $post->post_title,
			'destination'           => $destination,
			'type'                  => $type,
			'hits'                  => (int) get_post_meta( $id, 'seopress_404_count', true ),
			'status'                => $status,
			'hops'                  => count( $hops ),
			'chain'                 => $hops,
			'final_url'             => $final_url,
			'final_type'            => $final_type,
			'truncated'             => $truncated,
			'fixable'               => $fixable,
			'suggested_destination' => $fixable ? $final_url : '',
		);
	}

	/**
	 * Find the redirection a path triggers, remembered for the current scan.
	 *
	 * @param string $path Normalized path.
	 *
	 * @return array|null
	 */
	private function find_scan_match( $path ) {
		if ( ! array_key_exists( $path, $this->scan_matches ) ) {
			$this->scan_matches[ $path ] = '' === $path ? null : $this->find_matching_redirection( $path );
		}

		return $this->scan_matches[ $path ];
	}

	/**
	 * Whether a destination is served by this site.
	 *
	 * Only those can be redirected again by SEOPress. `normalize_origin()` keeps
	 * the path of any URL whatever its host, so following an external
	 * destination through it would report a chain to another website whenever
	 * its path happened to match a local origin.
	 *
	 * @param string $url Destination URL or path.
	 *
	 * @return bool
	 */
	private function is_internal_url( $url ) {
		$url = trim( (string) $url );

		if ( preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $url ) && ! preg_match( '#^https?://#i', $url ) ) {
			// mailto:, tel: and other schemes never reach WordPress.
			return false;
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( empty( $host ) ) {
			return true;
		}

		return 0 === strcasecmp( $host, (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Every enabled regex redirection, session-scoped ones included.
	 *
	 * @since 10.5.0
	 *
	 * @return \WP_Post[]
	 */
	private function get_enabled_regex_rules() {
		return get_posts(
			array(
				'post_type'              => 'seopress_404',
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => array(
					'relation' => 'AND',
					array(
						'key'     => '_seopress_redirections_enabled',
						'value'   => 'yes',
						'compare' => '=',
					),
					array(
						'key'     => '_seopress_redirections_enabled_regex',
						'value'   => 'yes',
						'compare' => '=',
					),
				),
			)
		);
	}

	/**
	 * Keys of the origins an enabled redirection is stored under.
	 *
	 * @since 10.5.0
	 *
	 * @return array<string, true>
	 */
	private function get_enabled_origin_keys() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A diagnostic has to read the current rows, once per request.
		$titles = $wpdb->get_col(
			"SELECT p.post_title
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} m ON p.ID = m.post_id
			WHERE p.post_type = 'seopress_404'
			AND p.post_status = 'publish'
			AND m.meta_key = '_seopress_redirections_enabled'
			AND m.meta_value = 'yes'"
		);

		$keys = array();
		foreach ( $titles as $title ) {
			$keys[ $this->origin_key( $title ) ] = true;
		}

		return $keys;
	}

	/**
	 * Lookup key of an origin.
	 *
	 * MySQL compares `post_title` with the collation of the column, so `OLD/`,
	 * `old/` and, on the usual collations, `olé/` and `ole/` are the same origin
	 * on the front end. The key only has to bring those together: a key that
	 * matches too much costs one query, which then decides.
	 *
	 * @since 10.5.0
	 *
	 * @param string $origin Origin.
	 *
	 * @return string
	 */
	private function origin_key( $origin ) {
		return strtolower( rtrim( remove_accents( (string) $origin ) ) );
	}

	/**
	 * Whether a scan can skip the query: no origin can match these candidates.
	 *
	 * `post_title` has no index, and most destinations match nothing, so one
	 * query per destination was what a scan page spent its time on. A candidate
	 * that is not plain ASCII goes to the query, since only the collation knows
	 * what it equals.
	 *
	 * @since 10.5.0
	 *
	 * @param string[] $candidates Origins to look up.
	 *
	 * @return bool
	 */
	private function no_origin_can_match( $candidates ) {
		if ( null === $this->scan_origins ) {
			return false;
		}

		foreach ( $candidates as $candidate ) {
			if ( preg_match( '/[\x80-\xFF]/', $candidate ) || isset( $this->scan_origins[ $this->origin_key( $candidate ) ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Find a stored homepage rule without treating empty titles as origins.
	 *
	 * Legacy hostname rules retain precedence over the explicit slash origin.
	 *
	 * @param bool $has_query Whether the requested homepage has parameters.
	 * @return \WP_Post[] At most one enabled post.
	 */
	private function find_root_redirections( $has_query = false ) {
		$host       = wp_parse_url( home_url(), PHP_URL_HOST );
		$candidates = $host ? array( $host . '/', $host, '/' ) : array( '/' );

		foreach ( $candidates as $candidate ) {
			$posts = get_posts(
				array(
					'post_type'      => 'seopress_404',
					'post_status'    => 'publish',
					'title'          => $candidate,
					'posts_per_page' => 1,
					'meta_key'       => '_seopress_redirections_enabled',
					'meta_value'     => 'yes',
				)
			);
			if ( ! empty( $posts ) ) {
				$mode = get_post_meta( $posts[0]->ID, '_seopress_redirections_param', true );
				if ( $has_query && ( '' === $mode || 'exact_match' === $mode ) ) {
					return array();
				}
				return $posts;
			}
		}
		return array();
	}

	/**
	 * The exact redirections a request reaches in one pass of the front end.
	 *
	 * seopress_301_do_redirect() works in three passes: the request as it
	 * came, then without its parameters, then the homepage origins. They are
	 * kept apart so that the `index.php` form of a request can be slotted in
	 * after each one, as the front end does.
	 *
	 * @since 10.5.0
	 *
	 * @param string $path Normalized path, with its query string if any.
	 * @param string $pass `request`, `without_query` or `root`.
	 *
	 * @return \WP_Post[] At most one redirection.
	 */
	private function find_exact_match( $path, $pass ) {
		// Blank origins must never become a wildcard WP_Query title lookup.
		$root_path = seopress_pro_strip_home_path( seopress_pro_strip_query_string( $path ) );
		$is_root   = '' !== $path && '' === trim( $root_path, '/' );
		$has_query = false !== strpos( $path, '?' );

		if ( 'root' === $pass ) {
			return $is_root ? $this->find_root_redirections( $has_query ) : array();
		}

		if ( $is_root ) {
			return ( 'request' === $pass && $has_query )
				? $this->find_redirections_by_origin( seopress_pro_origin_path_variants( $path ) )
				: array();
		}

		return $this->find_exact_redirections( $path, $pass );
	}

	/**
	 * The request WordPress resolves when the tested URL goes through index.php.
	 *
	 * The front end never sees `index.php`: WP::parse_request() removes it, so
	 * `index.php?a=1` is matched as `/?a=1` first, and in its typed form only
	 * when nothing else answers. See seopress_pro_strip_index_php().
	 *
	 * @since 10.5.0
	 *
	 * @param string $path Normalized path, with its query string if any.
	 *
	 * @return string|null The path without `index.php`, or null when the tested
	 *                     URL does not go through it.
	 */
	private function strip_index_php( $path ) {
		$without_home = ltrim( seopress_pro_strip_home_path( $path ), '/' );
		$stripped     = seopress_pro_strip_index_php( $without_home );

		return $stripped === $without_home ? null : $stripped;
	}

	private function find_matching_redirection( $path ) {
		// A URL through index.php is matched as WordPress resolves it, and in
		// its typed form only after that: with its parameters right after the
		// resolved form, without them only once every pass of the resolved
		// form, homepage origins included, has found nothing.
		$wp_path = $this->strip_index_php( $path );
		$steps   = array( array( $path, 'request' ), array( $path, 'without_query' ), array( $path, 'root' ) );
		if ( null !== $wp_path ) {
			$steps = array(
				array( $wp_path, 'request' ),
				array( $path, 'request' ),
				array( $wp_path, 'without_query' ),
				array( $wp_path, 'root' ),
				array( $path, 'without_query' ),
				array( $path, 'root' ),
			);
		}

		$exact = array();
		foreach ( $steps as $step ) {
			$exact = $this->find_exact_match( $step[0], $step[1] );
			if ( ! empty( $exact ) ) {
				break;
			}
		}

		$no_destination = null;
		if ( ! empty( $exact ) ) {
			$p           = $exact[0];
			$type        = get_post_meta( $p->ID, '_seopress_redirections_type', true );
			$type        = ! empty( $type ) ? $type : '301';
			$destination = $this->pass_query_on( $p->ID, get_post_meta( $p->ID, '_seopress_redirections_value', true ), $path );
			$match       = array(
				'id'            => (int) $p->ID,
				'origin'        => $p->post_title,
				'destination'   => $destination,
				'type'          => $type,
				'regex'         => false,
				'matched_by'    => 'exact',
				'replaced'      => $destination,
				'logged_status' => $this->get_logged_status( $p->ID ),
			);

			if ( in_array( $type, array( '410', '451' ), true ) || '' !== trim( (string) $destination ) ) {
				return $match;
			}

			// The front end does nothing with this rule and moves on to the
			// regex rules. It is still returned when none of them answers, so
			// the URL tester can show which rule matched without redirecting.
			$no_destination = $match;
		}

		// Regex match.
		$regex_posts = null !== $this->scan_regex_rules ? $this->scan_regex_rules : $this->get_enabled_regex_rules();
		$requested_path = $path;
		if ( null !== $wp_path ) {
			$path = $wp_path;
		}

		// Model WP::parse_request(): trim the path before decoding, leaving the
		// query in place. Otherwise a catch-all captures a slash the frontend
		// never sees, and a newer slash rule can incorrectly outrank an old match.
		$separator  = strpos( $path, '?' );
		$query      = false === $separator ? '' : substr( $path, $separator + 1 );
		$path       = false === $separator ? $path : substr( $path, 0, $separator );
		$with_query = array();
		$paths      = array();
		foreach ( seopress_pro_origin_path_variants( trim( $path, '/' ) ) as $candidate ) {
			$url = add_query_arg( $query, '', '/' . trim( $candidate, '/' ) );
			// Pasted Unicode is not necessarily encoded like a browser request.
			// Protect UTF-8 bytes from parse_url() before decoding the components.
			$url = preg_replace_callback(
				'/[\x80-\xFF]+/',
				static function ( $matches ) {
					return rawurlencode( $matches[0] );
				},
				$url
			);
			$parts        = seopress_pro_parse_url_decoded( $url );
			$uri          = ! empty( $parts['path'] ) ? $parts['path'] : '/';
			$with_query[] = apply_filters( 'redirection_get_current_url', $uri . ( ! empty( $parts['query'] ) ? '?' . $parts['query'] : '' ) );
			if ( '' !== $query ) {
				$paths[] = apply_filters( 'redirection_get_current_url', $uri );
			}
		}
		$candidate_groups = array( array_unique( $with_query ) );
		if ( '' !== $query ) {
			$candidate_groups[] = array_unique( $paths );
		}

		$service = new \SEOPressPro\Services\Redirection();

		// The typed form last, as checkRegexRedirect() does. See #1986.
		if ( null !== $wp_path ) {
			$candidate_groups = array_merge( $candidate_groups, $service->get_index_php_candidate_groups( $candidate_groups ) );
		}

		// Keep session-scoped rules visible in the diagnostic, but share the
		// frontend's rule selection, fallback priority and capture handling.
		$regex_posts = array_filter(
			$regex_posts,
			static function ( $post ) {
				return '' !== $post->post_title;
			}
		);
		$result = $service->match_regex_candidates( $candidate_groups, $regex_posts );
		if ( null !== $result ) {
			$p        = $result['redirection'];
			$dest     = get_post_meta( $p->ID, '_seopress_redirections_value', true );
			$type     = get_post_meta( $p->ID, '_seopress_redirections_type', true );
			$type     = ! empty( $type ) ? $type : '301';
			$replaced = $service->resolve_regex_destination( $dest, $result['matches'] );
			$replaced = $this->pass_query_on( $p->ID, $replaced, $requested_path );

			// The front end does not redirect when the captures would move the
			// visitor to another host, so the visitor stays on this URL.
			if ( ! in_array( $type, array( '410', '451' ), true )
				&& ! $service->regex_destination_keeps_authority( $dest, html_entity_decode( $replaced, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) ) ) {
				$replaced = '';
			}

			return array(
				'id'            => (int) $p->ID,
				'origin'        => $p->post_title,
				'destination'   => $dest,
				'type'          => $type,
				'regex'         => true,
				'matched_by'    => 'regex',
				'replaced'      => $replaced,
				'logged_status' => $this->get_logged_status( $p->ID ),
			);
		}

		return $no_destination;
	}

	/**
	 * Find the redirection a request reaches by its origin, the way
	 * seopress_301_do_redirect() looks it up.
	 *
	 * The request is compared decoded, with its trailing slash form first, then
	 * without the install path removed. When no origin carries its query string,
	 * the front end looks again without it, and fires what it finds only when
	 * that redirection does not require an exact match of the parameters.
	 *
	 * WPML and Weglot add language forms of the request on the front end. They
	 * depend on the current request, so they are not modelled here.
	 *
	 * @since 10.5.0
	 *
	 * @param string $path Normalized path, with its query string if any.
	 * @param string $pass `request` for the request as it came, `without_query`
	 *                     for the second look without its parameters, `all`
	 *                     for both in that order.
	 *
	 * @return \WP_Post[] At most one redirection.
	 */
	private function find_exact_redirections( $path, $pass = 'all' ) {
		$separator = strpos( $path, '?' );
		$query     = false === $separator ? '' : rawurldecode( substr( $path, $separator + 1 ) );
		$bare_path = rawurldecode( trim( false === $separator ? $path : substr( $path, 0, $separator ), '/' ) );

		$with_query    = array();
		$without_query = array();
		foreach ( seopress_pro_origin_path_variants( $bare_path ) as $variant ) {
			if ( '' === $query ) {
				$without_query[] = $variant . '/';
				$without_query[] = $variant;
				continue;
			}

			// The first form is what trailingslashit() makes of the request
			// on the front end. Odd, but an origin stored that way does fire.
			$with_query[]    = $variant . '/?' . $query . '/';
			$with_query[]    = $variant . '?' . $query;
			$with_query[]    = $variant . '/?' . $query;
			$without_query[] = $variant . '/';
			$without_query[] = $variant;
		}

		// Without parameters there is nothing to drop: the front end finds the
		// path on its first look, and its second one is the same lookup.
		if ( '' === $query ) {
			return 'without_query' === $pass ? array() : $this->find_redirections_by_origin( $without_query );
		}

		if ( 'without_query' !== $pass ) {
			$exact = $this->find_redirections_by_origin( $with_query );
			if ( ! empty( $exact ) || 'request' === $pass ) {
				return $exact;
			}
		}

		$exact = $this->find_redirections_by_origin( $without_query );
		if ( empty( $exact ) ) {
			return array();
		}

		$mode = get_post_meta( $exact[0]->ID, '_seopress_redirections_param', true );

		return ( '' === $mode || 'exact_match' === $mode ) ? array() : $exact;
	}

	/**
	 * First enabled redirection stored under one of these origins.
	 *
	 * One query for all the candidates, because `post_title` has no index: the
	 * scan lands here for every destination. Between two redirections sharing an
	 * origin it takes the oldest, like Redirection::getPageByTitle().
	 *
	 * @since 10.5.0
	 *
	 * @param string[] $candidates Origins, in the order to try them.
	 *
	 * @return \WP_Post[] At most one redirection.
	 */
	private function find_redirections_by_origin( $candidates ) {
		global $wpdb;

		// A blank title is not an origin: see Redirection::getPageByTitle().
		$candidates = array_values(
			array_unique(
				array_filter(
					$candidates,
					static function ( $candidate ) {
						return '' !== trim( (string) $candidate, '/ ' );
					}
				)
			)
		);

		if ( empty( $candidates ) || $this->no_origin_can_match( $candidates ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $candidates ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $placeholders only holds %s, and a diagnostic has to read the current rows.
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} m ON p.ID = m.post_id
				WHERE p.post_type = 'seopress_404'
				AND p.post_status = 'publish'
				AND p.post_title IN ( {$placeholders} )
				AND m.meta_key = '_seopress_redirections_enabled'
				AND m.meta_value = 'yes'
				ORDER BY FIELD( p.post_title, {$placeholders} ), p.ID ASC
				LIMIT 1",
				array_merge( $candidates, $candidates )
			)
		);
		// phpcs:enable

		$post = $id ? get_post( (int) $id ) : null;

		return $post ? array( $post ) : array();
	}

	/**
	 * Add the query string of the request to a destination when the redirection
	 * passes the parameters on, as handleRedirectionWithId() does.
	 *
	 * @since 10.5.0
	 *
	 * @param int    $post_id     Redirection post ID.
	 * @param string $destination Destination.
	 * @param string $path        Normalized path, with its query string if any.
	 *
	 * @return string
	 */
	private function pass_query_on( $post_id, $destination, $path ) {
		$separator = strpos( $path, '?' );

		if ( false === $separator
			|| '' === trim( (string) $destination )
			|| 'with_ignored_param' !== get_post_meta( $post_id, '_seopress_redirections_param', true ) ) {
			return $destination;
		}

		return add_query_arg( substr( $path, $separator + 1 ), '', $destination );
	}

	/**
	 * The visitor session a redirection is scoped to.
	 *
	 * `Redirection::__construct()` restricts the front-end lookup to entries
	 * whose `_seopress_redirections_logged_status` matches the current visitor
	 * or is `both`, so a redirection scoped to a session does not fire for
	 * everyone. The tester ran no such clause and reported those matches as
	 * plain 301s, which is the tool answering with false confidence precisely
	 * when someone is unsure whether a redirection works.
	 *
	 * The value is reported rather than filtered on: a redirection scoped to a
	 * session is not a broken redirection, and a diagnostic tool should say
	 * which it is instead of staying silent.
	 *
	 * @since 10.2.0
	 *
	 * @param int $post_id Redirection post ID.
	 *
	 * @return string One of `both`, `only_logged_in`, `only_not_logged_in`, the
	 *                vocabulary the write validation, the editor and the
	 *                front-end resolver all use.
	 */
	protected function get_logged_status( $post_id ) {
		$status = get_post_meta( $post_id, '_seopress_redirections_logged_status', true );

		return in_array( $status, array( 'only_logged_in', 'only_not_logged_in' ), true ) ? $status : 'both';
	}

	/**
	 * User-meta key for the persisted DataViews view state.
	 *
	 * @return string
	 */
	protected function getViewPrefsMetaKey() {
		return 'seopress_redirections_view';
	}

	/**
	 * Cover every persistent DataViews view field (density, layout, titleField,
	 * mediaField, descriptionField, showMedia…) so that all display preferences
	 * are actually restored on next load.
	 *
	 * @return string[]
	 */
	protected function getViewPrefsAllowedKeys() {
		return array(
			'type',
			'perPage',
			'fields',
			'filters',
			'sort',
			'density',
			'layout',
			'titleField',
			'mediaField',
			'descriptionField',
			'showMedia',
			'groupByField',
			'viewMode',
			'showCategoriesSidebar',
		);
	}

	/**
	 * Capability check for category write operations.
	 *
	 * Mirrors the access required by the legacy edit-tags.php screen for
	 * the seopress_404_cat taxonomy: `manage_categories`. Keeping the same
	 * capability ensures any user who could already manage these terms via
	 * the legacy WP screen can do it from the new UI, and no one else can.
	 *
	 * @return bool
	 */
	public function permissionManageCategories() {
		return current_user_can( 'manage_categories' );
	}

	/**
	 * Build the public-facing array shape of a redirection category term.
	 *
	 * @param \WP_Term $term  The term object.
	 * @param int|null $count Pre-computed count, or null to compute fresh.
	 *
	 * @return array
	 */
	private function build_category_data( $term, $count = null ) {
		// Never trust $term->count: the cached value in wp_term_taxonomy can
		// drift if redirections are removed through a code path that bypasses
		// WP's term-count callback (raw SQL deletes, imports). Compute fresh
		// unless the caller provides an already-computed value.
		if ( null === $count ) {
			$count = $this->count_publish_redirections_in_term( (int) $term->term_id );
		}

		return array(
			'id'     => (int) $term->term_id,
			'name'   => $term->name,
			'slug'   => $term->slug,
			'parent' => (int) $term->parent,
			'count'  => (int) $count,
		);
	}

	/**
	 * Build the meta_query fragment shared by the listing and category-count
	 * endpoints so the sidebar numbers always match what the user will see in
	 * the list under the same filters.
	 *
	 * @param string|null $view    'redirects' | '404' | 'all' | null.
	 * @param string|null $enabled 'yes' | 'no' | null.
	 * @param mixed       $type    A single redirection type, array of types, or empty.
	 *
	 * @return array
	 */
	private function build_filters_meta_query( $view, $enabled, $type ) {
		$meta_query = array();

		// View: redirects (has type) | 404 (no type) | all (no filter).
		if ( 'redirects' === $view ) {
			$meta_query[] = array(
				'key'     => '_seopress_redirections_type',
				'compare' => 'EXISTS',
			);
		} elseif ( '404' === $view ) {
			$meta_query[] = array(
				'key'     => '_seopress_redirections_type',
				'compare' => 'NOT EXISTS',
			);
		}

		if ( 'yes' === $enabled ) {
			$meta_query[] = array(
				'key'     => '_seopress_redirections_enabled',
				'value'   => 'yes',
				'compare' => '=',
			);
		} elseif ( 'no' === $enabled ) {
			$meta_query[] = array(
				'relation' => 'OR',
				array(
					'key'     => '_seopress_redirections_enabled',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_seopress_redirections_enabled',
					'value'   => 'yes',
					'compare' => '!=',
				),
			);
		}

		if ( ! empty( $type ) ) {
			$meta_query[] = array(
				'key'     => '_seopress_redirections_type',
				'value'   => $type,
				'compare' => is_array( $type ) ? 'IN' : '=',
			);
		}

		return $meta_query;
	}

	/**
	 * Count publish seopress_404 posts attached to a term, optionally scoped
	 * by the listing filters (view/enabled/type/search).
	 *
	 * @param int    $term_id    Term id.
	 * @param array  $meta_query Filter meta_query (see build_filters_meta_query).
	 * @param string $search     Optional search string.
	 *
	 * @return int
	 */
	private function count_publish_redirections_in_term( $term_id, $meta_query = array(), $search = '' ) {
		$args = array(
			'post_type'      => 'seopress_404',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => false,
			'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => 'seopress_404_cat',
					'field'    => 'term_id',
					'terms'    => (int) $term_id,
				),
			),
		);

		if ( ! empty( $meta_query ) ) {
			$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$query = new \WP_Query( $args );

		return (int) $query->found_posts;
	}

	/**
	 * Count publish seopress_404 posts matching the listing filters, regardless
	 * of category. This is the authoritative "All redirections" total: it
	 * matches the DataViews `found_posts` (same predicates, no tax filter) and,
	 * unlike summing the per-term counts, it includes uncategorized
	 * redirections and never double-counts posts in several categories.
	 *
	 * @param array  $meta_query Filter meta_query (see build_filters_meta_query).
	 * @param string $search     Optional search string.
	 *
	 * @return int
	 */
	private function count_all_publish_redirections( $meta_query = array(), $search = '' ) {
		$args = array(
			'post_type'      => 'seopress_404',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => false,
		);

		if ( ! empty( $meta_query ) ) {
			$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$query = new \WP_Query( $args );

		return (int) $query->found_posts;
	}

	/**
	 * GET /seopress/v1/redirections/categories — List redirection categories.
	 *
	 * Counts are computed on the fly (the cached wp_term_taxonomy.count value
	 * can drift) and, when filter params are provided, scoped to those same
	 * filters so the sidebar numbers reflect what clicking a category will
	 * actually show.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function processGetCategories( \WP_REST_Request $request ) {
		$terms = get_terms(
			array(
				'taxonomy'   => 'seopress_404_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);

		if ( is_wp_error( $terms ) ) {
			return new \WP_REST_Response( array() );
		}

		$view    = $request->get_param( 'view' );
		$enabled = $request->get_param( 'enabled' );
		$type    = $request->get_param( 'type' );
		$search  = $request->get_param( 'search' );

		$meta_query = $this->build_filters_meta_query( $view, $enabled, $type );
		$search     = is_string( $search ) ? $search : '';

		$categories = array();
		foreach ( $terms as $term ) {
			$count        = $this->count_publish_redirections_in_term( (int) $term->term_id, $meta_query, $search );
			$categories[] = $this->build_category_data( $term, $count );
		}

		// `total` is the authoritative "All redirections" count: every matching
		// redirection regardless of category. Summing the per-term counts on the
		// client drops uncategorized redirections and double-counts ones in
		// several categories, so the sidebar reads this value directly.
		return new \WP_REST_Response(
			array(
				'total'      => $this->count_all_publish_redirections( $meta_query, $search ),
				'categories' => $categories,
			)
		);
	}

	/**
	 * POST /seopress/v1/redirections/categories — Create a redirection category.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function processCreateCategory( \WP_REST_Request $request ) {
		$name   = trim( (string) $request->get_param( 'name' ) );
		$parent = (int) $request->get_param( 'parent' );

		if ( '' === $name ) {
			return new \WP_Error( 'seopress_category_name_empty', __( 'Category name is required.', 'wp-seopress-pro' ), array( 'status' => 400 ) );
		}

		$args = array();
		if ( $parent > 0 ) {
			$parent_term = get_term( $parent, 'seopress_404_cat' );
			if ( ! $parent_term || is_wp_error( $parent_term ) ) {
				return new \WP_Error( 'seopress_category_parent_invalid', __( 'Parent category does not exist.', 'wp-seopress-pro' ), array( 'status' => 400 ) );
			}
			$args['parent'] = $parent;
		}

		$result = wp_insert_term( $name, 'seopress_404_cat', $args );

		if ( is_wp_error( $result ) ) {
			$status = 'term_exists' === $result->get_error_code() ? 409 : 400;
			return new \WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => $status ) );
		}

		$term = get_term( (int) $result['term_id'], 'seopress_404_cat' );
		if ( ! $term || is_wp_error( $term ) ) {
			return new \WP_Error( 'seopress_category_fetch_failed', __( 'Category created but could not be retrieved.', 'wp-seopress-pro' ), array( 'status' => 500 ) );
		}

		// New term: no posts can be attached yet, skip the count query.
		return rest_ensure_response( $this->build_category_data( $term, 0 ) );
	}

	/**
	 * PATCH /seopress/v1/redirections/categories/{id} — Rename / reparent a category.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function processUpdateCategory( \WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );

		$term = get_term( $id, 'seopress_404_cat' );
		if ( ! $term || is_wp_error( $term ) ) {
			return new \WP_Error( 'seopress_category_not_found', __( 'Category not found.', 'wp-seopress-pro' ), array( 'status' => 404 ) );
		}

		$args = array();

		$name_param = $request->get_param( 'name' );
		if ( null !== $name_param ) {
			$name = trim( (string) $name_param );
			if ( '' === $name ) {
				return new \WP_Error( 'seopress_category_name_empty', __( 'Category name is required.', 'wp-seopress-pro' ), array( 'status' => 400 ) );
			}
			$args['name'] = $name;
		}

		$parent_param = $request->get_param( 'parent' );
		if ( null !== $parent_param ) {
			$parent = (int) $parent_param;

			if ( $parent === $id ) {
				return new \WP_Error( 'seopress_category_parent_self', __( 'A category cannot be its own parent.', 'wp-seopress-pro' ), array( 'status' => 400 ) );
			}

			if ( $parent > 0 ) {
				$parent_term = get_term( $parent, 'seopress_404_cat' );
				if ( ! $parent_term || is_wp_error( $parent_term ) ) {
					return new \WP_Error( 'seopress_category_parent_invalid', __( 'Parent category does not exist.', 'wp-seopress-pro' ), array( 'status' => 400 ) );
				}

				// Anti-cycle: walk the proposed parent's ancestors and refuse if we
				// hit the term being edited.
				$ancestors = get_ancestors( $parent, 'seopress_404_cat', 'taxonomy' );
				if ( in_array( $id, array_map( 'intval', $ancestors ), true ) ) {
					return new \WP_Error( 'seopress_category_parent_cycle', __( 'A category cannot be moved under one of its descendants.', 'wp-seopress-pro' ), array( 'status' => 400 ) );
				}
			}

			$args['parent'] = $parent;
		}

		if ( empty( $args ) ) {
			return rest_ensure_response( $this->build_category_data( $term ) );
		}

		$result = wp_update_term( $id, 'seopress_404_cat', $args );

		if ( is_wp_error( $result ) ) {
			$status = 'term_exists' === $result->get_error_code() ? 409 : 400;
			return new \WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => $status ) );
		}

		$updated = get_term( (int) $result['term_id'], 'seopress_404_cat' );
		if ( ! $updated || is_wp_error( $updated ) ) {
			return new \WP_Error( 'seopress_category_fetch_failed', __( 'Category updated but could not be retrieved.', 'wp-seopress-pro' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response( $this->build_category_data( $updated ) );
	}

	/**
	 * DELETE /seopress/v1/redirections/categories/{id} — Delete a category.
	 *
	 * Detach-only: redirections previously rattached to this term simply lose
	 * the category, they are never deleted. Mirrors the WP core default for
	 * `wp_delete_term` so behaviour matches the legacy edit-tags.php screen.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function processDeleteCategory( \WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );

		$term = get_term( $id, 'seopress_404_cat' );
		if ( ! $term || is_wp_error( $term ) ) {
			return new \WP_Error( 'seopress_category_not_found', __( 'Category not found.', 'wp-seopress-pro' ), array( 'status' => 404 ) );
		}

		$result = wp_delete_term( $id, 'seopress_404_cat' );

		if ( is_wp_error( $result ) ) {
			return new \WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 400 ) );
		}

		if ( false === $result || 0 === $result ) {
			return new \WP_Error( 'seopress_category_delete_failed', __( 'Failed to delete category.', 'wp-seopress-pro' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response(
			array(
				'id'      => $id,
				'deleted' => true,
			)
		);
	}

	/**
	 * DELETE /seopress/v1/redirections/bulk — Delete multiple redirections.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function processBulkDelete( \WP_REST_Request $request ) {
		$ids     = $request->get_param( 'ids' );
		$deleted = array();

		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post && 'seopress_404' === $post->post_type && current_user_can( 'delete_redirection', $id ) ) {
				wp_delete_post( $id, true );
				$deleted[] = $id;
			}
		}

		return new \WP_REST_Response(
			array(
				'code'    => 'deleted',
				'deleted' => $deleted,
			)
		);
	}

	/**
	 * POST /seopress/v1/redirections/cleanup — Cleanup 404 errors (not redirects).
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function processCleanup( \WP_REST_Request $request ) {
		$scope = (string) $request->get_param( 'scope' );
		$days  = (int) $request->get_param( 'days' );

		$args = array(
			'post_type'      => 'seopress_404',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			// Only touch entries that have NOT been converted to redirects.
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => '_seopress_redirections_type',
					'compare' => 'NOT EXISTS',
				),
			),
		);

		if ( 'older_than' === $scope && $days > 0 ) {
			$args['date_query'] = array(
				array(
					'column' => 'post_date_gmt',
					'before' => gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) ),
				),
			);
		} elseif ( 'zero_hits' === $scope ) {
			$args['meta_query'][] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'     => 'seopress_404_count',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => 'seopress_404_count',
					'value'   => 0,
					'compare' => '<=',
					'type'    => 'NUMERIC',
				),
			);
		} else {
			return new \WP_Error(
				'invalid_scope',
				__( 'Invalid cleanup scope.', 'wp-seopress-pro' ),
				array( 'status' => 400 )
			);
		}

		$query   = new \WP_Query( $args );
		$deleted = 0;
		foreach ( $query->posts as $post_id ) {
			if ( current_user_can( 'delete_redirection', $post_id ) ) {
				wp_delete_post( $post_id, true );
				++$deleted;
			}
		}

		return new \WP_REST_Response(
			array(
				'code'    => 'cleaned',
				'deleted' => $deleted,
			)
		);
	}

	/**
	 * POST /seopress/v1/redirections/bulk — Bulk enable or disable redirections.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function processBulkUpdate( \WP_REST_Request $request ) {
		$ids     = $request->get_param( 'ids' );
		$action  = $request->get_param( 'action' );
		$type    = (string) $request->get_param( 'type' );
		$updated = array();

		// `category_ids` is the current shape; fall back to the legacy single
		// `category_id` so older callers keep working.
		$category_ids = (array) $request->get_param( 'category_ids' );
		$category_ids = array_values( array_filter( array_map( 'absint', $category_ids ) ) );
		if ( empty( $category_ids ) ) {
			$legacy_id = (int) $request->get_param( 'category_id' );
			if ( $legacy_id > 0 ) {
				$category_ids = array( $legacy_id );
			}
		}
		$category_ids = array_values( array_unique( $category_ids ) );

		$is_category_action = in_array( $action, array( 'assign_category', 'remove_category' ), true );

		// Only assign_category can replace; removing is always a subtraction.
		$append = 'replace' !== (string) $request->get_param( 'mode' );

		if ( $is_category_action ) {
			// An empty list means something for exactly one combination:
			// replacing the categories of a redirect with nothing, i.e.
			// clearing them. Everywhere else it is a missing payload.
			$clears_categories = 'assign_category' === $action && ! $append;

			if ( empty( $category_ids ) && ! $clears_categories ) {
				return new \WP_Error(
					'missing_category',
					__( 'No category provided.', 'wp-seopress-pro' ),
					array( 'status' => 400 )
				);
			}

			foreach ( $category_ids as $category_id ) {
				$term = get_term( $category_id, 'seopress_404_cat' );
				if ( ! $term || is_wp_error( $term ) ) {
					return new \WP_Error(
						'invalid_category',
						__( 'Category not found.', 'wp-seopress-pro' ),
						array( 'status' => 400 )
					);
				}
			}
		}

		if ( 'set_type' === $action && ! in_array( $type, $this->get_valid_types(), true ) ) {
			return new \WP_Error(
				'invalid_type',
				__( 'Invalid redirection type.', 'wp-seopress-pro' ),
				array( 'status' => 400 )
			);
		}

		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post || 'seopress_404' !== $post->post_type ) {
				continue;
			}
			if ( ! current_user_can( 'edit_redirection', $id ) ) {
				continue;
			}
			if ( 'enable' === $action ) {
				update_post_meta( $id, '_seopress_redirections_enabled', 'yes' );
			} elseif ( 'disable' === $action ) {
				delete_post_meta( $id, '_seopress_redirections_enabled' );
			} elseif ( 'assign_category' === $action ) {
				wp_set_post_terms( $id, $category_ids, 'seopress_404_cat', $append );
			} elseif ( 'remove_category' === $action ) {
				wp_remove_object_terms( $id, $category_ids, 'seopress_404_cat' );
			} elseif ( 'set_type' === $action ) {
				// If the entry had no type yet (i.e. it is a 404 error being
				// converted into a real redirect), enable it by default.
				// Otherwise keep the existing enabled/disabled state so the
				// bulk action never silently re-enables a redirect the user
				// has explicitly disabled.
				$previous_type = get_post_meta( $id, '_seopress_redirections_type', true );
				if ( empty( $previous_type ) ) {
					$path = seopress_pro_unescape_logged_404( $post->post_title );

					// Before the type is stored: from then on the title filter
					// reads the `#` of `&#039;` as an anchor.
					if ( $path !== $post->post_title ) {
						$result = wp_update_post(
							array(
								'ID'         => $id,
								'post_title' => wp_slash( $path ),
							),
							true
						);

						// Under its escaped title the redirection would never
						// answer: the entry stays a logged 404.
						if ( is_wp_error( $result ) ) {
							continue;
						}
					}
				}
				update_post_meta( $id, '_seopress_redirections_type', $type );
				if ( empty( $previous_type ) ) {
					update_post_meta( $id, '_seopress_redirections_enabled', 'yes' );
				}
			}
			$updated[] = $id;
		}

		return new \WP_REST_Response(
			array(
				'code'    => 'updated',
				'updated' => $updated,
			)
		);
	}

	/**
	 * POST /seopress/v1/redirections/{id}/duplicate — Duplicate a redirection.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function processDuplicate( \WP_REST_Request $request ) {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );

		if ( ! $post || 'seopress_404' !== $post->post_type ) {
			return new \WP_Error(
				'not_found',
				__( 'Redirection not found.', 'wp-seopress-pro' ),
				array( 'status' => 404 )
			);
		}

		$new_id = wp_insert_post(
			array(
				// Slashed for the same reason as on create: wp_insert_post()
				// unslashes, so duplicating a regex redirection would hand back
				// a copy with every backslash stripped out of the pattern.
				/* translators: %s: redirection origin */
				'post_title'             => wp_slash( sprintf( __( '%s (copy)', 'wp-seopress-pro' ), $post->post_title ) ),
				'post_type'              => 'seopress_404',
				'post_status'            => 'publish',
				// For seopress_keep_regex_origin(): the meta is copied below.
				'seopress_enabled_regex' => 'yes' === get_post_meta( $id, '_seopress_redirections_enabled_regex', true ),
			),
			true
		);

		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}

		// Copy all meta fields.
		$meta_keys = array(
			'_seopress_redirections_value',
			'_seopress_redirections_type',
			'_seopress_redirections_enabled_regex',
			'_seopress_redirections_param',
			'_seopress_redirections_logged_status',
		);
		foreach ( $meta_keys as $meta_key ) {
			$value = get_post_meta( $id, $meta_key, true );
			if ( '' !== $value ) {
				update_post_meta( $new_id, $meta_key, $value );
			}
		}

		// Duplicate starts disabled to avoid accidental collisions.
		delete_post_meta( $new_id, '_seopress_redirections_enabled' );

		// Copy categories.
		$terms = wp_get_post_terms( $id, 'seopress_404_cat', array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
			wp_set_post_terms( $new_id, $terms, 'seopress_404_cat' );
		}

		return new \WP_REST_Response(
			array(
				'code' => 'duplicated',
				'id'   => $new_id,
				'data' => $this->build_redirection_data( get_post( $new_id ) ),
			),
			201
		);
	}
}
