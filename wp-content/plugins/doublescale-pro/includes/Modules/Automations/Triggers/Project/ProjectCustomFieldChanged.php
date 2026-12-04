<?php
/**
 * Trigger: project custom field changed.
 *
 * Marcus 2026-11-30: his project fields are updated every week (by AI) and he
 * wants the client email to follow the change without tagging projects by
 * hand. Fires wherever the value is saved: the project screen, the REST API,
 * Claude (MCP) or an automation step.
 *
 * @package DoubleScale\Pro\Modules\Automations\Triggers\Project
 */

namespace DoubleScale\Pro\Modules\Automations\Triggers\Project;

use DoubleScale\Modules\Automations\Models\AutomationModel;
use DoubleScale\Pro\Modules\Automations\Support\AutomationModuleStorage;
use DoubleScale\Pro\Modules\CustomFields\Models\CustomFieldModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectModel;

defined( 'ABSPATH' ) || exit;

/**
 * ProjectCustomFieldChanged trigger.
 *
 * One run per project (the run's subject is the project), like the other
 * project triggers, so project merge tags read the project that changed.
 */
class ProjectCustomFieldChanged extends BaseProjectTrigger {

	/**
	 * Name.
	 *
	 * @var string
	 */
	public $name = 'Project custom field changed';

	/**
	 * Slug.
	 *
	 * @var string
	 */
	public $slug = 'project_custom_field_changed';

	/**
	 * Description.
	 *
	 * @var string
	 */
	public $description = 'Fires when a project custom field gets a new value, once for each project: from the project page, Claude, the REST API or another automation. Pick the field, and optionally the value it must change to. Projects without a client contact cannot enroll.';

	/**
	 * Attributes.
	 *
	 * @var array
	 */
	public $attributes = array();

	/**
	 * Listen for project custom field changes.
	 */
	public function load_hooks(): void {
		add_action( 'doublescale_project_custom_field_changed', array( $this, 'handle' ), 10, 4 );
	}

	/**
	 * Enroll the project's client.
	 *
	 * @param mixed  $project  ProjectModel.
	 * @param mixed  $field_id Custom field id.
	 * @param string $old      Previous value.
	 * @param string $new      New value.
	 * @return void
	 */
	public function handle( $project, $field_id = 0, $old = '', $new = '' ): void {
		if ( ! $project instanceof ProjectModel || (int) $field_id <= 0 ) {
			return;
		}

		$this->enroll(
			$project,
			array(
				'custom_field_id' => (int) $field_id,
				'old_value'       => (string) $old,
				'new_value'       => (string) $new,
			)
		);
	}

	/**
	 * Runs for the chosen field; with a value set, only when the field
	 * changes to it (any one choice of a multi-choice field counts).
	 *
	 * @param AutomationModel $automation Automation.
	 * @param array           $args       Trigger args.
	 * @return bool
	 */
	public function is_processable( AutomationModel $automation, $args ) {
		$data   = (array) ( $args['data'] ?? array() );
		$chosen = (int) $automation->get_setting( 'custom_field', 0 );
		if ( $chosen <= 0 || $chosen !== (int) ( $data['custom_field_id'] ?? 0 ) ) {
			return false;
		}

		$wanted = self::fold( (string) $automation->get_setting( 'value', '' ) );
		if ( '' === $wanted ) {
			return true;
		}

		$new = (string) ( $data['new_value'] ?? '' );
		if ( self::fold( $new ) === $wanted ) {
			return true;
		}

		foreach ( explode( ',', $new ) as $choice ) {
			if ( self::fold( $choice ) === $wanted ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Trimmed, lower-case text for matching.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function fold( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $text ) ) : strtolower( trim( $text ) );
	}

	/**
	 * Field to watch and optional value.
	 *
	 * @return array<string, mixed>
	 */
	public function get_fields() {
		return array(
			'custom_field' => array(
				'label'   => $this->t( 'Project custom field' ),
				'type'    => 'select',
				'options' => $this->get_project_field_options(),
			),
			'value'        => array(
				'label'       => $this->t( 'Changed to (optional)' ),
				'type'        => 'text',
				'placeholder' => $this->t( 'Any new value' ),
				'description' => $this->t( 'Leave empty to start on any change. Matching ignores upper and lower case; for a field with several choices, one of them is enough.' ),
			),
		);
	}

	/**
	 * Project custom fields as select options.
	 *
	 * @return array<int|string, string>
	 */
	private function get_project_field_options(): array {
		if ( ! AutomationModuleStorage::is_ready( 'custom-fields', CustomFieldModel::class ) ) {
			return array();
		}

		$options = array();
		foreach ( CustomFieldModel::cached_for_scope( 'project' ) as $field ) {
			$options[ $field->id ] = $field->name;
		}

		return $options;
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function get_attributes_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'custom_field' => array(
					'type'     => 'integer',
					'required' => true,
				),
				'value'        => array(
					'type' => 'string',
				),
			),
		);
	}
}
