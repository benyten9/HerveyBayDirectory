<?php
/**
 * Read-only project abilities.
 *
 * @package DoubleScale\Pro\Modules\Projects
 */

namespace DoubleScale\Pro\Modules\Projects\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\Abilities\AbilityScope;
use DoubleScale\Pro\Modules\Projects\Services\ProjectTeam;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Modules\Contacts\Models\ContactModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectStatusModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectTagModel;
use DoubleScale\Pro\Modules\CustomFields\Models\CustomFieldModel;
use DoubleScale\Pro\Modules\Projects\Services\ProjectManager;

/**
 * Projects tie contacts, deals, tasks, and invoices together, so they are the
 * natural answer to "where does this piece of work stand".
 *
 * Gate 3 keys on `owner_id`. Note the two-level permission model here differs
 * from Sales: `has_project_access()` decides whether you may use the module at
 * all, `can_manage_all_projects()` decides whether you see everyone's.
 */
final class ProjectAbilities {

	/**
	 * Ability definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$permission = array( Permissions::class, 'has_project_access' );

		return array(
			'doublescale/list-projects'         => array(
				'module_slug'      => 'projects',
				'label'            => __( 'List projects', 'doublescale' ),
				'description'      => __( 'List projects with status, owner, linked contact, budget, progress, and due date. Unless you can manage all projects you see only projects you own or are on the team of.', 'doublescale' ),
				'category'         => AbilityCategories::PROJECTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'status_id'  => array(
							'type'        => 'integer',
							'description' => 'Only projects in this status. Use list-project-statuses to find ids.',
						),
						'contact_id' => array(
							'type'        => 'integer',
							'description' => 'Only projects for this contact.',
						),
						'tag_id'     => array(
							'type'        => 'integer',
							'description' => 'Only projects with this project tag. Use list-project-tags to find ids.',
						),
						'search'     => array(
							'type'        => 'string',
							'description' => 'Match on project title.',
						),
						'limit'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
						'offset'     => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
				'execute_callback' => array( self::class, 'list_projects' ),
			),

			'doublescale/get-project'           => array(
				'module_slug'      => 'projects',
				'label'            => __( 'Get project', 'doublescale' ),
				'description'      => __( 'One project with its description, status, owner, contact, linked deal, budget, dates, progress, tags, and every project custom field (id, name, type, choices, value).', 'doublescale' ),
				'category'         => AbilityCategories::PROJECTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'Project id.',
						),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => array( self::class, 'get_project' ),
			),

			'doublescale/list-project-statuses' => array(
				'module_slug'      => 'projects',
				'label'            => __( 'List project statuses', 'doublescale' ),
				'description'      => __( 'The project statuses configured on this site, in board order, flagging which ones count as complete. Statuses are site-defined, not a fixed list.', 'doublescale' ),
				'category'         => AbilityCategories::PROJECTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
				'execute_callback' => array( self::class, 'list_project_statuses' ),
			),

			'doublescale/create-project'        => array(
				'module_slug'      => 'projects',
				'label'            => __( 'Create a project', 'doublescale' ),
				'description'      => __( 'Create a project in one of the site\'s statuses. Call list-project-statuses first for valid status ids. Creating a project can start an automation.', 'doublescale' ),
				'category'         => AbilityCategories::PROJECTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'title'       => array(
							'type'        => 'string',
							'description' => 'Project name.',
						),
						'status_id'   => array(
							'type'        => 'integer',
							'description' => 'Status id from list-project-statuses.',
						),
						'description' => array(
							'type'        => 'string',
							'description' => 'What the project covers.',
						),
						'contact_id'  => array(
							'type'        => 'integer',
							'description' => 'Client this project is for.',
						),
						'budget'      => array(
							'minimum'     => 0,
							'type'        => 'number',
							'description' => 'Project budget.',
						),
						'due_date'    => array(
							'type'        => 'string',
							'description' => 'Due date as YYYY-MM-DD.',
						),
					),
					'required'   => array( 'title', 'status_id' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => false,
						'openWorldHint' => true,
					),
				),
				'execute_callback' => array( self::class, 'create_project' ),
			),

			'doublescale/update-project'        => array(
				'module_slug'      => 'projects',
				'label'            => __( 'Update a project', 'doublescale' ),
				'description'      => __( 'Change a project\'s title, status, budget, due date, custom fields or tags. Call get-project for its custom field ids and choices, and list-project-tags for tag ids. Moving a project to a completed status, changing a custom field or adding a tag can start an automation. You can only update projects you own unless you manage all projects.', 'doublescale' ),
				'category'         => AbilityCategories::PROJECTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'             => array(
							'type'        => 'integer',
							'description' => 'Project id.',
						),
						'title'          => array(
							'type'        => 'string',
							'description' => 'New title.',
						),
						'status_id'      => array(
							'type'        => 'integer',
							'description' => 'New status id from list-project-statuses.',
						),
						'description'    => array(
							'type'        => 'string',
							'description' => 'New description.',
						),
						'budget'         => array(
							'minimum'     => 0,
							'type'        => 'number',
							'description' => 'New budget.',
						),
						'due_date'       => array(
							'type'        => 'string',
							'description' => 'New due date as YYYY-MM-DD.',
						),
						'custom_fields'  => array(
							'type'                 => 'object',
							'description'          => 'Custom field values keyed by custom field id (from get-project), e.g. {"12": "Ready", "15": ["SEO", "Ads"]}. Fields left out keep their value; an empty string clears one.',
							'additionalProperties' => array(
								'type' => array( 'string', 'number', 'boolean', 'array' ),
							),
						),
						'add_tag_ids'    => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'description' => 'Project tag ids to add (from list-project-tags).',
						),
						'remove_tag_ids' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'description' => 'Project tag ids to remove.',
						),
					),
					'required'   => array( 'id' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => true,
						'openWorldHint' => true,
					),
				),
				'execute_callback' => array( self::class, 'update_project' ),
			),

			'doublescale/list-project-tags'     => array(
				'module_slug'      => 'projects',
				'label'            => __( 'List project tags', 'doublescale' ),
				'description'      => __( 'The project tags on this site (kept apart from contact tags), with how many projects have each. Use the ids with update-project and list-projects.', 'doublescale' ),
				'category'         => AbilityCategories::PROJECTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
				'execute_callback' => array( self::class, 'list_project_tags' ),
			),

			'doublescale/get-project-summary'   => array(
				'module_slug'      => 'projects',
				'label'            => __( 'Get project summary', 'doublescale' ),
				'description'      => __( 'Project counts grouped by status, plus how many are overdue. Statuses are site-defined, so the groups come back with their names rather than a fixed list. Scoped the same way as list-projects: if your scope is "own", these are your projects only.', 'doublescale' ),
				'category'         => AbilityCategories::PROJECTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
				'execute_callback' => array( self::class, 'get_project_summary' ),
			),
		);
	}

	/**
	 * Project counts by status, plus overdue.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function get_project_summary( $input ) {
		unset( $input );

		$sees_all = self::sees_all();

		$by_status = array();
		foreach ( ProjectStatusModel::query()->get() as $status ) {
			$query = ProjectModel::query()->where( 'status_id', (int) $status->id );
			self::scope( $query, $sees_all );

			$by_status[] = array(
				'status_id' => (int) $status->id,
				'name'      => (string) $status->name,
				'count'     => (int) $query->count(),
			);
		}

		$total_query = ProjectModel::query();
		self::scope( $total_query, $sees_all );

		// Overdue means past its due date and not in a status that counts as
		// complete — a finished project with a past due date is not late.
		$complete_ids = ProjectStatusModel::query()
			->where( 'is_completed', 1 )
			->pluck( 'id' )
			->all();

		$overdue_query = ProjectModel::query()
			->whereNotNull( 'due_date' )
			->where( 'due_date', '<', gmdate( 'Y-m-d' ) );

		if ( ! empty( $complete_ids ) ) {
			$overdue_query->whereNotIn( 'status_id', $complete_ids );
		}

		self::scope( $overdue_query, $sees_all );

		return array(
			'total'     => (int) $total_query->count(),
			'overdue'   => (int) $overdue_query->count(),
			'by_status' => $by_status,
			'scope'     => AbilityScope::label( $sees_all ),
		);
	}

	/**
	 * Create a project.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_project( array $input ) {
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'title', 'status_id' ) ),
				self::blank_title( $input ),
				AbilityInput::id( $input['status_id'] ?? null, 'status_id' ),
				AbilityInput::id( $input['contact_id'] ?? null, 'contact_id' ),
				AbilityInput::date( $input['due_date'] ?? null, 'due_date' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$missing = self::assert_status_exists( (int) $input['status_id'] );
		if ( $missing ) {
			return $missing;
		}

		if ( ! empty( $input['contact_id'] )
			&& \DoubleScale\Core\Scope\OwnerScope::current()->apply_contact_visibility( ContactModel::query() )->where( 'id', (int) $input['contact_id'] )->count() < 1 ) {
			return AbilityResult::not_found(
				sprintf(
					/* translators: %d: contact id */
					__( 'No contact exists with id %d.', 'doublescale' ),
					(int) $input['contact_id']
				)
			);
		}

		$data = array(
			'title'       => sanitize_text_field( (string) $input['title'] ),
			'status_id'   => (int) $input['status_id'],
			// Shown as HTML, on the share link too: the same cleaning as the screen.
			'description' => isset( $input['description'] ) ? wp_kses_post( (string) $input['description'] ) : '',
			'owner_id'    => get_current_user_id(),
		);

		if ( ! empty( $input['contact_id'] ) ) {
			$data['contact_id'] = (int) $input['contact_id'];
		}
		if ( isset( $input['budget'] ) ) {
			$data['budget'] = (float) $input['budget'];
		}
		if ( ! empty( $input['due_date'] ) ) {
			$data['due_date'] = (string) $input['due_date'];
		}

		$project = ProjectManager::instance()->create_project( $data );

		if ( ! $project ) {
			return new \WP_Error(
				'doublescale_project_not_created',
				__( 'The project could not be created.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		return array(
			'created'    => true,
			'project_id' => (int) $project->id,
			'title'      => $project->title,
		);
	}

	/**
	 * Update a project.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_project( array $input ) {
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'id' ) ),
				AbilityInput::id( $input['id'] ?? null, 'id' ),
				AbilityInput::id( $input['status_id'] ?? null, 'status_id' ),
				self::blank_title( $input ),
				AbilityInput::date( $input['due_date'] ?? null, 'due_date' ),
				self::invalid_custom_fields( $input['custom_fields'] ?? null ),
				self::invalid_tag_ids( $input, 'add_tag_ids' ),
				self::invalid_tag_ids( $input, 'remove_tag_ids' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$project = ProjectModel::query()->where( 'id', (int) $input['id'] )->first();
		if ( ! $project ) {
			return AbilityResult::not_found( __( 'No project found with that id.', 'doublescale' ) );
		}

		$forbidden = AbilityScope::assert_owns(
			$project,
			'owner_id',
			self::sees_all(),
			__( 'This project is not assigned to you.', 'doublescale' )
		);
		if ( $forbidden ) {
			return $forbidden;
		}

		if ( ! empty( $input['status_id'] ) ) {
			$missing = self::assert_status_exists( (int) $input['status_id'] );
			if ( $missing ) {
				return $missing;
			}
		}

		$data = array();
		foreach ( array( 'title', 'description', 'due_date' ) as $field ) {
			if ( isset( $input[ $field ] ) ) {
				$data[ $field ] = (string) $input[ $field ];
			}
		}
		if ( isset( $data['title'] ) ) {
			$data['title'] = sanitize_text_field( $data['title'] );
		}
		if ( isset( $data['description'] ) ) {
			$data['description'] = wp_kses_post( $data['description'] );
		}
		if ( isset( $input['status_id'] ) ) {
			$data['status_id'] = (int) $input['status_id'];
		}
		if ( isset( $input['budget'] ) ) {
			$data['budget'] = (float) $input['budget'];
		}

		$fields      = self::custom_field_input( $input['custom_fields'] ?? null );
		$add_tags    = array_values( array_unique( array_map( 'intval', (array) ( $input['add_tag_ids'] ?? array() ) ) ) );
		$remove_tags = array_values( array_unique( array_map( 'intval', (array) ( $input['remove_tag_ids'] ?? array() ) ) ) );

		if ( array() === $data && array() === $fields && array() === $add_tags && array() === $remove_tags ) {
			return array(
				'updated'    => false,
				'project_id' => (int) $project->id,
				'message'    => __( 'Nothing to change — supply at least one field to update.', 'doublescale' ),
			);
		}

		$changed = array_keys( $data );

		if ( array() !== $data ) {
			$updated = ProjectManager::instance()->update_project( (int) $project->id, $data );
			if ( ! $updated ) {
				return new \WP_Error(
					'doublescale_project_not_updated',
					__( 'The project could not be updated.', 'doublescale' ),
					array( 'status' => 400 )
				);
			}
			$project = $updated;
		} elseif ( ! \DoubleScale\Pro\Modules\Projects\Capabilities::can_manage_project( (int) $project->id ) ) {
			return new \WP_Error(
				'doublescale_project_not_updated',
				__( 'The project could not be updated.', 'doublescale' ),
				array( 'status' => 403 )
			);
		}

		if ( array() !== $fields ) {
			// Send the saved values too, so a required field the caller left
			// out does not block the save; unchanged values start nothing.
			$saved = array();
			foreach ( $project->custom_fields()->get() as $field ) {
				$saved[ (int) $field->id ] = $field->pivot->value ?? '';
			}
			// List form: in the keyed form an array value (a multi-choice
			// field) is read as a field object and dropped.
			$rows = array();
			foreach ( array_replace( $saved, $fields ) as $field_id => $field_value ) {
				$rows[] = array(
					'id'    => (int) $field_id,
					'value' => $field_value,
				);
			}
			$result = $project->sync_custom_fields( $rows );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$changed[] = 'custom_fields';
		}

		$tags = array(
			'added'   => array(),
			'removed' => array(),
		);
		if ( ( $add_tags || $remove_tags ) && ProjectModel::tags_ready() ) {
			$tags['removed'] = $project->remove_tags( $remove_tags );
			$tags['added']   = $project->add_tags( $add_tags );
			$changed[]       = 'tags';
		}

		return array(
			'updated'      => true,
			'project_id'   => (int) $project->id,
			'changed'      => $changed,
			'tags_added'   => $tags['added'],
			'tags_removed' => $tags['removed'],
		);
	}

	/**
	 * The custom_fields input as `[ field id => value ]` (arrays kept for
	 * multi-choice fields).
	 *
	 * @param mixed $value Input.
	 * @return array<int, mixed>
	 */
	private static function custom_field_input( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$out = array();
		foreach ( $value as $id => $field_value ) {
			if ( (int) $id <= 0 ) {
				continue;
			}
			if ( is_bool( $field_value ) ) {
				$field_value = $field_value ? '1' : '0';
			}
			$out[ (int) $id ] = is_array( $field_value )
				? array_map( 'sanitize_text_field', array_map( 'strval', $field_value ) )
				: sanitize_textarea_field( (string) $field_value );
		}

		return $out;
	}

	/**
	 * Every custom_fields key must be a project custom field.
	 *
	 * @param mixed $value Input.
	 * @return \WP_Error|null
	 */
	private static function invalid_custom_fields( $value ): ?\WP_Error {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'doublescale_invalid_input', __( 'custom_fields must be an object of custom field id to value.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$known = array();
		foreach ( CustomFieldModel::cached_for_scope( 'project' ) as $field ) {
			$known[] = (int) $field->id;
		}
		foreach ( array_keys( $value ) as $id ) {
			if ( ! in_array( (int) $id, $known, true ) ) {
				return AbilityResult::not_found(
					sprintf(
						/* translators: %s: custom field id */
						__( 'No project custom field exists with id %s. Call get-project for the project\'s custom fields.', 'doublescale' ),
						(string) $id
					)
				);
			}
		}

		return null;
	}

	/**
	 * Tag ids must be existing project tags.
	 *
	 * @param array<string, mixed> $input Input.
	 * @param string               $key   add_tag_ids or remove_tag_ids.
	 * @return \WP_Error|null
	 */
	private static function invalid_tag_ids( array $input, string $key ): ?\WP_Error {
		if ( empty( $input[ $key ] ) ) {
			return null;
		}
		if ( ! ProjectModel::tags_ready() ) {
			return new \WP_Error( 'doublescale_project_tags_unavailable', __( 'Project tags are not set up on this site yet.', 'doublescale' ), array( 'status' => 503 ) );
		}

		$ids   = array_values( array_unique( array_map( 'intval', (array) $input[ $key ] ) ) );
		$found = array_map( 'intval', ProjectTagModel::whereIn( 'id', $ids )->pluck( 'id' )->all() );
		$gone  = array_values( array_diff( $ids, $found ) );
		if ( $gone ) {
			return AbilityResult::not_found(
				sprintf(
					/* translators: %s: tag ids */
					__( 'No project tag exists with id %s. Call list-project-tags for valid ids.', 'doublescale' ),
					implode( ', ', $gone )
				)
			);
		}

		return null;
	}

	/**
	 * Project tags with their project counts.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_project_tags( array $input ): array {
		unset( $input );

		if ( ! ProjectModel::tags_ready() ) {
			return array( 'tags' => array() );
		}

		$tags   = ProjectTagModel::query()->orderBy( 'name' )->get();
		$counts = ProjectTagModel::project_counts( array_map( 'intval', $tags->pluck( 'id' )->all() ) );
		$out    = array();
		foreach ( $tags as $tag ) {
			$out[] = array(
				'id'       => (int) $tag->id,
				'name'     => $tag->name,
				'projects' => (int) ( $counts[ (int) $tag->id ] ?? 0 ),
			);
		}

		return array( 'tags' => $out );
	}

	/**
	 * A title that would be saved as nothing, or as bare markup.
	 *
	 * @since 1.11.2
	 *
	 * @param array<string, mixed> $input Tool input.
	 * @return \WP_Error|null
	 */
	private static function blank_title( array $input ): ?\WP_Error {
		return method_exists( AbilityInput::class, 'visible_text' )
			? AbilityInput::visible_text( $input['title'] ?? null, 'title' )
			: null;
	}

	/**
	 * Confirm a project status exists.
	 *
	 * Statuses are site-defined rows rather than a fixed enum, so the valid set
	 * differs per install and cannot be checked from a constant.
	 *
	 * @since 1.0.0
	 *
	 * @param int $status_id Status id.
	 * @return \WP_Error|null Null when the status exists.
	 */
	private static function assert_status_exists( int $status_id ): ?\WP_Error {
		if ( ProjectStatusModel::query()->where( 'id', $status_id )->count() > 0 ) {
			return null;
		}

		return AbilityResult::not_found(
			sprintf(
				/* translators: %d: status id */
				__( 'No project status exists with id %d. Call list-project-statuses for valid ids.', 'doublescale' ),
				$status_id
			)
		);
	}

	/**
	 * Whether the caller sees every project or only their own.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	private static function sees_all(): bool {
		return Permissions::can_manage_all_projects();
	}

	/**
	 * Limit a query to the projects the caller owns or is on the team of.
	 * Applied last so no caller filter can widen it.
	 *
	 * @param \DoubleScale\Vendor\Illuminate\Database\Eloquent\Builder $query    Project query.
	 * @param bool                                                     $sees_all Whether the caller sees every project.
	 * @return void
	 */
	private static function scope( $query, bool $sees_all ): void {
		if ( ! $sees_all ) {
			$query->involving( get_current_user_id() );
		}
	}

	/**
	 * List projects.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_projects( array $input ): array {
		$limit  = AbilityResult::limit( $input );
		$offset = AbilityResult::offset( $input );

		$query = ProjectModel::query()->with( array( 'status', 'contact' ) );

		if ( ! empty( $input['status_id'] ) ) {
			$query->where( 'status_id', (int) $input['status_id'] );
		}
		if ( ! empty( $input['contact_id'] ) ) {
			$query->where( 'contact_id', (int) $input['contact_id'] );
		}
		if ( ! empty( $input['tag_id'] ) && ProjectModel::tags_ready() ) {
			$tag_id = (int) $input['tag_id'];
			$pivot  = $GLOBALS['wpdb']->prefix . ProjectTagModel::PIVOT;
			$query->whereIn(
				'id',
				static function ( $q ) use ( $tag_id, $pivot ) {
					$q->select( 'project_id' )->from( $pivot )->where( 'tag_id', $tag_id );
				}
			);
		}

		$search = isset( $input['search'] ) ? trim( (string) $input['search'] ) : '';
		if ( '' !== $search ) {
			$query->where( 'title', 'LIKE', '%' . $GLOBALS['wpdb']->esc_like( $search ) . '%' );
		}

		// Applied last so no caller filter can widen it.
		$sees_all = self::sees_all();
		self::scope( $query, $sees_all );

		$total = (int) $query->count();

		$rows = $query->orderBy( 'created_at', 'desc' )
			->limit( $limit )
			->offset( $offset )
			->get();

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = self::shape_project( $row );
		}

		return AbilityResult::collection(
			$items,
			$total,
			$limit,
			$offset,
			array( 'scope' => AbilityScope::label( $sees_all ) )
		);
	}

	/**
	 * Get one project.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_project( array $input ) {
		$id = isset( $input['id'] ) ? (int) $input['id'] : 0;
		if ( $id <= 0 ) {
			return AbilityResult::not_found( __( 'Provide a valid project id.', 'doublescale' ) );
		}

		$project = ProjectModel::query()
			->with( array( 'status', 'contact', 'owner' ) )
			->where( 'id', $id )
			->first();

		if ( ! $project ) {
			return AbilityResult::not_found( __( 'No project found with that id.', 'doublescale' ) );
		}

		$me = get_current_user_id();
		if ( ! self::sees_all() && (int) $project->owner_id !== $me && ! ProjectTeam::is_member( (int) $project->id, $me ) ) {
			return AbilityResult::not_found( AbilityResult::HIDDEN_RECORD );
		}

		$data                    = self::shape_project( $project );
		$data['team_member_ids'] = ProjectTeam::member_ids( (int) $project->id );

		$body                = AbilityResult::truncate( (string) ( $project->description ?? '' ) );
		$data['description'] = $body['text'];
		$data['truncated']   = $body['truncated'];

		$owner         = $project->owner ?? null;
		$data['owner'] = is_object( $owner )
			? array(
				'id'   => (int) $project->owner_id,
				'name' => $owner->display_name,
			)
			: null;

		$data['deal_id']    = $project->deal_id ? (int) $project->deal_id : null;
		$data['start_date'] = $project->start_date;
		$data['tags']       = ProjectModel::tags_ready() ? ProjectTagModel::for_project( (int) $project->id ) : array();

		// Every project field, set or not, so its id and choices are known
		// before update-project.
		$values = array();
		foreach ( $project->custom_fields()->get() as $field ) {
			$values[ (int) $field->id ] = (string) ( $field->pivot->value ?? '' );
		}
		$data['custom_fields'] = array();
		foreach ( CustomFieldModel::cached_for_scope( 'project' ) as $field ) {
			$row     = array(
				'id'    => (int) $field->id,
				'name'  => $field->name,
				'type'  => $field->type,
				'value' => $values[ (int) $field->id ] ?? '',
			);
			$choices = $field->get_option_values();
			if ( ! empty( $choices ) ) {
				$row['choices'] = array_values( (array) $choices );
			}
			$data['custom_fields'][] = $row;
		}

		return $data;
	}

	/**
	 * Site-defined project statuses.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_project_statuses( array $input ): array {
		unset( $input );

		$statuses = array();
		foreach ( ProjectStatusModel::query()->orderBy( 'position' )->get() as $status ) {
			$statuses[] = array(
				'id'           => (int) $status->id,
				'name'         => $status->name,
				'is_completed' => (bool) $status->is_completed,
			);
		}

		return array( 'statuses' => $statuses );
	}

	/**
	 * Shape a project row.
	 *
	 * @since 1.0.0
	 *
	 * @param object $project Project.
	 * @return array<string, mixed>
	 */
	private static function shape_project( $project ): array {
		$contact = $project->contact ?? null;
		$status  = $project->status ?? null;

		$contact_name = '';
		if ( is_object( $contact ) ) {
			$contact_name = trim( (string) $contact->first_name . ' ' . (string) $contact->last_name );
			if ( '' === $contact_name ) {
				$contact_name = (string) $contact->email;
			}
		}

		return array(
			'id'       => (int) $project->id,
			'title'    => $project->title,
			'status'   => is_object( $status )
				? array(
					'id'           => (int) $project->status_id,
					'name'         => $status->name,
					'is_completed' => (bool) $status->is_completed,
				)
				: null,
			'contact'  => is_object( $contact )
				? array(
					'id'    => (int) $contact->id,
					'name'  => $contact_name,
					'email' => $contact->email,
				)
				: null,
			// Team members who do not own it never see its money.
			'budget'   => null !== $project->budget && ( self::sees_all() || (int) $project->owner_id === get_current_user_id() ) ? (float) $project->budget : null,
			'progress' => null !== $project->progress ? (int) $project->progress : null,
			'due_date' => $project->due_date,
		);
	}
}
