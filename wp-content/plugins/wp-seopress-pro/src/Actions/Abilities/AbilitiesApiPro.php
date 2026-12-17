<?php // phpcs:ignore

namespace SEOPressPro\Actions\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SEOPress\Core\Hooks\ExecuteHooks;
use WP_Error;
use SEOPressPro\Actions\Api\Redirections;
use SEOPressPro\Actions\Api\SchemaManual;
use SEOPressPro\Actions\Api\SiteAudit as SiteAuditApi;
use SEOPressPro\Actions\Api\Metas\GetSignificantKeywords;
use SEOPressPro\Helpers\Audit\SEOIssues;

/**
 * Register SEOPress PRO abilities on the WordPress Abilities API (WP 6.9+).
 *
 * Abilities are added to the shared "seopress" category created by the free
 * plugin. The category is feature-detected and created as a fallback when the
 * free plugin is too old to provide it.
 *
 * @since 9.9.0
 */
class AbilitiesApiPro implements ExecuteHooks {

	const CATEGORY = 'seopress';

	/**
	 * Register the hooks.
	 *
	 * @since 9.9.0
	 *
	 * @return void
	 */
	public function hooks() {
		if ( ! function_exists( 'seopress_abilities_api_available' ) || ! seopress_abilities_api_available() ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'ensureCategory' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'registerAbilities' ) );
	}

	/**
	 * Make sure the shared category exists (fallback for older free versions).
	 *
	 * @since 9.9.0
	 *
	 * @return void
	 */
	public function ensureCategory() {
		// These methods are public callbacks: guard the WP 6.9+ API here too, not
		// only in hooks(), so a direct call on an older WordPress cannot fatal.
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		// Use the registry's is_registered() rather than wp_get_ability_category():
		// the latter calls get_registered(), which emits a "_doing_it_wrong" notice
		// when the category is not registered yet, which is exactly the case the
		// first time this guard runs.
		if ( class_exists( 'WP_Ability_Categories_Registry' )
			&& \WP_Ability_Categories_Registry::get_instance()->is_registered( self::CATEGORY ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'SEO', 'wp-seopress-pro' ),
				'description' => __( 'Read and manage SEO data (redirections, structured data, content analysis, AI generation, media).', 'wp-seopress-pro' ),
			)
		);
	}

	/**
	 * Register all PRO abilities.
	 *
	 * @since 9.9.0
	 *
	 * @return void
	 */
	public function registerAbilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		// 1. List redirections.
		wp_register_ability(
			'seopress/list-redirections',
			array(
				'label'               => __( 'List redirections', 'wp-seopress-pro' ),
				'description'         => __( 'List the SEOPress redirections and detected 404s, with pagination, search and filtering.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
						),
						'search'   => array( 'type' => 'string' ),
						'view'     => array(
							'type' => 'string',
							'enum' => array( 'redirects', '404', 'all' ),
						),
						'type'     => array(
							'type' => 'string',
							'enum' => array( '301', '302', '307', '410', '451' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'Paginated redirections payload.', 'wp-seopress-pro' ),
				),
				'permission_callback' => function () {
					return current_user_can( 'read_redirection' );
				},
				'execute_callback'    => function ( $input ) {
					return $this->runController( new Redirections(), 'processGetAll', 'GET', is_array( $input ) ? $input : array() );
				},
				'meta'                => $this->abilityMeta(
					array(
						'readonly'   => true,
						'idempotent' => true,
					)
				),
			)
		);

		// 2. Get a single redirection.
		wp_register_ability(
			'seopress/get-redirection',
			array(
				'label'               => __( 'Get a redirection', 'wp-seopress-pro' ),
				'description'         => __( 'Retrieve a single redirection by its ID.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->idSchema( __( 'The redirection ID.', 'wp-seopress-pro' ) ),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The redirection data.', 'wp-seopress-pro' ),
				),
				'permission_callback' => function () {
					// Use the primitive capability (no object id) so the meta-cap mapping does not
					// collapse to the bare "read" capability for published redirections. Mirrors the
					// list ability above.
					return current_user_can( 'read_redirection' );
				},
				'execute_callback'    => function ( $input ) {
					return $this->runController( new Redirections(), 'processGet', 'GET', array( 'id' => (int) $input['id'] ) );
				},
				'meta'                => $this->abilityMeta(
					array(
						'readonly'   => true,
						'idempotent' => true,
					)
				),
			)
		);

		// 3. Create a redirection.
		wp_register_ability(
			'seopress/create-redirection',
			array(
				'label'               => __( 'Create a redirection', 'wp-seopress-pro' ),
				'description'         => __( 'Create a new redirection from an origin URL to a target URL.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'origin'       => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => __( 'The origin path or URL to redirect from.', 'wp-seopress-pro' ),
						),
						'destination'  => array(
							'type'        => 'string',
							'description' => __( 'The target URL to redirect to.', 'wp-seopress-pro' ),
						),
						'type'         => array(
							'type'    => 'string',
							'enum'    => array( '301', '302', '307', '410', '451' ),
							'default' => '301',
						),
						'enabled'      => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'enabledRegex' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Whether the origin is a regular expression.', 'wp-seopress-pro' ),
						),
					),
					'required'             => array( 'origin' ),
					'additionalProperties' => true,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The created redirection.', 'wp-seopress-pro' ),
				),
				'permission_callback' => function () {
					return current_user_can( 'publish_redirections' );
				},
				'execute_callback'    => function ( $input ) {
					return $this->runController( new Redirections(), 'processCreate', 'POST', is_array( $input ) ? $input : array() );
				},
				'meta'                => $this->abilityMeta(
					array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					)
				),
			)
		);

		// 4. Update a redirection.
		wp_register_ability(
			'seopress/update-redirection',
			array(
				'label'               => __( 'Update a redirection', 'wp-seopress-pro' ),
				'description'         => __( 'Update an existing redirection by its ID.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'id'           => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'origin'       => array( 'type' => 'string' ),
						'destination'  => array( 'type' => 'string' ),
						'type'         => array(
							'type' => 'string',
							'enum' => array( '301', '302', '307', '410', '451' ),
						),
						'enabled'      => array( 'type' => 'boolean' ),
						'enabledRegex' => array(
							'type'        => 'boolean',
							'description' => __( 'Whether the origin is a regular expression.', 'wp-seopress-pro' ),
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => true,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The updated redirection.', 'wp-seopress-pro' ),
				),
				'permission_callback' => function ( $input ) {
					return current_user_can( 'edit_redirection', isset( $input['id'] ) ? (int) $input['id'] : 0 );
				},
				'execute_callback'    => function ( $input ) {
					return $this->runController( new Redirections(), 'processUpdate', 'PUT', is_array( $input ) ? $input : array() );
				},
				'meta'                => $this->abilityMeta(
					array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					)
				),
			)
		);

		// 5. Delete a redirection.
		wp_register_ability(
			'seopress/delete-redirection',
			array(
				'label'               => __( 'Delete a redirection', 'wp-seopress-pro' ),
				'description'         => __( 'Permanently delete a redirection by its ID.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->idSchema( __( 'The redirection ID to delete.', 'wp-seopress-pro' ) ),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'Deletion result.', 'wp-seopress-pro' ),
				),
				'permission_callback' => function ( $input ) {
					return current_user_can( 'delete_redirection', isset( $input['id'] ) ? (int) $input['id'] : 0 );
				},
				'execute_callback'    => function ( $input ) {
					return $this->runController( new Redirections(), 'processDelete', 'DELETE', array( 'id' => (int) $input['id'] ) );
				},
				'meta'                => $this->abilityMeta(
					array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					)
				),
			)
		);

		// 6. Get the manual structured data (schemas) of a post.
		wp_register_ability(
			'seopress/get-post-schemas',
			array(
				'label'               => __( 'Get post structured data', 'wp-seopress-pro' ),
				'description'         => __( 'Retrieve the manual structured data (schema.org) entries configured for a post, along with the available schema types and fields.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->postIdSchema(),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The manual schemas data, available fields and schema types.', 'wp-seopress-pro' ),
				),
				'permission_callback' => array( $this, 'canEditPost' ),
				'execute_callback'    => function ( $input ) {
					return $this->runController( new SchemaManual(), 'processGet', 'GET', array( 'id' => (int) $input['post_id'] ) );
				},
				'meta'                => $this->abilityMeta(
					array(
						'readonly'   => true,
						'idempotent' => true,
					)
				),
			)
		);

		// 7. Update the manual structured data (schemas) of a post.
		wp_register_ability(
			'seopress/update-post-schemas',
			array(
				'label'               => __( 'Update post structured data', 'wp-seopress-pro' ),
				'description'         => __( 'Replace the manual structured data (schema.org) entries of a post. Pass the full "schemas" array as returned by the get ability.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'post_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'schemas' => array(
							'type'        => 'array',
							'description' => __( 'The list of schema entries to save for this post.', 'wp-seopress-pro' ),
						),
					),
					'required'             => array( 'post_id', 'schemas' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'Result code.', 'wp-seopress-pro' ),
				),
				'permission_callback' => array( $this, 'canEditPost' ),
				'execute_callback'    => function ( $input ) {
					return $this->runController(
						new SchemaManual(),
						'processPut',
						'PUT',
						array(
							'id'      => (int) $input['post_id'],
							'schemas' => isset( $input['schemas'] ) ? $input['schemas'] : array(),
						)
					);
				},
				'meta'                => $this->abilityMeta(
					array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					)
				),
			)
		);

		// 8. Generate an SEO title with AI.
		wp_register_ability(
			'seopress/generate-seo-title',
			array(
				'label'               => __( 'Generate an SEO title', 'wp-seopress-pro' ),
				'description'         => __( 'Generate an AI-optimized SEO title suggestion for a post. The suggestion is returned only and is not saved.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'post_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'lang'    => array(
							'type'        => 'string',
							'description' => __( 'Optional language/locale (e.g. en_US). Defaults to the site language.', 'wp-seopress-pro' ),
						),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The generated SEO title.', 'wp-seopress-pro' ),
				),
				'permission_callback' => array( $this, 'canGenerateWithAi' ),
				'execute_callback'    => array( $this, 'generateTitle' ),
				'meta'                => $this->abilityMeta(
					array(
						'readonly'   => true,
						'idempotent' => false,
					)
				),
			)
		);

		// 9. Generate a meta description with AI.
		wp_register_ability(
			'seopress/generate-meta-description',
			array(
				'label'               => __( 'Generate a meta description', 'wp-seopress-pro' ),
				'description'         => __( 'Generate an AI-optimized meta description suggestion for a post. The suggestion is returned only and is not saved.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'post_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'lang'    => array(
							'type'        => 'string',
							'description' => __( 'Optional language/locale (e.g. en_US). Defaults to the site language.', 'wp-seopress-pro' ),
						),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The generated meta description.', 'wp-seopress-pro' ),
				),
				'permission_callback' => array( $this, 'canGenerateWithAi' ),
				'execute_callback'    => array( $this, 'generateDescription' ),
				'meta'                => $this->abilityMeta(
					array(
						'readonly'   => true,
						'idempotent' => false,
					)
				),
			)
		);

		// 10. Generate alt text (and caption) for an image attachment with AI.
		wp_register_ability(
			'seopress/generate-alt-text',
			array(
				'label'               => __( 'Generate image alt text', 'wp-seopress-pro' ),
				'description'         => __( 'Generate an AI-optimized alt text and caption for an image attachment. Requires an AI provider that supports image input. The suggestion is returned only and is not saved: save it with the image alt text update tool.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'attachment_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'The ID of the image attachment.', 'wp-seopress-pro' ),
						),
					),
					'required'             => array( 'attachment_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The generated alt text and caption.', 'wp-seopress-pro' ),
				),
				'permission_callback' => function ( $input ) {
					// The same callback as the other two generation abilities,
					// told which input key carries the object, so a refusal
					// here answers the same WP_Error rather than a bare false
					// that leaves a client with no reason. See SEC-05.
					$allowed = $this->canGenerateWithAi( $input, 'attachment_id' );

					if ( is_wp_error( $allowed ) ) {
						return new WP_Error( $allowed->get_error_code(), $allowed->get_error_message(), $allowed->get_error_data() );
					}

					if ( true !== $allowed ) {
						return false;
					}

					return true;
				},
				'execute_callback'    => array( $this, 'generateAltText' ),
				'meta'                => $this->abilityMeta(
					array(
						'readonly'   => true,
						'idempotent' => false,
					)
				),
			)
		);

		// 11. Update the target keywords used for content analysis.
		wp_register_ability(
			'seopress/update-target-keywords',
			array(
				'label'               => __( 'Update target keywords', 'wp-seopress-pro' ),
				'description'         => __( 'Update the target keywords used by the SEOPress content analysis of a post.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'post_id'  => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'keywords' => array(
							'type'        => 'string',
							'description' => __( 'Comma-separated target keywords.', 'wp-seopress-pro' ),
						),
					),
					'required'             => array( 'post_id', 'keywords' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'Update result.', 'wp-seopress-pro' ),
				),
				'permission_callback' => array( $this, 'canEditPost' ),
				'execute_callback'    => array( $this, 'updateTargetKeywords' ),
				'meta'                => $this->abilityMeta(
					array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					)
				),
			)
		);

		// 12. Upload an image from an external URL to the Media Library.
		wp_register_ability(
			'seopress/upload-image',
			array(
				'label'               => __( 'Upload an image to the Media Library', 'wp-seopress-pro' ),
				'description'         => __( 'Download an image from an external URL and add it to the WordPress Media Library. Returns the attachment ID and local URL.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'image_url'   => array(
							'type'        => 'string',
							'description' => __( 'The external URL of the image to download.', 'wp-seopress-pro' ),
						),
						'post_id'     => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Optional post ID to attach the image to.', 'wp-seopress-pro' ),
						),
						'alt_text'    => array( 'type' => 'string' ),
						'caption'     => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
					),
					'required'             => array( 'image_url' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The created or matched attachment.', 'wp-seopress-pro' ),
				),
				'permission_callback' => function ( $input = array() ) {
					if ( ! current_user_can( 'upload_files' ) ) {
						return false;
					}

					// The new attachment is created as a child of post_id, which
					// upload_files alone does not entitle anyone to.
					$post_id = is_array( $input ) && isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;

					$allowed = 0 === $post_id ? true : $this->canEditPost( $input );

					if ( is_wp_error( $allowed ) ) {
						return new WP_Error( $allowed->get_error_code(), $allowed->get_error_message(), $allowed->get_error_data() );
					}

					if ( true !== $allowed ) {
						return false;
					}

					return true;
				},
				'execute_callback'    => array( $this, 'uploadImage' ),
				'meta'                => $this->abilityMeta(
					array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					)
				),
			)
		);

		// 13. Generate an SEO title for a term with AI.
		wp_register_ability(
			'seopress/generate-term-seo-title',
			array(
				'label'               => __( 'Generate an SEO title for a term', 'wp-seopress-pro' ),
				'description'         => __( 'Generate an AI-optimized SEO title suggestion for a taxonomy term, such as a product category, a category or a tag. The suggestion is returned only and is not saved: save it with the term title and description update tool.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->termGenerationInputSchema(),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The generated SEO title.', 'wp-seopress-pro' ),
					'properties'  => array(
						'title' => array( 'type' => 'string' ),
					),
				),
				'permission_callback' => array( $this, 'canGenerateTermWithAi' ),
				'execute_callback'    => array( $this, 'generateTermTitle' ),
				'meta'                => $this->abilityMeta(
					array(
						'readonly'   => true,
						'idempotent' => false,
					)
				),
			)
		);

		// 14. Generate a meta description for a term with AI.
		wp_register_ability(
			'seopress/generate-term-meta-description',
			array(
				'label'               => __( 'Generate a meta description for a term', 'wp-seopress-pro' ),
				'description'         => __( 'Generate an AI-optimized meta description suggestion for a taxonomy term, such as a product category, a category or a tag. The suggestion is returned only and is not saved: save it with the term title and description update tool.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->termGenerationInputSchema(),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The generated meta description.', 'wp-seopress-pro' ),
					'properties'  => array(
						'description' => array( 'type' => 'string' ),
					),
				),
				'permission_callback' => array( $this, 'canGenerateTermWithAi' ),
				'execute_callback'    => array( $this, 'generateTermDescription' ),
				'meta'                => $this->abilityMeta(
					array(
						'readonly'   => true,
						'idempotent' => false,
					)
				),
			)
		);

		// 15. Save the alt text, caption and description of an image.
		wp_register_ability(
			'seopress/update-alt-text',
			array(
				'label'               => __( 'Update image alt text', 'wp-seopress-pro' ),
				'description'         => __( 'Save an alt text, caption and/or description on an image attachment, such as the suggestion of the alt text generation tool. A field left out or empty keeps its current value.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'attachment_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'The ID of the image attachment.', 'wp-seopress-pro' ),
						),
						'alt_text'      => array(
							'type'        => 'string',
							'description' => __( 'The alt text to save.', 'wp-seopress-pro' ),
						),
						'caption'       => array(
							'type'        => 'string',
							'description' => __( 'The caption to save.', 'wp-seopress-pro' ),
						),
						'description'   => array(
							'type'        => 'string',
							'description' => __( 'The description to save.', 'wp-seopress-pro' ),
						),
					),
					'required'             => array( 'attachment_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The values stored on the image after the update.', 'wp-seopress-pro' ),
					'properties'  => array(
						'attachment_id' => array( 'type' => 'integer' ),
						'alt_text'      => array( 'type' => 'string' ),
						'caption'       => array( 'type' => 'string' ),
						'description'   => array( 'type' => 'string' ),
					),
				),
				'permission_callback' => array( $this, 'canUpdateAltText' ),
				'execute_callback'    => array( $this, 'updateAltText' ),
				'meta'                => $this->abilityMeta(
					array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					)
				),
			)
		);

		// 16. Internal link suggestions for a post.
		wp_register_ability(
			'seopress/suggest-internal-links',
			array(
				'label'               => __( 'Suggest internal links', 'wp-seopress-pro' ),
				'description'         => __( 'Suggest other posts of the site to link to from a post, the same suggestions as the Internal Linking tab of the SEO metabox. Each suggestion gives the keyword the two posts share, which can serve as the anchor text, and the post to link to. Nothing is changed.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->postIdSchema(),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'post_id'     => array( 'type' => 'integer' ),
						'suggestions' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'keyword'     => array( 'type' => 'string' ),
									'post_id'     => array( 'type' => 'integer' ),
									'title'       => array( 'type' => 'string' ),
									'permalink'   => array( 'type' => 'string' ),
									'post_status' => array( 'type' => 'string' ),
									'score'       => array( 'type' => 'number' ),
								),
							),
						),
					),
				),
				'permission_callback' => array( $this, 'canEditPost' ),
				'execute_callback'    => array( $this, 'suggestInternalLinks' ),
				'meta'                => $this->abilityMeta(
					array(
						'readonly'   => true,
						'idempotent' => true,
					)
				),
			)
		);

		// 17. Site Audit issues.
		wp_register_ability(
			'seopress/list-site-audit-issues',
			array(
				'label'               => __( 'List Site Audit issues', 'wp-seopress-pro' ),
				'description'         => __( 'List the issues found by the last SEOPress Site Audit scan. Without a type, returns every issue type with its number of active and ignored issues, and the other parameters are not used. With a type, returns the issues of that type, one per post, paginated. For example, the "internal_links" type lists the posts no other post links to.', 'wp-seopress-pro' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'type'            => array(
							'type'        => 'string',
							'enum'        => array_keys( SEOIssues::getData() ),
							'description' => __( 'The issue type to list. Leave it out to get the list of types with their counts.', 'wp-seopress-pro' ),
						),
						'page'            => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page'        => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 25,
						),
						'include_ignored' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Also list the issues a user marked as ignored.', 'wp-seopress-pro' ),
						),
						'search'          => array(
							'type'        => 'string',
							'description' => __( 'Only the issues whose post title, issue label or target keyword contains this text.', 'wp-seopress-pro' ),
						),
						'priority'        => array(
							'type'        => 'array',
							'items'       => array(
								'type' => 'string',
								'enum' => array( 'high', 'medium', 'low', 'good' ),
							),
							'description' => __( 'Only the issues of these priorities.', 'wp-seopress-pro' ),
						),
						'issue_name'      => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => __( 'Only the issues of these names, such as "internal_links_missing".', 'wp-seopress-pro' ),
						),
					),
					'additionalProperties' => false,
					// Every property is optional, so a caller may send no input,
					// as a plain GET on the REST run route does. Core only fills
					// a missing input from this top-level default.
					'default'              => array(),
				),
				'output_schema'       => $this->siteAuditIssuesOutputSchema(),
				'permission_callback' => function () {
					return ( new SiteAuditApi() )->permissionCallback();
				},
				'execute_callback'    => array( $this, 'listSiteAuditIssues' ),
				'meta'                => $this->abilityMeta(
					array(
						'readonly'   => true,
						'idempotent' => true,
					)
				),
			)
		);
	}

	/**
	 * Output schema of seopress/list-site-audit-issues.
	 *
	 * The ability answers one of two objects: the issue types with their
	 * counts when no type is given, or one page of issues of a type. The rows
	 * of a page are the ones of the Site Audit REST route, with its camelCase
	 * keys.
	 *
	 * @since 10.5.0
	 *
	 * @return array
	 */
	protected function siteAuditIssuesOutputSchema() {
		$types = array(
			'type'        => 'object',
			'title'       => 'types',
			'description' => __( 'Without a type in the input: every issue type with its number of active and ignored issues.', 'wp-seopress-pro' ),
			'required'    => array( 'types' ),
			'properties'  => array(
				'types' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'type'    => array( 'type' => 'string' ),
							'title'   => array( 'type' => 'string' ),
							'active'  => array( 'type' => 'integer' ),
							'ignored' => array( 'type' => 'integer' ),
							'total'   => array( 'type' => 'integer' ),
						),
					),
				),
			),
		);

		$issues = array(
			'type'        => 'object',
			'title'       => 'issues',
			'description' => __( 'With a type in the input: one page of the issues of that type, one row per post. The keys of the rows are in camelCase, as in the Site Audit REST route.', 'wp-seopress-pro' ),
			'required'    => array( 'data', 'total', 'totalPages' ),
			'properties'  => array(
				'data'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'             => array( 'type' => 'integer' ),
							'postId'         => array( 'type' => 'integer' ),
							'postTitle'      => array( 'type' => 'string' ),
							'postType'       => array( 'type' => 'string' ),
							'permalink'      => array( 'type' => 'string' ),
							'editLink'       => array( 'type' => 'string' ),
							'issueName'      => array( 'type' => 'string' ),
							'issueNameLabel' => array( 'type' => 'string' ),
							'description'    => array(
								'type'        => 'string',
								'description' => __( 'HTML description of the issue.', 'wp-seopress-pro' ),
							),
							'priority'       => array( 'type' => 'string' ),
							'ignored'        => array( 'type' => 'boolean' ),
							'targetKeyword'  => array( 'type' => 'string' ),
							'gscClicks'      => array( 'type' => 'integer' ),
							'gscImpressions' => array( 'type' => 'integer' ),
							'gscPosition'    => array( 'type' => 'number' ),
						),
					),
				),
				'total'      => array( 'type' => 'integer' ),
				'totalPages' => array( 'type' => 'integer' ),
				'gscEnabled' => array( 'type' => 'boolean' ),
				'issueNames' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'value' => array( 'type' => 'string' ),
							'label' => array( 'type' => 'string' ),
						),
					),
				),
			),
		);

		return array(
			'type'        => 'object',
			'description' => __( 'The issue types with their counts, or one page of issues of a type.', 'wp-seopress-pro' ),
			'oneOf'       => array( $types, $issues ),
		);
	}

	/**
	 * Internal link suggestions for a post.
	 *
	 * Runs the controller behind the Internal Linking tab. The index it reads
	 * also holds drafts and pending posts, so a suggestion is only answered
	 * when the caller may read its post: an author must not learn the title of
	 * someone else's draft through it.
	 *
	 * @since 10.5.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function suggestInternalLinks( $input ) {
		$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;

		$result = $this->runController( new GetSignificantKeywords(), 'processGet', 'GET', array( 'id' => $post_id ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$suggestions = array();

		foreach ( isset( $result['suggestions'] ) ? (array) $result['suggestions'] : array() as $item ) {
			$target_id = isset( $item['post_id'] ) ? (int) $item['post_id'] : 0;

			if ( $target_id < 1 || ! current_user_can( 'read_post', $target_id ) ) {
				continue;
			}

			$suggestions[] = array(
				'keyword'     => (string) $item['word'],
				'post_id'     => $target_id,
				'title'       => wp_strip_all_tags( (string) get_the_title( $target_id ) ),
				'permalink'   => (string) get_permalink( $target_id ),
				'post_status' => (string) get_post_status( $target_id ),
				'score'       => isset( $item['score'] ) ? (float) $item['score'] : 0.0,
			);
		}

		return array(
			'post_id'     => $post_id,
			'suggestions' => $suggestions,
		);
	}

	/**
	 * List the Site Audit issue types, or the issues of one type.
	 *
	 * The issues of a type come from the controller of the Site Audit screen, so
	 * the rows are the ones the screen shows. The REST route applies its
	 * defaults through its argument definitions, which a direct call skips:
	 * every parameter the controller reads is set here.
	 *
	 * The types are counted here rather than by the /site-audit/issues route,
	 * whose "active" count includes the ignored issues.
	 *
	 * @since 10.5.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function listSiteAuditIssues( $input = array() ) {
		$input      = is_array( $input ) ? $input : array();
		$controller = new SiteAuditApi();

		if ( empty( $input['type'] ) ) {
			$counts = seopress_pro_get_service( 'SiteAudit' )->countIssuesByType();
			$types  = array();

			foreach ( SEOIssues::getData() as $type => $meta ) {
				$active  = isset( $counts[ $type ] ) ? $counts[ $type ]['active'] : 0;
				$ignored = isset( $counts[ $type ] ) ? $counts[ $type ]['ignored'] : 0;

				$types[] = array(
					'type'    => $type,
					'title'   => isset( $meta['title'] ) ? wp_strip_all_tags( $meta['title'] ) : $type,
					'active'  => $active,
					'ignored' => $ignored,
					'total'   => $active + $ignored,
				);
			}

			return array( 'types' => $types );
		}

		// The type is checked by the "enum" of the input schema. A read-only
		// ability runs over GET, where every value of the query string is a
		// string. The REST run route coerces the input to the schema types
		// from WordPress 7.1, and execute() does it for every caller from 7.2.
		// Over REST on 6.9 and 7.0, or through a direct execute() before 7.2,
		// "false" still arrives as a string, which is not empty: the boolean
		// is read with rest_sanitize_boolean().
		return $this->runController(
			$controller,
			'processGetIssueDetails',
			'GET',
			array(
				'type'       => sanitize_key( (string) $input['type'] ),
				'page'       => isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1,
				'per_page'   => isset( $input['per_page'] ) ? min( 100, max( 1, (int) $input['per_page'] ) ) : 25,
				'ignored'    => isset( $input['include_ignored'] ) && rest_sanitize_boolean( $input['include_ignored'] ) ? 1 : 0,
				'search'     => isset( $input['search'] ) ? sanitize_text_field( (string) $input['search'] ) : '',
				'orderby'    => 'priority',
				'order'      => 'asc',
				'issue_name' => isset( $input['issue_name'] ) ? $controller->sanitizeSlugList( $input['issue_name'] ) : array(),
				'priority'   => isset( $input['priority'] ) ? $controller->sanitizeSlugList( $input['priority'] ) : array(),
			)
		);
	}

	/**
	 * Permission callback for per-post abilities.
	 *
	 * @since 9.9.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return bool|\WP_Error
	 */
	public function canEditPost( $input, $key = 'post_id' ) {
		$post_id = isset( $input[ $key ] ) ? (int) $input[ $key ] : 0;

		if ( $post_id < 1 || ! get_post( $post_id ) ) {
			return new WP_Error(
				'seopress_ability_invalid_post',
				__( 'The provided post does not exist.', 'wp-seopress-pro' )
			);
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'seopress_ability_forbidden',
				__( 'You are not allowed to edit this post.', 'wp-seopress-pro' )
			);
		}

		return true;
	}

	/**
	 * Whether the caller may run an AI generation on the given object.
	 *
	 * Editing the object is necessary and not sufficient. The settings carry a
	 * list of roles allowed to use AI, and every ordinary generation route
	 * enforces it through seopress_ai_generation_check(). The abilities checked
	 * the capability alone, so a role deliberately excluded from AI could still
	 * reach the providers through the Abilities API or MCP and spend the site's
	 * key. See SEC-05.
	 *
	 * @since 10.4.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return true|\WP_Error
	 */
	public function canGenerateWithAi( $input, $key = 'post_id' ) {
		$allowed = $this->canEditPost( $input, $key );

		if ( true !== $allowed ) {
			return $allowed;
		}

		if ( ! function_exists( 'seopress_ai_generation_check' ) ) {
			return true;
		}

		$post_id = isset( $input[ $key ] ) ? (int) $input[ $key ] : 0;

		if ( seopress_ai_generation_check( $post_id, 'edit_post', 'ability' ) ) {
			return true;
		}

		return new WP_Error(
			'seopress_ability_ai_forbidden',
			__( 'Your role is not allowed to use AI generation features.', 'wp-seopress-pro' )
		);
	}

	/**
	 * Whether the caller may save generated text on the given image.
	 *
	 * The checks of the generation, as the ability applies its output, plus the
	 * object itself: the fields map onto post_excerpt and post_content, so on an
	 * ordinary post they would overwrite the article.
	 *
	 * @since 10.5.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return true|\WP_Error
	 */
	public function canUpdateAltText( $input ) {
		$allowed = $this->canGenerateWithAi( $input, 'attachment_id' );

		if ( true !== $allowed ) {
			return $allowed;
		}

		if ( ! wp_attachment_is_image( (int) $input['attachment_id'] ) ) {
			return new WP_Error(
				'seopress_ability_invalid_attachment',
				__( 'The provided attachment is not an image.', 'wp-seopress-pro' )
			);
		}

		return true;
	}

	/**
	 * Whether the caller may run an AI generation on the given term.
	 *
	 * The checks of the term metabox's AJAX generation handler, in the same
	 * order: the term exists, the user may edit it, and the AI role gate of
	 * Advanced > Security lets them through. On top, the taxonomy has to be
	 * one the term SEO metabox is offered on.
	 *
	 * @since 10.4.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return true|\WP_Error
	 */
	public function canGenerateTermWithAi( $input ) {
		$term_id = isset( $input['term_id'] ) ? (int) $input['term_id'] : 0;
		$term    = $term_id > 0 ? get_term( $term_id ) : null;

		if ( ! $term instanceof \WP_Term ) {
			return new WP_Error(
				'seopress_ability_invalid_term',
				__( 'The provided term does not exist.', 'wp-seopress-pro' )
			);
		}

		if ( ! current_user_can( 'edit_term', $term->term_id ) ) {
			return new WP_Error(
				'seopress_ability_forbidden',
				__( 'You are not allowed to edit this term.', 'wp-seopress-pro' )
			);
		}

		// The free plugin decides which taxonomies have a term SEO metabox.
		// An older free version lacks the helper: fall back on the public,
		// viewable taxonomies it builds that list from.
		$supported = function_exists( 'seopress_abilities_taxonomy_supported' )
			? seopress_abilities_taxonomy_supported( $term->taxonomy )
			: is_taxonomy_viewable( $term->taxonomy );

		if ( ! $supported ) {
			return new WP_Error(
				'seopress_ability_unsupported_taxonomy',
				__( 'The SEO metadata of this taxonomy cannot be edited: it is not public, or its SEO metabox is disabled.', 'wp-seopress-pro' )
			);
		}

		if ( function_exists( 'seopress_ai_generation_check' ) && ! seopress_ai_generation_check( $term->term_id, 'edit_term', 'ability' ) ) {
			return new WP_Error(
				'seopress_ability_ai_forbidden',
				__( 'Your role is not allowed to use AI generation features.', 'wp-seopress-pro' )
			);
		}

		return true;
	}

	/**
	 * Generate an AI SEO title suggestion for a term.
	 *
	 * @since 10.4.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function generateTermTitle( $input ) {
		$result = $this->generateForTerm( $input, 'title' );

		if ( ! empty( $result['title'] ) ) {
			return array( 'title' => $result['title'] );
		}

		return new WP_Error(
			'seopress_ability_generation_failed',
			! empty( $result['message'] ) ? $result['message'] : __( 'The title could not be generated.', 'wp-seopress-pro' )
		);
	}

	/**
	 * Generate an AI meta description suggestion for a term.
	 *
	 * @since 10.4.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function generateTermDescription( $input ) {
		$result = $this->generateForTerm( $input, 'desc' );

		if ( ! empty( $result['desc'] ) ) {
			return array( 'description' => $result['desc'] );
		}

		return new WP_Error(
			'seopress_ability_generation_failed',
			! empty( $result['message'] ) ? $result['message'] : __( 'The meta description could not be generated.', 'wp-seopress-pro' )
		);
	}

	/**
	 * Run the term generation the term metabox uses, for one field.
	 *
	 * @since 10.4.0
	 *
	 * @param array  $input The ability input.
	 * @param string $meta  "title" or "desc".
	 *
	 * @return array The generateTermTitlesDesc() result.
	 */
	protected function generateForTerm( $input, $meta ) {
		$term_id = isset( $input['term_id'] ) ? (int) $input['term_id'] : 0;
		$term    = get_term( $term_id );
		$lang    = ! empty( $input['lang'] ) ? sanitize_text_field( $input['lang'] ) : '';

		if ( ! $term instanceof \WP_Term ) {
			return array();
		}

		return seopress_pro_get_service( 'Completions' )->generateTermTitlesDesc( $term->term_id, $term->taxonomy, $meta, $lang );
	}

	/**
	 * Generate an AI SEO title suggestion for a post.
	 *
	 * @since 10.0.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function generateTitle( $input ) {
		$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
		$lang    = ! empty( $input['lang'] ) ? sanitize_text_field( $input['lang'] ) : '';

		$result = seopress_pro_get_service( 'Completions' )->generateTitlesDesc( $post_id, 'title', $lang );

		if ( ! empty( $result['title'] ) ) {
			return array( 'title' => $result['title'] );
		}

		return new WP_Error(
			'seopress_ability_generation_failed',
			! empty( $result['message'] ) ? $result['message'] : __( 'The title could not be generated.', 'wp-seopress-pro' )
		);
	}

	/**
	 * Generate an AI meta description suggestion for a post.
	 *
	 * @since 10.0.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function generateDescription( $input ) {
		$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
		$lang    = ! empty( $input['lang'] ) ? sanitize_text_field( $input['lang'] ) : '';

		$result = seopress_pro_get_service( 'Completions' )->generateTitlesDesc( $post_id, 'desc', $lang );

		if ( ! empty( $result['desc'] ) ) {
			return array( 'description' => $result['desc'] );
		}

		return new WP_Error(
			'seopress_ability_generation_failed',
			! empty( $result['message'] ) ? $result['message'] : __( 'The meta description could not be generated.', 'wp-seopress-pro' )
		);
	}

	/**
	 * Generate an AI alt text and caption for an image attachment.
	 *
	 * @since 10.0.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function generateAltText( $input ) {
		$attachment_id = isset( $input['attachment_id'] ) ? (int) $input['attachment_id'] : 0;

		// The last argument is what makes this ability honest. Its description
		// promises the suggestion is returned and not saved, and it is annotated
		// readonly, which is what an MCP connection granted the read-only scope
		// is served on and what a client reads before deciding whether to ask
		// the user. Without it the call wrote the alt text, the caption and the
		// description, so a connection the user had limited to reading mutated
		// three fields of their media without a prompt.
		$result = seopress_pro_get_service( 'Completions' )->generateImgAltText(
			$attachment_id,
			'alt_text',
			'en_US',
			true,
			null,
			null,
			false
		);

		if ( ! empty( $result['alt_text'] ) ) {
			// The description is generated, and billed, in the same call. It
			// used to be dropped here, so the caller paid for three fields and
			// received two.
			return array(
				'alt_text'    => $result['alt_text'],
				'caption'     => isset( $result['caption'] ) ? $result['caption'] : '',
				'description' => isset( $result['description'] ) ? $result['description'] : '',
			);
		}

		return new WP_Error(
			'seopress_ability_generation_failed',
			! empty( $result['message'] ) ? $result['message'] : __( 'The alt text could not be generated.', 'wp-seopress-pro' )
		);
	}

	/**
	 * Save the alt text, caption and description of an image.
	 *
	 * Goes through the method the bulk review saves with, so the sanitizing and
	 * the seopress_update_alt, _caption and _description filters apply here too.
	 * That method also decides what counts as empty, so a value that sanitizes to
	 * nothing keeps the stored one and is answered like a value left out.
	 *
	 * @since 10.5.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function updateAltText( $input ) {
		$attachment_id = isset( $input['attachment_id'] ) ? (int) $input['attachment_id'] : 0;
		$values        = array_intersect_key( $input, array_flip( array( 'alt_text', 'caption', 'description' ) ) );

		$saved = seopress_pro_get_service( 'Completions' )->saveImageMeta( $attachment_id, $values );

		if ( empty( $saved ) ) {
			return new WP_Error(
				'seopress_ability_nothing_to_save',
				__( 'Provide an alt text, a caption or a description to save.', 'wp-seopress-pro' )
			);
		}

		$attachment = get_post( $attachment_id );

		return array(
			'attachment_id' => $attachment_id,
			'alt_text'      => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'caption'       => $attachment->post_excerpt,
			'description'   => $attachment->post_content,
		);
	}

	/**
	 * Update the target keywords used for content analysis.
	 *
	 * @since 10.0.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return array
	 */
	public function updateTargetKeywords( $input ) {
		$post_id  = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
		$keywords = isset( $input['keywords'] ) ? sanitize_text_field( $input['keywords'] ) : '';

		update_post_meta( $post_id, '_seopress_analysis_target_kw', $keywords );

		return array( 'success' => true );
	}

	/**
	 * Download an external image and add it to the Media Library.
	 *
	 * @since 10.0.0
	 *
	 * @param array $input The ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function uploadImage( $input ) {
		$image_url = isset( $input['image_url'] ) ? esc_url_raw( $input['image_url'] ) : '';
		$post_id   = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
		$alt_text  = isset( $input['alt_text'] ) ? sanitize_text_field( $input['alt_text'] ) : '';
		$caption   = isset( $input['caption'] ) ? sanitize_text_field( $input['caption'] ) : '';
		$desc      = isset( $input['description'] ) ? sanitize_textarea_field( $input['description'] ) : '';

		if ( empty( $image_url ) || 0 !== strpos( $image_url, 'http' ) ) {
			return new WP_Error(
				'seopress_ability_invalid_url',
				__( 'A valid HTTP/HTTPS image URL is required.', 'wp-seopress-pro' )
			);
		}

		// If the image already lives on this site, reuse the existing attachment.
		$upload_dir = wp_get_upload_dir();
		if ( ! empty( $upload_dir['baseurl'] ) && 0 === strpos( $image_url, $upload_dir['baseurl'] ) ) {
			$existing_id = attachment_url_to_postid( $image_url );
			if ( $existing_id ) {
				// Only mutate an existing attachment's metadata if the user can edit it;
				// the upload_files capability alone must not allow editing arbitrary media.
				if ( ! current_user_can( 'edit_post', $existing_id ) ) {
					$alt_text = '';
					$caption  = '';
				}

				return $this->attachmentPayload( $existing_id, $alt_text, $caption );
			}
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// WordPress validates the file type and size during the sideload.
		$attachment_id = media_sideload_image( $image_url, $post_id, $desc, 'id' );

		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		return $this->attachmentPayload( $attachment_id, $alt_text, $caption );
	}

	/**
	 * Apply alt text / caption and build the response payload for an attachment.
	 *
	 * @since 10.0.0
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $alt_text      Optional alt text to store.
	 * @param string $caption       Optional caption to store.
	 *
	 * @return array
	 */
	protected function attachmentPayload( $attachment_id, $alt_text = '', $caption = '' ) {
		$attachment_id = (int) $attachment_id;

		if ( '' !== $alt_text ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt_text );
		}

		if ( '' !== $caption ) {
			wp_update_post(
				array(
					'ID'           => $attachment_id,
					'post_excerpt' => $caption,
				)
			);
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );

		return array(
			'success'       => true,
			'attachment_id' => $attachment_id,
			'url'           => wp_get_attachment_url( $attachment_id ),
			'width'         => isset( $metadata['width'] ) ? (int) $metadata['width'] : 0,
			'height'        => isset( $metadata['height'] ) ? (int) $metadata['height'] : 0,
		);
	}

	/**
	 * Wrap an existing SEOPress PRO REST controller and adapt its response.
	 *
	 * Both query/body params are populated so controllers using
	 * get_param()/get_params() and get_json_params() behave identically.
	 *
	 * @since 9.9.0
	 *
	 * @param object $controller  The controller instance.
	 * @param string $method      The controller method to call.
	 * @param string $http_method The simulated HTTP method.
	 * @param array  $params      The request parameters.
	 *
	 * @return mixed|\WP_Error
	 */
	protected function runController( $controller, $method, $http_method, $params = array() ) {
		$request = new \WP_REST_Request( $http_method );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		if ( ! empty( $params ) ) {
			$request->add_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $params ) );
		}

		try {
			$response = $controller->$method( $request );
		} catch ( \Throwable $e ) {
			return new WP_Error(
				'seopress_ability_execution_failed',
				__( 'The SEOPress action could not be completed.', 'wp-seopress-pro' )
			);
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( $response instanceof \WP_REST_Response ) {
			$status = $response->get_status();
			if ( $status >= 400 ) {
				return new WP_Error(
					'seopress_ability_execution_failed',
					__( 'The SEOPress action returned an error.', 'wp-seopress-pro' ),
					array( 'status' => $status )
				);
			}

			return $response->get_data();
		}

		return $response;
	}

	/**
	 * Build the "meta" array of an ability.
	 *
	 * Delegates to the free plugin helper, which owns the exposure rules
	 * (meta.mcp.public for MCP clients, meta.show_in_rest for the REST API
	 * on WordPress 6.9/7.0). The fallback covers Pro running alongside a free
	 * version that predates the helper, and stays disabled by default.
	 *
	 * @since 10.2.0
	 *
	 * @param array $annotations The MCP annotations.
	 *
	 * @return array
	 */
	protected function abilityMeta( $annotations ) {
		if ( function_exists( 'seopress_abilities_api_meta' ) ) {
			return seopress_abilities_api_meta( $annotations );
		}

		$exposed = function_exists( 'seopress_abilities_api_rest_enabled' ) && seopress_abilities_api_rest_enabled();

		return array(
			'public'       => $exposed,
			'show_in_rest' => $exposed,
			'mcp'          => array(
				'public' => $exposed,
				'type'   => 'tool',
			),
			'annotations'  => $annotations,
		);
	}

	/**
	 * Reusable { id } input schema.
	 *
	 * @since 9.9.0
	 *
	 * @param string $description The id description.
	 *
	 * @return array
	 */
	protected function idSchema( $description ) {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => $description,
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Input schema of the term generation abilities.
	 *
	 * @since 10.4.0
	 *
	 * @return array
	 */
	protected function termGenerationInputSchema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'term_id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'The ID of the term (category, tag, product category or custom taxonomy term).', 'wp-seopress-pro' ),
				),
				'lang'    => array(
					'type'        => 'string',
					'description' => __( 'Optional language/locale (e.g. en_US). Defaults to the site language.', 'wp-seopress-pro' ),
				),
			),
			'required'             => array( 'term_id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Reusable { post_id } input schema.
	 *
	 * @since 9.9.0
	 *
	 * @return array
	 */
	protected function postIdSchema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'post_id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'The ID of the post.', 'wp-seopress-pro' ),
				),
			),
			'required'             => array( 'post_id' ),
			'additionalProperties' => false,
		);
	}
}
