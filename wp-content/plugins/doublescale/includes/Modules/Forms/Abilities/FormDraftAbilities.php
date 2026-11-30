<?php
/**
 * Native form drafts for AI assistants.
 *
 * @package DoubleScale\Modules\Forms
 */

namespace DoubleScale\Modules\Forms\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Modules\Forms\Models\FormModel;
use DoubleScale\Modules\Forms\Native\Popups;
use DoubleScale\Modules\Forms\Native\Schema;

/**
 * A form takes submissions from the public as soon as it is active, so a form
 * made here is saved INACTIVE: it shows nowhere and accepts nothing until a
 * person turns it on. Its settings are the defaults; notification recipients and
 * redirects are a person's choice in the form builder.
 */
final class FormDraftAbilities {

	private const MAX_NAME = 255;

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return array(
			'doublescale/create-form-draft' => array(
				'module_slug'      => 'forms',
				'label'            => __( 'Create a form draft', 'doublescale' ),
				'description'      => __( 'Create a native DoubleScale form saved INACTIVE: it is not shown on any page and takes no submissions until a person turns it on in the form builder. Tell the user it is a draft. Fields are optional; the default form is used when none are given.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => array( Permissions::class, 'has_crm_manager_access' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'name'        => array(
							'type'        => 'string',
							'description' => 'Form name, shown to the team.',
						),
						'layout'      => array(
							'type' => 'string',
							'enum' => Schema::LAYOUTS,
						),
						'form_schema' => array(
							'type'        => 'object',
							'description' => 'The fields and steps, in the form builder\'s own shape. Omit for the default.',
						),
					),
					'required'   => array( 'name' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => false,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'create_draft' ),
			),
		);
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_draft( $input ) {
		$input   = (array) $input;
		$invalid = AbilityInput::required( $input, array( 'name' ) );
		if ( $invalid ) {
			return $invalid;
		}

		$name = trim( sanitize_text_field( (string) $input['name'] ) );
		if ( '' === $name || mb_strlen( $name ) > self::MAX_NAME ) {
			return new \WP_Error( 'doublescale_invalid_field', __( 'name must be between 1 and 255 characters.', 'doublescale' ), array( 'status' => 400, 'field' => 'name' ) );
		}

		$layout = (string) ( $input['layout'] ?? 'classic' );
		if ( ! in_array( $layout, Schema::LAYOUTS, true ) ) {
			return AbilityInput::enum( $layout, Schema::LAYOUTS, 'layout' );
		}

		$schema = array_key_exists( 'form_schema', $input ) && is_array( $input['form_schema'] )
			? Schema::normalize_schema( $input['form_schema'] )
			: Schema::default_schema();

		$form = FormModel::create(
			array(
				'name'         => $name,
				'form_type'    => FormModel::NATIVE_TYPE,
				'hash'         => FormModel::new_hash(),
				'slug'         => FormModel::unique_slug( $name ),
				// Never active from here: an active form takes public submissions.
				'status'       => 'inactive',
				'layout'       => $layout,
				'form_schema'  => $schema,
				'style'        => Schema::normalize_style( null ),
				'settings'     => Schema::normalize_settings( null ),
				'data'         => array(),
				'version'      => 1,
			)
		);
		Popups::flush();

		return array(
			'created' => true,
			'id'      => (int) $form->id,
			'name'    => (string) $form->name,
			'status'  => 'inactive',
			'layout'  => $layout,
			'live'    => false,
			'note'    => __( 'This form is a draft: it is switched off and takes no submissions. Tell the user to review it and switch it on in the form builder.', 'doublescale' ),
		);
	}
}
