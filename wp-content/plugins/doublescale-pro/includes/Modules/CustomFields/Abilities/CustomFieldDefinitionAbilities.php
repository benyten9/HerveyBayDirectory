<?php
/**
 * Creating a custom field definition.
 *
 * @package DoubleScale\Pro\Modules\CustomFields
 */

namespace DoubleScale\Pro\Modules\CustomFields\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Pro\Modules\CustomFields\Models\CustomFieldModel;
use DoubleScale\Pro\Modules\CustomFields\Models\CustomFieldsGroupModel;
use DoubleScale\Vendor\Illuminate\Support\Str;

/**
 * Add only: an agent never edits or deletes the schema.
 *
 * A new field is optional and hidden from the client portal. A required field
 * would block saving every existing record, and portal access shows data to
 * clients, so both stay decisions for the screen.
 */
final class CustomFieldDefinitionAbilities {

	private const TYPES        = array( 'text', 'textarea', 'select', 'checkbox', 'radio', 'multiselect', 'boolean', 'date', 'number', 'email', 'url', 'phone' );
	private const CHOICE_TYPES = array( 'select', 'checkbox', 'radio', 'multiselect' );
	private const SCOPES       = array( 'contact', 'deal', 'task', 'project' );
	private const MAX_OPTIONS  = 100;
	private const MAX_TEXT     = 191;

	/**
	 * Ability definitions.
	 *
	 * @since 1.7.2
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return array(
			'doublescale/create-custom-field' => array(
				'module_slug'      => 'custom-fields',
				'label'            => __( 'Create a custom field', 'doublescale' ),
				'description'      => __( 'Add one custom field to contacts, deals, tasks or projects. Managers only. It changes every record of that kind and cannot be removed with these tools, so confirm the name and type with the user first. The field is optional and hidden from the client portal. If group_id is missing or wrong, the error lists the groups to choose from.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => array( Permissions::class, 'has_crm_manager_access' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'name'     => array(
							'type'        => 'string',
							'description' => 'Field name.',
						),
						'type'     => array(
							'type' => 'string',
							'enum' => self::TYPES,
						),
						'scope'    => array(
							'type'        => 'string',
							'enum'        => self::SCOPES,
							'default'     => 'contact',
							'description' => 'The kind of record the field belongs to.',
						),
						'group_id' => array(
							'type'        => 'integer',
							'description' => 'The field group it goes in, of the same scope.',
						),
						'options'  => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'The choices, for select, radio, checkbox and multiselect.',
						),
					),
					'required'   => array( 'name', 'type' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => false,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'create_custom_field' ),
			),
		);
	}

	/**
	 * Run the tool.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_custom_field( $input ) {
		$input   = (array) $input;
		$scope   = (string) ( $input['scope'] ?? 'contact' );
		$type    = (string) ( $input['type'] ?? '' );
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'name', 'type' ) ),
				AbilityInput::enum( $type, self::TYPES, 'type' ),
				AbilityInput::enum( $scope, self::SCOPES, 'scope' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$name = sanitize_text_field( (string) $input['name'] );
		if ( '' === $name || mb_strlen( $name ) > self::MAX_TEXT ) {
			return self::invalid( 'name', __( 'name must be between 1 and 191 characters of plain text.', 'doublescale' ) );
		}

		$group_id = (int) ( $input['group_id'] ?? 0 );
		if ( $group_id <= 0 || ! CustomFieldsGroupModel::query()->where( 'id', $group_id )->where( 'scope', $scope )->exists() ) {
			$groups = array();
			foreach ( CustomFieldsGroupModel::query()->where( 'scope', $scope )->orderBy( 'id' )->get() as $group ) {
				$groups[] = (int) $group->id . ' = ' . $group->name;
			}

			return self::invalid(
				'group_id',
				$groups
					/* translators: %s: list of "id = name" */
					? sprintf( __( 'Choose a group_id for this scope: %s.', 'doublescale' ), implode( ', ', $groups ) )
					: __( 'There is no field group for this scope yet. Add one on the Custom Fields screen first.', 'doublescale' )
			);
		}

		$options = array();
		foreach ( is_array( $input['options'] ?? null ) ? $input['options'] : array() as $option ) {
			$option = is_scalar( $option ) ? sanitize_text_field( (string) $option ) : '';
			if ( mb_strlen( $option ) > self::MAX_TEXT || false !== strpos( $option, ',' ) ) {
				// Several chosen values are stored as one comma-separated text.
				return self::invalid( 'options', __( 'Each option must be at most 191 characters and contain no comma.', 'doublescale' ) );
			}
			if ( '' !== $option && ! in_array( $option, $options, true ) ) {
				$options[] = $option;
			}
		}

		$is_choice = in_array( $type, self::CHOICE_TYPES, true );
		if ( $is_choice && ( array() === $options || count( $options ) > self::MAX_OPTIONS ) ) {
			return self::invalid( 'options', __( 'This type needs between 1 and 100 options.', 'doublescale' ) );
		}
		if ( ! $is_choice && array() !== $options ) {
			return self::invalid( 'options', __( 'This type takes no options.', 'doublescale' ) );
		}

		// A name Str::slug leaves nothing of (symbols only, say) still needs a slug.
		$slug = Str::slug( $name );
		if ( '' === $slug ) {
			$slug = 'custom-field-' . strtolower( wp_generate_password( 8, false, false ) );
		}
		$slug = substr( $slug, 0, self::MAX_TEXT );

		$taken = CustomFieldModel::query()->where( 'slug', $slug )->exists()
			|| CustomFieldModel::query()->where( 'scope', $scope )->where( 'name', $name )->exists();
		if ( $taken ) {
			return new \WP_Error( 'doublescale_duplicate', __( 'A custom field with this name already exists. Call list-custom-fields to see the contact fields.', 'doublescale' ), array( 'status' => 409 ) );
		}

		$attributes = array( 'required' => false );
		if ( $is_choice ) {
			$attributes['options'] = $options;
		}

		$field = CustomFieldModel::create(
			array(
				'name'       => $name,
				'slug'       => $slug,
				'type'       => $type,
				'scope'      => $scope,
				'group_id'   => $group_id,
				'attributes' => $attributes,
			)
		);

		return array(
			'created'         => true,
			'custom_field_id' => (int) $field->id,
			'name'            => $name,
			'slug'            => $slug,
			'type'            => $type,
			'scope'           => $scope,
			'group_id'        => $group_id,
			'options'         => $options,
		);
	}

	/**
	 * An error naming what was wrong.
	 *
	 * @param string $field Input name.
	 * @param string $message Message for the caller.
	 * @return \WP_Error
	 */
	private static function invalid( string $field, string $message ): \WP_Error {
		return new \WP_Error(
			'doublescale_invalid_value',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
